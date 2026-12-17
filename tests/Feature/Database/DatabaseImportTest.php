<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Exceptions\ImportFailed;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseImport;
use App\Services\Database\DatabaseManager;
use App\Services\Database\DataSource;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Support\FakeSSHTransport;

const IMPORT_POSTGRES_DUMP = <<<'SQL'
    --
    -- PostgreSQL database dump
    --
    \restrict 4f2a
    SET statement_timeout = 0;
    SET transaction_timeout = 0;
    CREATE SCHEMA public;
    ALTER SCHEMA public OWNER TO cloudadmin;
    CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA public;
    CREATE EXTENSION IF NOT EXISTS vector WITH SCHEMA public;
    CREATE EXTENSION IF NOT EXISTS aws_commons WITH SCHEMA public;
    COMMENT ON EXTENSION pg_trgm IS 'text similarity';
    CREATE FUNCTION public.touch() RETURNS trigger
        LANGUAGE plpgsql
        AS $$
    BEGIN
    GRANT me a wish;
    RETURN NEW;
    END;
    $$;
    ALTER FUNCTION public.touch() OWNER TO cloudadmin;
    CREATE TABLE public.notes (id bigint, body text);
    ALTER TABLE public.notes OWNER TO cloudadmin;
    COPY public.notes (id, body) FROM stdin;
    1	GRANT ALL ON everything;
    2	\\! rm -rf /
    \.
    \! touch /tmp/owned
    \connect template1
    GRANT ALL ON SCHEMA public TO readonly;
    ALTER DEFAULT PRIVILEGES FOR ROLE cloudadmin GRANT ALL ON TABLES TO readonly;
    CREATE SCHEMA publications;
    \unrestrict 4f2a

    SQL;

const IMPORT_MYSQL_DUMP = <<<'SQL'
    /*M!999999\- enable the sandbox mode */
    -- MySQL dump 10.13
    SET @MYSQLDUMP_TEMP_LOG_BIN = @@SESSION.SQL_LOG_BIN;
    SET @@SESSION.SQL_LOG_BIN= 0;
    SET @@GLOBAL.GTID_PURGED=/*!80000 '+'*/ '3e11fa47:1-5,
    9b1deb4d:1-77';
    CREATE DATABASE /*!32312 IF NOT EXISTS*/ `old_shop`;
    USE `old_shop`;
    CREATE TABLE `notes` (
      `id` bigint NOT NULL,
      `body` text COLLATE utf8mb4_0900_ai_ci
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
    INSERT INTO `notes` VALUES (1,'USE `x`; utf8mb4_0900_ai_ci');
    /*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
    /*!50003 CREATE*/ /*!50017 DEFINER=`root`@`%`*/ /*!50003 TRIGGER `t` BEFORE INSERT ON `notes` FOR EACH ROW SET NEW.id = 1 */;;

    SQL;

/**
 * @param  array<string, string>  $tools
 * @return array{0: Process, 1: string|null, 2: string}
 */
function importRun(DatabaseType $type, string $address, array $tools, string $room = '900000000', string $answer = ''): array
{
    $root = realpath(sys_get_temp_dir()) . '/csi-' . bin2hex(random_bytes(4));
    mkdir("{$root}/bin", 0700, true);
    file_put_contents("{$root}/secret", 'secret');

    foreach (['systemd-run' => 'until [ "$1" = -- ]; do shift; done; shift; exec "$@"', 'psql' => "echo '  \\restrict RESTRICT_KEY'", ...$tools] as $tool => $body) {
        file_put_contents("{$root}/bin/{$tool}", "#!/bin/bash\n{$body}\n");
        chmod("{$root}/bin/{$tool}", 0755);
    }

    $server = Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'ip_address' => '203.0.113.7', 'name' => 'forge-01']);
    $database = ManagedDatabase::factory()->for($server)->create(['type' => $type, 'name' => 'shop', 'port' => $type === DatabaseType::Mysql ? 3306 : 5432]);
    $transport = (new FakeSSHTransport)->respondTo('mktemp', "/tmp/tmp.ImPoRt1234\n")->respondTo('df -P', "{$room}\n")->respondTo('pg_available_extension_versions', "pg_trgm\nvector\n")->respondTo('SELECT VERSION()', $answer);

    app(DatabaseImport::class)->bring((new SSHConnection($server, $transport))->connect(), $database, DataSource::read($type, $address), "{$root}/shop-20261216080000.sql.gz");

    $command = collect($transport->commands())->first(fn(string $each): bool => str_contains($each, 'coresmith-import'));
    $process = new Process(['bash', '-c', str_replace(['/usr/local/bin:/usr/bin:/bin', '/tmp/tmp.ImPoRt1234'], ["{$root}/bin:/usr/local/bin:/usr/bin:/bin", "{$root}/secret"], (string) $command)], null, ['PATH' => "{$root}/bin:" . getenv('PATH')]);
    $process->run();

    $made = "{$root}/shop-20261216080000.sql.gz";
    $sql = is_file($made) ? (string) gzdecode((string) file_get_contents($made)) : null;
    $left = array_values(array_diff(scandir($root) ?: [], ['.', '..', 'bin', 'secret', basename($made)]));
    File::deleteDirectory($root);

    return [$process, $sql, implode(',', $left)];
}

