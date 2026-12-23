<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Jobs\ClearDeletedDatabaseBackups;
use App\Jobs\CreateDatabase;
use App\Jobs\FillNewDatabase;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\DatabaseManager;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\Phpseclib3Transport;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    if (getenv('CORESMITH_LIVE_DELETED_DATABASE') === false) {
        $this->markTestSkipped('No live server configured. Set CORESMITH_LIVE_DELETED_DATABASE as "SSH port|os name|os version|postgresql or mysql", plus CORESMITH_LIVE_DB_SSH_USER and CORESMITH_LIVE_DB_SSH_KEY.');
    }

    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
    Notification::fake();
});

test('a real deleted database comes back from its backup, and its backups go after a week or at once', function () {
    [$port, $os, $version, $engine] = explode('|', (string) getenv('CORESMITH_LIVE_DELETED_DATABASE'));
    $type = DatabaseType::from($engine);
    $postgres = $type === DatabaseType::Postgresql;
    $team = Team::factory()->create(['slug' => 'live-' . Str::lower(Str::random(5))]);
    $owner = User::factory()->create(['current_team_id' => $team->id]);
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $server = Server::factory()->for($team)->active()->create(['name' => 'db-01', 'ip_address' => '127.0.0.1', 'ssh_port' => (int) $port, 'ssh_user' => (string) getenv('CORESMITH_LIVE_DB_SSH_USER'), 'ssh_private_key' => (string) file_get_contents((string) getenv('CORESMITH_LIVE_DB_SSH_KEY')), 'host_key_fingerprint' => null, 'os_name' => $os, 'os_version' => $version, 'meta' => ['memory_mb' => 2048]]);
    $say = fn(string $line) => fwrite(STDERR, "  {$line}\n");
    $root = fn(string $command): string => trim(app(SSHConnectionManager::class)->fresh($server->fresh())->execute('bash -c ' . escapeshellarg("cd /; {$command}"), sudo: true, timeout: 600)->output);
    $installed = $root(($postgres ? 'command -v psql' : 'command -v mysql') . ' || true') !== '';
    $installed && $server->forceFill(['meta' => [...$server->meta, 'installed_databases' => [$type->value]]])->save();
    $sql = fn(string $database, string $query): string => $root(($postgres
        ? 'sudo -u postgres psql -X -At -v ON_ERROR_STOP=1 -d ' . escapeshellarg($database) . ' -c ' . escapeshellarg($query)
        : 'mysql --protocol=socket -NB -D ' . escapeshellarg($database) . ' -e ' . escapeshellarg($query)) . ' 2>&1 | tail -5');
    $folder = fn(string $name): string => $root('test -d ' . escapeshellarg(DatabaseManager::BACKUP_ROOT . '/' . $name) . ' && echo there || echo gone');
    $make = function (string $prefix) use ($server, $team, $type, $postgres, $sql): ManagedDatabase {
        $name = $prefix . Str::lower(Str::random(5));
        $database = ManagedDatabase::factory()->for($server)->for($team)->create(['type' => $type, 'name' => $name, 'db_user' => $name, 'db_password' => DatabaseManager::generatePassword(), 'port' => $postgres ? 5432 : 3306, 'privilege_level' => 'standard', 'status' => ManagedDatabase::CREATING, 'is_external' => false]);
        app()->call([new CreateDatabase($database), 'handle']);
        $schema = 'CREATE TABLE orders (id INT PRIMARY KEY, total INT); INSERT INTO orders VALUES (1, 10), (2, 20);';
        expect($sql($name, $postgres ? "SET ROLE {$name}; {$schema}" : $schema))->not->toContain('ERROR');

        return $database->fresh();
    };
    $backUp = function (ManagedDatabase $database): string {
        $stamp = now()->format('YmdHis');
        app(DatabaseManager::class)->backup(app(SSHConnectionManager::class)->fresh($database->server->fresh()), $database->fresh(), $stamp);

        return $stamp;
    };
    $names = [];

    try {
        $orders = $make('live_del_');
        $names[] = $orders->name;
        $stamp = $backUp($orders);

        $this->actingAs($owner)->delete(route('servers.databases.destroy', [$server, $orders]), ['confirm' => $orders->name])->assertSessionHas('success');
        $gone = ManagedDatabase::withTrashed()->findOrFail($orders->id);
        expect($gone->trashed())->toBeTrue()
            ->and($gone->backups_kept_until)->not->toBeNull()
            ->and($sql($gone->name, 'SELECT 1'))->toContain($postgres ? 'does not exist' : 'Unknown database')
            ->and($folder($gone->name))->toBe('there');
        $say("deleted {$gone->name}, its backup stays until {$gone->backups_kept_until}");

        Queue::fake();
        $this->actingAs($owner)->post(route('servers.databases.copy', [$server, $gone->name]), ['stamp' => $stamp])->assertSessionHas('success');
        $fill = null;
        Queue::assertPushed(FillNewDatabase::class, function (FillNewDatabase $job) use (&$fill): bool {
            $fill = $job;

            return true;
        });
        $names[] = $fill->database->name;
        app()->call([$fill, 'handle']);
        $copy = $fill->database->fresh();
        expect($copy->restore['state'] ?? null)->toBe('done')
            ->and($sql($copy->name, 'SELECT SUM(total) FROM orders'))->toBe('30');
        $say("brought it back as {$copy->name} with its rows");

        $this->travel(8)->days();
        app()->call([new ClearDeletedDatabaseBackups($server->fresh()), 'handle']);
        expect($folder($gone->name))->toBe('gone')
            ->and(ManagedDatabase::withTrashed()->findOrFail($gone->id)->backups_kept_until)->toBeNull();
        $say('after a week the sweep deleted its backups');
        $this->travelBack();

        $now = $make('live_now_');
        $names[] = $now->name;
        $backUp($now);
        $this->actingAs($owner)->delete(route('servers.databases.destroy', [$server, $now]), ['confirm' => $now->name])->assertSessionHas('success');
        expect($folder($now->name))->toBe('there');
        $this->actingAs($owner)->delete(route('servers.databases.backups.destroy', [$server, $now->name]), ['confirm' => $now->name])->assertSessionHas('success', "Deleted the backups of {$now->name}.");
        expect($folder($now->name))->toBe('gone')
            ->and(ManagedDatabase::withTrashed()->findOrFail($now->id)->backups_kept_until)->toBeNull();
        $say("deleted the backups of {$now->name} at once");
    } finally {
        $this->travelBack();
        foreach (ManagedDatabase::withTrashed()->whereIn('name', $names)->get() as $database) {
            rescue(fn() => app(DatabaseManager::class)->drop(app(SSHConnectionManager::class)->fresh($server->fresh()), $database), report: false);
        }
        foreach ($names as $name) {
            rescue(fn() => $root('rm -rf ' . escapeshellarg(DatabaseManager::BACKUP_ROOT . '/' . $name)), report: false);
        }
    }
});
