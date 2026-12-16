<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Jobs\GoBackInTime;
use App\Models\BackupDestination;
use App\Models\DatabaseHistory;
use App\Models\DatabaseHistoryCopy;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Services\Database\DatabaseManager;
use App\Services\Database\History\DatabaseHistories;
use App\Services\Database\History\HistoryServer;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\Phpseclib3Transport;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

beforeEach(function () {
    if (getenv('CORESMITH_LIVE_HISTORY') === false) {
        $this->markTestSkipped('No live server configured. Set CORESMITH_LIVE_HISTORY as "SSH port|os name|S3 endpoint|bucket|key|secret", plus CORESMITH_LIVE_DB_SSH_USER and CORESMITH_LIVE_DB_SSH_KEY. The endpoint has to work from here and from the server.');
    }

    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
    Http::allowStrayRequests();
    Notification::fake();
});

test('a database comes back as it was before an accident, on a real server', function () {
    [$port, $os, $endpoint, $bucket, $key, $secret] = explode('|', (string) getenv('CORESMITH_LIVE_HISTORY'));
    $team = Team::factory()->create(['slug' => 'live']);
    $server = Server::factory()->for($team)->active()->create(['name' => 'db-01', 'ip_address' => '127.0.0.1', 'ssh_port' => (int) $port, 'ssh_user' => (string) getenv('CORESMITH_LIVE_DB_SSH_USER'), 'ssh_private_key' => (string) file_get_contents((string) getenv('CORESMITH_LIVE_DB_SSH_KEY')), 'host_key_fingerprint' => null, 'os_name' => $os]);
    BackupDestination::factory()->create(['team_id' => $team->id, 'endpoint' => $endpoint, 'region' => 'us-east-1', 'bucket' => $bucket, 'prefix' => 'live-' . Str::lower(Str::random(6)), 'path_style' => true, 'access_key_id' => $key, 'secret_access_key' => $secret]);
    $name = 'live_history_' . Str::lower(Str::random(6));
    $make = fn(string $name): ManagedDatabase => ManagedDatabase::factory()->for($server)->for($team)->create(['type' => DatabaseType::Postgresql, 'name' => $name, 'db_user' => $name, 'db_password' => DatabaseManager::generatePassword(), 'port' => 5432, 'privilege_level' => 'standard', 'status' => ManagedDatabase::READY, 'is_external' => false]);
    $shop = $make($name);
    $back = $make("{$name}_back");
    $connection = app(SSHConnectionManager::class)->for($server);
    $sql = fn(string $query, ?string $on = null): string => trim($connection->execute('sudo -u postgres psql -XAtq -d ' . escapeshellarg($on ?? $name) . ' -c ' . escapeshellarg($query), sudo: true)->throw()->output);
    $histories = app(DatabaseHistories::class);
    $history = DatabaseHistory::query()->create(['server_id' => $server->id, 'state' => DatabaseHistory::STARTING]);

    try {
        app(DatabaseManager::class)->create($connection, $shop, $shop->db_password);
        $sql("SET ROLE \"{$name}\"; CREATE TABLE orders (id bigserial PRIMARY KEY, note text); INSERT INTO orders (note) SELECT repeat('x', 200) FROM generate_series(1, 20000)");

        $histories->begin($connection, $history);
        expect($history->fresh()->state)->toBe(DatabaseHistory::ON)->and($sql('SHOW archive_mode'))->toBe('on');

        $sql("INSERT INTO orders (note) VALUES ('before')");
        sleep(2);
        $moment = CarbonImmutable::now()->setMicrosecond(0);

        for ($check = 0; $check < 40 && $history->copies()->usable()->where('covers_until', '>=', $moment)->doesntExist(); $check++) {
            sleep(5);
            $histories->keep($connection, $history->refresh());
        }

        $copy = $history->copies()->sole();
        expect($copy->state)->toBe(DatabaseHistoryCopy::DONE, (string) $history->refresh()->error)
            ->and($copy->starts_at)->toMatch('/^[0-9A-F]{24}$/')
            ->and($copy->bytes)->toBeGreaterThan(1_000_000)
            ->and($history->error)->toBeNull();

        $sql("INSERT INTO orders (note) VALUES ('just before')");
        sleep(2);
        $moment = CarbonImmutable::now()->setMicrosecond(0);
        sleep(2);
        $sql("DELETE FROM orders; INSERT INTO orders (note) VALUES ('after')");

        for ($check = 0; $check < 40 && $histories->copyFor($history, $moment) === null; $check++) {
            sleep(5);
            $histories->keep($connection, $history->refresh());
        }

        $found = $histories->copyFor($history, $moment);
        expect($found)->not->toBeNull();

        app()->call([new GoBackInTime($back, $shop, $found, $moment->format('YmdHis'), ''), 'handle']);
        $restore = $back->fresh()->restore;

        expect($restore['state'])->toBe('done', (string) ($restore['error'] ?? ''))
            ->and($sql("SELECT count(*) || ' ' || count(*) FILTER (WHERE note = 'just before') || ' ' || count(*) FILTER (WHERE note = 'after') FROM orders", "{$name}_back"))->toBe('20002 1 0')
            ->and($sql('SELECT count(*) FROM orders'))->toBe('1')
            ->and(trim($connection->execute('ls -d ~postgres/coresmith-back /var/coresmith/history/back 2>/dev/null | wc -l', sudo: true)->output))->toBe('0');
    } finally {
        rescue(fn() => app(HistoryServer::class)->turnOff($connection), report: false);
        rescue(fn() => $histories->end($history->refresh()), report: false);

        foreach ([$shop, $back] as $database) {
            rescue(fn() => app(DatabaseManager::class)->drop($connection, $database->fresh()), report: false);
        }

        $connection->disconnect();
    }
});