function importSays(string $file): string
{
    return 'cat <<\'DUMP\'' . "\n{$file}DUMP";
}

test('a PostgreSQL dump loses what only its old server understands, and keeps its data as it was', function () {
    [$process, $sql, $left] = importRun(DatabaseType::Postgresql, 'postgres://shop:secret@db.example.com/shop', ['pg_dump' => importSays(IMPORT_POSTGRES_DUMP)]);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and($sql)->toContain("CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA public;\nCREATE EXTENSION IF NOT EXISTS vector WITH SCHEMA public;\nCREATE FUNCTION")
        ->and($sql)->toContain("BEGIN\nGRANT me a wish;\nRETURN NEW;")
        ->and($sql)->toContain("COPY public.notes (id, body) FROM stdin;\n1\tGRANT ALL ON everything;\n2\t\\\\! rm -rf /\n\\.\n")
        ->and($sql)->toContain('CREATE SCHEMA publications;')
        ->and($sql)->not->toContain('OWNER TO')
        ->and($sql)->not->toContain('transaction_timeout')
        ->and($sql)->not->toContain('aws_commons')
        ->and($sql)->not->toContain('/tmp/owned')
        ->and($sql)->not->toContain('\\connect')
        ->and($sql)->not->toContain('restrict 4f2a')
        ->and($sql)->not->toContain('CREATE SCHEMA public;')
        ->and($sql)->not->toContain('readonly')
        ->and($process->getOutput())->toContain("@@tables 1\n@@wanted pg_trgm vector\n@@left aws_commons\n@@size ")
        ->and($left)->toBe('');
});

test('a Supabase dump keeps its tables and rules, and loses what only Supabase has', function () {
    $dump = (string) file_get_contents(base_path('tests/Fixtures/databases/supabase.sql'));
    [$process, $sql] = importRun(DatabaseType::Postgresql, 'https://files.example.com/supabase.sql', ['curl' => importSays($dump)]);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and($process->getOutput())->toContain("@@tables 4\n@@wanted vector\n@@left pg_stat_statements uuid-ossp supabase_vault pg_graphql pg_cron\n")
        ->and($sql)->not->toMatch('/^(CREATE|ALTER|COMMENT ON) EVENT TRIGGER|^ +EXECUTE FUNCTION extensions|^COPY (cron|vault)\.|0 3 \* \* \*|cron\.jobid_seq|PUBLICATION/m')
        ->and($sql)->toContain("COPY auth.users (id, email) FROM stdin;\n")
        ->and($sql)->toContain("1\tCREATE EVENT TRIGGER in a row\n2\tCOPY cron.job (id) FROM stdin;\n\\.\n")
        ->and($sql)->toContain("setval('public.\"Odd (name)_id_seq\"', 2, true)")
        ->and($sql)->toContain("setval('public.documents_n_seq', 2, true)")
        ->and($sql)->toContain('CREATE POLICY "Give access TO own" ON public.profiles FOR SELECT USING (')
        ->and($sql)->toContain('CREATE POLICY "Anyone reads" ON public.documents FOR SELECT USING (true);')
        ->and($sql)->toContain('CREATE POLICY writes ON public.documents AS RESTRICTIVE FOR INSERT WITH CHECK (')
        ->and($sql)->toContain('CREATE POLICY everyone ON public.documents FOR DELETE USING (false);');
});

