<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Jobs\ImportDatabase;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseManager;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\Phpseclib3Transport;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Str;

beforeEach(function () {
    $key = (string) getenv('CORESMITH_LIVE_DB_SSH_KEY');

    if (!is_readable($key)) {
        $this->markTestSkipped('No live database server configured. Set CORESMITH_LIVE_DB_SSH_HOST, CORESMITH_LIVE_DB_SSH_USER, CORESMITH_LIVE_DB_SSH_KEY and CORESMITH_LIVE_DB_SSH_PORT for a server running PostgreSQL where that user has sudo.');
    }

    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
});

/**
 * @return array{0: SSHConnection, 1: ManagedDatabase, 2: Closure(string): string}
 */
function liveImportInto(string $dump): array
{
    $server = Server::factory()->active()->create(['ip_address' => getenv('CORESMITH_LIVE_DB_SSH_HOST'), 'ssh_port' => (int) getenv('CORESMITH_LIVE_DB_SSH_PORT'), 'ssh_user' => getenv('CORESMITH_LIVE_DB_SSH_USER'), 'ssh_private_key' => file_get_contents((string) getenv('CORESMITH_LIVE_DB_SSH_KEY')), 'host_key_fingerprint' => null, 'os_name' => getenv('CORESMITH_LIVE_OS') ?: 'ubuntu', 'os_version' => getenv('CORESMITH_LIVE_VERSION') ?: '24.04']);
    $connection = app(SSHConnectionManager::class)->for($server);
    $name = 'live_import_' . Str::lower(Str::random(6));
    $database = ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => DatabaseType::Postgresql, 'name' => $name, 'db_user' => $name, 'db_password' => 'pw-' . Str::random(12), 'privilege_level' => 'standard', 'port' => 5432, 'status' => ManagedDatabase::READY, 'is_external' => false]);
    $ask = fn(string $sql): string => trim($connection->execute('PGPASSWORD=' . escapeshellarg((string) $database->db_password) . " psql -XAt -h 127.0.0.1 -U {$name} -d {$name} -c " . escapeshellarg($sql) . ' 2>&1')->output);

    app(DatabaseManager::class)->create($connection, $database, (string) $database->db_password);
    $connection->execute('rm -rf /tmp/live-import && mkdir -p /tmp/live-import')->throw();
    $connection->uploadContent($dump, '/tmp/live-import/dump.sql');
    $connection->execute('cd /tmp/live-import && (setsid python3 -m http.server 8765 --bind 127.0.0.1 > /dev/null 2>&1 < /dev/null &) ; sleep 1')->throw();

    return [$connection, $database, $ask];
}

function liveImportOver(SSHConnection $connection, ManagedDatabase $database): void
{
    $connection->execute('pkill -f "http.server 8765"; rm -rf /tmp/live-import');
    rescue(fn() => app(DatabaseManager::class)->drop($connection, $database), report: false);
    $connection->disconnect();
}

test('a project from Supabase comes in whole, and its queries find what they used to', function () {
    [$connection, $database, $ask] = liveImportInto((string) file_get_contents((string) (getenv('CORESMITH_LIVE_DUMP') ?: base_path('tests/Fixtures/databases/supabase.sql'))));

    try {
        ImportDatabase::dispatchSync($database, 'http://127.0.0.1:8765/dump.sql', '20261217090000', [], 'Ada');
        $outcome = $database->fresh()->restore;

        expect($outcome['state'] ?? null)->toBe('done', (string) json_encode($outcome, JSON_PRETTY_PRINT))
            ->and($outcome['left'] ?? null)->toBe(['supabase_vault', 'pg_graphql', 'pg_cron'])
            ->and($ask('SELECT count(*) FROM auth.users'))->toBe('2')
            ->and($ask("SELECT body FROM documents ORDER BY embedding <=> '[1,0,0]' LIMIT 1"))->toBe('analytical engines')
            ->and($ask('SELECT length(uuid_generate_v4()::text)'))->toBe('36')
            ->and($ask("INSERT INTO auth.users (id, email) VALUES (gen_random_uuid(), 'new@example.com'); SELECT count(*) FROM profiles"))->toContain('3')
            ->and($ask("SELECT count(*) FROM pg_policies WHERE roles = '{public}'"))->toBe('4')
            ->and($ask('CREATE TABLE extensions.mine (id int); DROP TABLE extensions.mine'))->not->toContain('ERROR');

        $backup = app(DatabaseManager::class)->backup($connection, $database, '20261217091500');
        app(DatabaseManager::class)->restore($connection, $database->fresh(), $backup);
        expect($ask("SELECT body FROM documents ORDER BY embedding <=> '[0,1,0]' LIMIT 1"))->toBe('compilers');
    } finally {
        liveImportOver($connection, $database);
    }
});

test('an import that fails partway gives the database back as it was', function () {
    [$connection, $database, $ask] = liveImportInto("--\n-- PostgreSQL database dump\n--\nCREATE EXTENSION IF NOT EXISTS pg_stat_statements WITH SCHEMA public;\nCREATE TABLE public.notes (id integer);\nCREATE TABLE public.broken (id nosuchtype);\n");

    try {
        $ask('CREATE TABLE kept (v text)');
        $ask("INSERT INTO kept VALUES ('my only copy')");
        ImportDatabase::dispatchSync($database, 'http://127.0.0.1:8765/dump.sql', '20261217090000', [], 'Ada');

        expect($database->fresh()->restore['error'] ?? null)->toContain('so it put back the copy it took first.')->toContain('nosuchtype')
            ->and($ask('SELECT v FROM kept'))->toBe('my only copy')
            ->and($database->fresh()->extensions)->toBeNull();
    } finally {
        liveImportOver($connection, $database);
    }
});
