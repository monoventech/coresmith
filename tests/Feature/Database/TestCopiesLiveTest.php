<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Jobs\CreateDatabase;
use App\Jobs\FillNewDatabase;
use App\Jobs\RefreshTestCopy;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\DatabaseBackups;
use App\Services\Database\DatabaseManager;
use App\Services\Database\TestCopies\HiddenColumn;
use App\Services\Database\TestCopies\TestCopies;
use App\Services\Database\TestCopies\TestCopyGate;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\Phpseclib3Transport;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    if (getenv('CORESMITH_LIVE_TEST_COPY') === false) {
        $this->markTestSkipped('No live server configured. Set CORESMITH_LIVE_TEST_COPY as "SSH port|os name|os version|postgresql or mysql", plus CORESMITH_LIVE_DB_SSH_USER and CORESMITH_LIVE_DB_SSH_KEY.');
    }

    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
    Notification::fake();
});

test('a real test copy hides its columns before anyone signs in, refreshes, and empties itself when a hidden column is gone', function () {
    [$port, $os, $version, $engine] = explode('|', (string) getenv('CORESMITH_LIVE_TEST_COPY'));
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
    $name = 'live_src_' . Str::lower(Str::random(5));
    $source = ManagedDatabase::factory()->for($server)->for($team)->create(['type' => $type, 'name' => $name, 'db_user' => $name, 'db_password' => DatabaseManager::generatePassword(), 'port' => $postgres ? 5432 : 3306, 'privilege_level' => 'standard', 'status' => ManagedDatabase::CREATING, 'is_external' => false]);
    app()->call([new CreateDatabase($source), 'handle']);
    $source->refresh();
    $sql = fn(string $database, string $query): string => $root(($postgres
        ? 'sudo -u postgres psql -X -At -v ON_ERROR_STOP=1 -d ' . escapeshellarg($database) . ' -c ' . escapeshellarg($query)
        : 'mysql --protocol=socket -NB -D ' . escapeshellarg($database) . ' -e ' . escapeshellarg($query)) . ' 2>&1 | tail -5');
    $signs = fn(ManagedDatabase $database, string $password): string => $root(($postgres
        ? 'PGPASSWORD=' . escapeshellarg($password) . ' psql -X -At -h 127.0.0.1 -U ' . escapeshellarg((string) $database->db_user) . ' -d ' . escapeshellarg((string) $database->name) . " -c 'SELECT 1'"
        : 'MYSQL_PWD=' . escapeshellarg($password) . ' mysql --protocol=tcp -h 127.0.0.1 -NB -u ' . escapeshellarg((string) $database->db_user) . ' ' . escapeshellarg((string) $database->name) . " -e 'SELECT 1'") . ' 2>&1 | tail -1');
    $odd = $postgres ? '"Leads.2026"' : '`Leads.2026`';
    $oddColumn = $postgres ? '"Contact E-mail"' : '`Contact E-mail`';
    $schema = 'CREATE TABLE users (id INT PRIMARY KEY, email VARCHAR(255) NOT NULL UNIQUE, first_name TEXT, phone VARCHAR(20), bio TEXT); '
        . "CREATE TABLE {$odd} (id INT PRIMARY KEY, {$oddColumn} TEXT); "
        . "INSERT INTO users VALUES (1, 'ada@real.example', 'Ada', '+44 20 7946 0001', 'keeps'), (2, 'grace@real.example', NULL, NULL, 'keeps'), (3, 'alan@real.example', 'Alan', '+44 20 7946 0003', NULL); "
        . "INSERT INTO {$odd} VALUES (1, 'lead@real.example');"
        . ($postgres
            ? 'CREATE TABLE hide_log (who TEXT); CREATE FUNCTION log_who() RETURNS boolean LANGUAGE plpgsql AS $f$ BEGIN INSERT INTO public.hide_log VALUES (current_user); RETURN true; END $f$; '
                . 'ALTER TABLE users ADD CONSTRAINT users_logged CHECK (log_who()); CREATE TABLE audit (email TEXT); '
                . 'CREATE FUNCTION keep_audit() RETURNS trigger LANGUAGE plpgsql AS $f$ BEGIN INSERT INTO public.audit VALUES (OLD.email); RETURN NEW; END $f$; '
                . 'CREATE TRIGGER users_audit AFTER UPDATE ON users FOR EACH ROW EXECUTE FUNCTION keep_audit(); CREATE TRIGGER users_always AFTER UPDATE ON users FOR EACH ROW EXECUTE FUNCTION keep_audit(); '
                . 'ALTER TABLE users ENABLE ALWAYS TRIGGER users_always; CREATE MATERIALIZED VIEW user_emails AS SELECT id, email FROM users; ANALYZE users;'
            : 'CREATE TABLE audit_log (email VARCHAR(255)); CREATE TRIGGER users_audit AFTER UPDATE ON users FOR EACH ROW INSERT INTO audit_log VALUES (OLD.email);');
    $copies = app(TestCopies::class);
    $copy = null;

    try {
        expect($sql($name, $postgres ? 'SET ROLE ' . $name . '; ' . $schema : $schema))->not->toContain('ERROR');
        $backup = fn(): string => tap(now()->format('YmdHis'), fn(string $stamp) => app(DatabaseManager::class)->backup(app(SSHConnectionManager::class)->fresh($server->fresh()), $source->fresh(), $stamp) && app(DatabaseBackups::class)->forget($source));
        $first = $backup();
        $hides = [new HiddenColumn(null, 'users', 'email', HiddenColumn::EMAIL), new HiddenColumn(null, 'users', 'first_name', HiddenColumn::TEXT), new HiddenColumn(null, 'users', 'phone', HiddenColumn::EMPTY), new HiddenColumn(null, 'Leads.2026', 'Contact E-mail', HiddenColumn::EMAIL), ...($postgres ? [] : [new HiddenColumn(null, 'audit_log', 'email', HiddenColumn::EMAIL)])];

        Queue::fake();
        $copy = $copies->make($owner, $source->fresh(), $server, TestCopies::NEWEST, $hides);
        $fill = Queue::pushed(FillNewDatabase::class)->sole();
        $began = microtime(true);
        app()->call([$fill, 'handle']);
        $copy->refresh();
        $say(sprintf('made %s from %s in %.1f s: %s', $copy->name, $first, microtime(true) - $began, json_encode($copy->restore['steps'] ?? [])));
        $rows = fn(): string => $sql((string) $copy->name, $postgres
            ? "SELECT string_agg(concat_ws('|', id, email, coalesce(first_name, '-'), coalesce(phone, '-'), coalesce(bio, '-')), ';' ORDER BY id) FROM users"
            : "SELECT GROUP_CONCAT(CONCAT_WS('|', id, email, IFNULL(first_name, '-'), IFNULL(phone, '-'), IFNULL(bio, '-')) ORDER BY id SEPARATOR ';') FROM users");
        $hidden = $rows();
        $say("hidden: {$hidden}");

        expect($copy->restore['state'])->toBe('done', (string) ($copy->restore['error'] ?? ''))
            ->and($hidden)->toMatch('/^1\|user_[0-9a-f]{16}@example\.invalid\|hidden_[0-9a-f]{16}\|-\|keeps;2\|user_[0-9a-f]{16}@example\.invalid\|-\|-\|keeps;3\|user_[0-9a-f]{16}@example\.invalid\|hidden_[0-9a-f]{16}\|-\|-$/')
            ->and(count(array_unique(array_map(fn(string $row): string => explode('|', $row)[1], explode(';', $hidden)))))->toBe(3)
            ->and($hidden)->not->toContain('real.example')
            ->and($sql((string) $copy->name, "SELECT {$oddColumn} FROM {$odd}"))->toMatch('/^user_[0-9a-f]{16}@example\.invalid$/')
            ->and($signs($copy, (string) $copy->db_password))->toBe('1');
        $kept = $postgres ? [
            'who' => $sql((string) $copy->name, "SELECT string_agg(DISTINCT who, ',' ORDER BY who) FROM hide_log WHERE who IN ('postgres', '{$copy->db_user}')"),
            'audit' => $sql((string) $copy->name, 'SELECT count(*) FROM audit'),
            'triggers' => $sql((string) $copy->name, "SELECT string_agg(tgname || '=' || tgenabled::text, ',' ORDER BY tgname) FROM pg_trigger WHERE tgrelid = 'users'::regclass AND NOT tgisinternal"),
            'view' => $sql((string) $copy->name, "SELECT string_agg(email, ',' ORDER BY id) FROM user_emails"),
            'stats' => $sql((string) $copy->name, "SELECT coalesce(most_common_vals::text, '') || coalesce(histogram_bounds::text, '') FROM pg_stats WHERE tablename = 'users' AND attname = 'email'"),
        ] : ['audit' => $sql((string) $copy->name, "SELECT CONCAT(COUNT(*), ' ', IFNULL(GROUP_CONCAT(email), '')) FROM audit_log")];
        $say('kept elsewhere: ' . json_encode($kept));
        expect(json_encode($kept))->not->toContain('real.example');
        $postgres
            ? expect($kept['who'])->toBe((string) $copy->db_user)->and($kept['audit'])->toBe('0')->and($kept['triggers'])->toBe('users_always=A,users_audit=O')
                ->and($kept['view'])->toMatch('/^(user_[0-9a-f]{16}@example\.invalid,?){3}$/')->and($kept['stats'])->toContain('example.invalid')
            : expect($kept['audit'])->toMatch('/^3 (user_[0-9a-f]{16}@example\.invalid,?){3}$/');

        $connection = app(SSHConnectionManager::class)->fresh($server->fresh());
        $temporary = app(TestCopyGate::class)->close($connection, $copy);
        $shut = $signs($copy, (string) $copy->db_password);
        $say("with the gate closed, the stored password gets: {$shut}");
        expect($shut)->not->toBe('1')->and($signs($copy, $temporary))->toBe('1');
        app(TestCopyGate::class)->open($connection, $copy);
        expect($signs($copy, (string) $copy->db_password))->toBe('1');

        $sql($name, "INSERT INTO users VALUES (4, 'joan@real.example', 'Joan', NULL, 'new')");
        sleep(1);
        $second = $backup();
        $copy->forceFill(['restore' => ['state' => 'running', 'stamp' => $second, 'step' => 'queued', 'copy_of' => $name, 'test' => true, 'refresh' => true]])->save();
        app()->call([new RefreshTestCopy($copy->fresh(), TestCopies::NEWEST, $second, [], (string) $owner->id), 'handle']);
        $copy->refresh();
        $refreshed = $rows();
        $say("refreshed: {$refreshed}");
        expect($copy->restore['state'])->toBe('done', (string) ($copy->restore['error'] ?? ''))
            ->and(substr_count($refreshed, ';'))->toBe(3)->and($refreshed)->toContain('|new')->not->toContain('real.example')
            ->and($signs($copy, (string) $copy->db_password))->toBe('1');

        $copy->forceFill(['branch' => [...$copy->branch, 'hides' => [...$copy->branch['hides'], ['schema' => null, 'table' => 'users', 'column' => 'gone', 'as' => 'text']]], 'restore' => ['state' => 'running', 'stamp' => $second, 'step' => 'queued', 'copy_of' => $name, 'test' => true, 'refresh' => true]])->save();
        app()->call([new RefreshTestCopy($copy->fresh(), TestCopies::NEWEST, $second, [], (string) $owner->id), 'handle']);
        $copy->refresh();
        $left = $sql((string) $copy->name, $postgres ? "SELECT count(*) FROM pg_tables WHERE schemaname = 'public'" : 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');
        $say("with a column gone: {$copy->restore['error']}; tables left: {$left}");
        expect($copy->restore['state'])->toBe('failed')->and($copy->restore['error'])->toContain("users.gone isn't in {$name}'s data any more")
            ->and($left)->toBe('0')->and($signs($copy, (string) $copy->db_password))->toBe('1');
    } finally {
        foreach (array_filter([$copy, $source]) as $database) {
            rescue(fn() => app(DatabaseManager::class)->drop(app(SSHConnectionManager::class)->fresh($server->fresh()), $database->fresh()), report: false);
        }
    }
});