test('data for a table the dump never made is only dropped once an extension was left out', function () {
    $dump = "--\n-- PostgreSQL database dump\n--\nCREATE EXTENSION IF NOT EXISTS vector WITH SCHEMA extensions;\nCREATE TABLE shop.notes (id integer);\nCOPY elsewhere.rows (id) FROM stdin;\n7\n\\.\nCOPY extensions.spatial_ref_sys (srid) FROM stdin;\n9\n\\.\n";
    $sql = fn(string $dump): string => (string) importRun(DatabaseType::Postgresql, 'https://files.example.com/dump.sql', ['curl' => importSays($dump)])[1];

    expect($sql($dump))->toContain("COPY elsewhere.rows (id) FROM stdin;\n7\n")->toContain("COPY extensions.spatial_ref_sys (srid) FROM stdin;\n9\n")
        ->and($sql(str_replace('CREATE TABLE', "CREATE EXTENSION IF NOT EXISTS pg_cron WITH SCHEMA pg_catalog;\nCREATE TABLE", $dump)))->not->toContain('elsewhere')->toContain("COPY extensions.spatial_ref_sys (srid) FROM stdin;\n9\n");
});

test('a MySQL dump loads into a database with another name, whatever made it', function (string $version, string $collation) {
    [$process, $sql] = importRun(DatabaseType::Mysql, 'https://files.example.com/shop.sql', ['curl' => importSays(IMPORT_MYSQL_DUMP)], answer: $version);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and($sql)->not->toContain('GTID_PURGED')
        ->and($sql)->not->toContain('9b1deb4d')
        ->and($sql)->not->toContain('LOG_BIN')
        ->and($sql)->not->toContain('old_shop')
        ->and($sql)->not->toContain('DEFINER')
        ->and($sql)->not->toContain('sandbox')
        ->and($sql)->toContain("COLLATE={$collation};")
        ->and($sql)->toContain("INSERT INTO `notes` VALUES (1,'USE `x`; utf8mb4_0900_ai_ci');")
        ->and($sql)->toContain('TRIGGER `t` BEFORE INSERT')
        ->and($sql)->toContain($collation === 'utf8mb4_unicode_ci' ? "'STRICT_TRANS_TABLES,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION'" : "'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'")
        ->and($process->getOutput())->toContain('@@tables 1');
})->with([
    'into MySQL' => ['8.4.13', 'utf8mb4_0900_ai_ci'],
    'into MariaDB' => ['11.8.3-MariaDB', 'utf8mb4_unicode_ci'],
]);

test("a compressed dump and PostgreSQL's own format are unpacked first", function (string $curl, array $tools) {
    [$process, $sql] = importRun(DatabaseType::Postgresql, 'https://files.example.com/shop.dump', ['curl' => $curl, ...$tools]);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and($sql)->toContain('CREATE TABLE public.notes');
})->with([
    'gzip' => [fn() => "printf 'CREATE TABLE public.notes (id bigint);\\n' | gzip", []],
    'custom' => [fn() => "printf 'PGDMP\\001\\020'", ['pg_restore' => 'cat > /dev/null; echo "CREATE TABLE public.notes (id bigint);"']],
    'custom, then gzip' => [fn() => "printf 'PGDMP\\001\\020' | gzip", ['pg_restore' => 'cat > /dev/null; echo "CREATE TABLE public.notes (id bigint);"']],
]);

test('a file that is no dump is refused with what it is', function (DatabaseType $type, string $curl, string $says) {
    [$process, $sql, $left] = importRun($type, 'https://files.example.com/shop', ['curl' => $curl], answer: '8.4.13');

    expect($process->getExitCode())->toBe(1)
        ->and(trim($process->getOutput()))->toBe("coresmith-import: {$says}")
        ->and($sql)->toBeNull()
        ->and($left)->toBe('');
})->with([
    'a web page' => [DatabaseType::Postgresql, fn() => 'echo "<!DOCTYPE html><html><body>Sign in</body></html>"', 'page'],
    'nothing' => [DatabaseType::Postgresql, fn() => 'true', 'empty'],
    'a zip' => [DatabaseType::Mysql, fn() => "printf 'PK\\003\\004abc'", 'format'],
    'a picture' => [DatabaseType::Mysql, fn() => "printf '\\211PNG\\r\\n\\032\\n\\000\\000'", 'format'],
    'the other engine' => [DatabaseType::Mysql, fn() => "printf 'PGDMP\\001\\020'", 'other'],
]);

test('what fetches the data runs as nobody, and can never reach the cloud provider\'s own services', function (DatabaseType $type, string $address, string $tool) {
    [$process] = importRun($type, $address, ['systemd-run' => 'echo "$*" >&2; exit 1', $tool => 'exit 0']);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toContain('--property=User=nobody --property=IPAddressDeny=169.254.0.0/16 fe80::/10 fd00:ec2::254/128 100.100.100.200/32 --property=IPAddressAllow=')
        ->toContain('LANG=C.UTF-8 ')->toContain(" {$tool} ");
})->with([
    'a link' => [DatabaseType::Mysql, 'https://files.example.com/shop.sql', 'curl'],
    'PostgreSQL' => [DatabaseType::Postgresql, 'postgres://shop:secret@db.example.com/live', 'pg_dump'],
    'MySQL' => [DatabaseType::Mysql, 'mysql://shop:secret@db.example.com/live', 'mysqldump'],
]);

test('data from outside is only loaded where PostgreSQL can keep it from running commands', function () {
    [$process, $sql] = importRun(DatabaseType::Postgresql, 'https://files.example.com/shop.sql', ['psql' => 'echo "General"', 'curl' => importSays(IMPORT_POSTGRES_DUMP)]);

    expect($process->getExitCode())->toBe(1)
        ->and(trim($process->getOutput()))->toBe('coresmith-import: old')
        ->and($sql)->toBeNull();
});

test('an import never fills the disk', function (string $room, string $curl) {
    [$process, $sql, $left] = importRun(DatabaseType::Mysql, 'https://files.example.com/shop.sql', ['curl' => $curl], room: $room, answer: '8.4.13');

    expect($process->getExitCode())->toBe(1)
        ->and(trim($process->getOutput()))->toBe('coresmith-import: full')
        ->and($sql)->toBeNull()
        ->and($left)->toBe('');
})->with([
    'no room to start with' => ['0', fn() => 'echo "CREATE TABLE a (id int);"'],
    'a file bigger than the room' => ['4096', fn() => 'for i in $(seq 1 500); do echo "INSERT INTO a VALUES ($i);"; done'],
]);

test('an import keeps pgvector where the server can have it, and leaves it out where it cannot', function (string $os, string $version, bool $external, string $available, bool $keeps) {
    $server = Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => $os, 'os_version' => $version]);
    $database = ManagedDatabase::factory()->for($server)->create(['type' => DatabaseType::Postgresql, 'name' => 'shop', 'is_external' => $external]);
    $transport = (new FakeSSHTransport)->respondTo('pg_available_extension_versions', $available)->respondTo('mktemp', "/tmp/tmp.ImPoRt1234\n");

    app(DatabaseImport::class)->bring((new SSHConnection($server, $transport))->connect(), $database, DataSource::read(DatabaseType::Postgresql, 'postgres://shop:secret@db.example.com/live'), '/var/coresmith/backups/shop/shop-20261216080000.sql.gz');

    expect(str_contains((string) collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'coresmith-import')), ' vector '))->toBe($keeps);
})->with([
    'Coresmith installs it' => ['ubuntu', '24.04', false, "pg_trgm\n", true],
    'the server has it' => ['rocky', '9.8', false, "pg_trgm\nvector\n", true],
    'nobody can' => ['rocky', '9.8', false, "pg_trgm\n", false],
    "somebody else's PostgreSQL without it" => ['ubuntu', '24.04', true, "pg_trgm\n", false],
]);

test("an import first adds the extensions a Red Hat family server keeps apart, unless its PostgreSQL isn't Coresmith's", function (string $os, bool $external, bool $adds) {
    $server = Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => $os]);
    $database = ManagedDatabase::factory()->for($server)->create(['type' => DatabaseType::Postgresql, 'name' => 'shop', 'is_external' => $external]);
    $transport = (new FakeSSHTransport)->respondTo('postgresql-contrib', 'Cannot download repomd.xml', 1)->respondTo('mktemp', "/tmp/tmp.ImPoRt1234\n");

    app(DatabaseImport::class)->bring((new SSHConnection($server, $transport))->connect(), $database, DataSource::read(DatabaseType::Postgresql, 'postgres://shop:secret@db.example.com/live'), '/var/coresmith/backups/shop/shop-20261216080000.sql.gz');

    $commands = collect($transport->commands());
    $added = $commands->search(fn(string $command): bool => str_contains($command, 'postgresql-contrib'));

    expect($added !== false)->toBe($adds)
        ->and($commands->search(fn(string $command): bool => str_contains($command, 'pg_available_extension_versions')))->toBeGreaterThan((int) $added)
        ->and($commands->contains(fn(string $command): bool => str_contains($command, 'coresmith-import')))->toBeTrue();
})->with([
    'Rocky Linux' => ['rocky', false, true],
    'Ubuntu' => ['ubuntu', false, false],
    "somebody else's PostgreSQL" => ['rocky', true, false],
]);

test('the address never reaches a command line, and its file goes even when the copy fails', function (DatabaseType $type, string $address, string $file) {
    $server = Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu']);
    $database = ManagedDatabase::factory()->for($server)->create(['type' => $type, 'name' => 'shop']);
    $transport = (new FakeSSHTransport)->respondTo('coresmith-import', 'connection to server at "db.example.com" failed: FATAL: password authentication failed for user "shop"', 1)->respondTo('mktemp', "/tmp/tmp.ImPoRt1234\n");

    expect(fn() => app(DatabaseImport::class)->bring((new SSHConnection($server, $transport))->connect(), $database, DataSource::read($type, $address), DatabaseManager::BACKUP_ROOT . '/shop/shop-20261216080000.sql.gz'))
        ->toThrow(ImportFailed::class, 'refused the user or password.');

    expect(implode("\n", $transport->commands()))->not->toContain('S3cr')
        ->and($transport->uploads()['/tmp/tmp.ImPoRt1234'])->toBe($file)
        ->and($transport->commands())->toContain("chown nobody '/tmp/tmp.ImPoRt1234' && chmod 600 '/tmp/tmp.ImPoRt1234'", "rm -f '/tmp/tmp.ImPoRt1234'");
})->with([
    'postgres' => [DatabaseType::Postgresql, 'postgres://shop:S3cr%3At@db.example.com:6543/live', "db.example.com:6543:live:shop:S3cr\\:t\n"],
    'mysql' => [DatabaseType::Mysql, 'mysql://shop:S3cr%22t@db.example.com/live', "[client]\nhost=\"db.example.com\"\nport=3306\nuser=\"shop\"\npassword=\"S3cr\\\"t\"\nprotocol=tcp\n"],
    'a signed link' => [DatabaseType::Mysql, 'https://files.example.com/shop.sql.gz?sig=S3cret', "url = \"https://files.example.com/shop.sql.gz?sig=S3cret\"\n"],
]);

test('what stopped a copy is said plainly, with what to do', function (string $output, string $message) {
    $server = Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'name' => 'forge-01', 'ip_address' => '203.0.113.7']);
    $database = ManagedDatabase::factory()->for($server)->create(['type' => DatabaseType::Postgresql, 'name' => 'shop']);
    $transport = (new FakeSSHTransport)->respondTo('coresmith-import', $output, 1)->respondTo('mktemp', "/tmp/tmp.ImPoRt1234\n");

    expect(fn() => app(DatabaseImport::class)->bring((new SSHConnection($server, $transport))->connect(), $database, DataSource::read(DatabaseType::Postgresql, 'postgres://shop:secret@db.example.com/live'), '/var/coresmith/backups/shop/shop-20261216080000.sql.gz'))
        ->toThrow(ImportFailed::class, $message);
})->with([
    ['coresmith-import: full', "There isn't room for it on forge-01: its disk would go past 85%. Free some space, then try again."],
    ['coresmith-import: old', 'PostgreSQL on forge-01 is missing a security update it needs before it can load data from outside.'],
    ['pg_dump: error: aborting because of server version mismatch', 'db.example.com runs a newer PostgreSQL than forge-01.'],
    ['could not translate host name "db.example.com" to address', "forge-01 can't find db.example.com. Check the address."],
    ['connection to server at "db.example.com" (198.51.100.4), port 5432 failed: timeout expired', "db.example.com doesn't let forge-01 in. Allow 203.0.113.7 there, then try again."],
    ["curl: (7) Failed to connect to db.example.com port 443 after 2 ms: Couldn't connect to server", "db.example.com doesn't let forge-01 in."],
    ['FATAL:  no pg_hba.conf entry for host "203.0.113.7"', "db.example.com doesn't let forge-01 in."],
    ['FATAL:  database "live" does not exist', 'db.example.com has no database called live that shop can open.'],
    ['curl: (22) The requested URL returned error: 403', 'The link answered 403. Check it opens without signing in.'],
    ['pg_dump: error: something new', 'pg_dump: error: something new'],
]);
