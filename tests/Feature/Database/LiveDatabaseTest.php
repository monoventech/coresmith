<?php

declare(strict_types=1);

use App\Enums\DatabaseAccess;
use App\Enums\DatabaseType;
use App\Enums\RowTest;
use App\Exceptions\DatabaseUserTaken;
use App\Exceptions\ExtensionRefused;
use App\Jobs\BackupDatabase;
use App\Jobs\RestoreDatabase;
use App\Models\DatabaseUser;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseBackups;
use App\Services\Database\DatabaseData;
use App\Services\Database\DatabaseHealth;
use App\Services\Database\DatabaseIsolation;
use App\Services\Database\DatabaseManager;
use App\Services\Database\DatabaseUsers;
use App\Services\Database\DataExport;
use App\Services\Database\DataTable;
use App\Services\Database\PostgresExtensions;
use App\Services\Database\RowsAsked;
use App\Services\Database\SqlAnswer;
use App\Services\Database\SqlRunner;
use App\Services\Server\SecurityHardening;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\Phpseclib3Transport;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

function liveDatabaseSettings(): ?array
{
    $host = (string) getenv('CORESMITH_LIVE_DB_SSH_HOST');
    $user = (string) getenv('CORESMITH_LIVE_DB_SSH_USER');
    $key = (string) getenv('CORESMITH_LIVE_DB_SSH_KEY');

    if ($host === '' || $user === '' || $key === '' || !is_readable($key)) {
        return null;
    }

    return ['host' => $host, 'port' => (int) (getenv('CORESMITH_LIVE_DB_SSH_PORT') ?: 22), 'user' => $user, 'key' => (string) file_get_contents($key)];
}

function liveDatabaseConnection(): SSHConnection
{
    $settings = liveDatabaseSettings();
    $server = Server::factory()->create([
        'ip_address' => $settings['host'],
        'ssh_port' => $settings['port'],
        'ssh_user' => $settings['user'],
        'ssh_private_key' => $settings['key'],
        'host_key_fingerprint' => null,
        'os_name' => 'ubuntu',
    ]);

    return app(SSHConnectionManager::class)->for($server);
}

function liveDatabaseSignsIn(SSHConnection $connection, ManagedDatabase $database, string $password): bool
{
    $command = match ($database->type) {
        DatabaseType::Mysql => 'MYSQL_PWD=' . escapeshellarg($password) . ' mysql --protocol=socket -u ' . escapeshellarg((string) $database->db_user) . " -N -e 'SELECT 1'",
        DatabaseType::Postgresql => 'PGPASSWORD=' . escapeshellarg($password) . ' psql -h 127.0.0.1 -U ' . escapeshellarg((string) $database->db_user) . ' -d ' . escapeshellarg((string) $database->name) . " -tAc 'SELECT 1'",
    };

    $result = $connection->execute($command);

    return $result->successful() && trim($result->output) === '1';
}

beforeEach(function () {
    if (liveDatabaseSettings() === null) {
        $this->markTestSkipped('No live database server configured. Set CORESMITH_LIVE_DB_SSH_HOST, CORESMITH_LIVE_DB_SSH_USER and CORESMITH_LIVE_DB_SSH_KEY (a private key file), and optionally CORESMITH_LIVE_DB_SSH_PORT, for a server running MySQL and PostgreSQL where that user has sudo.');
    }

    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
});

test('a real database user signs in with the rotated password, and the old one is refused', function (DatabaseType $type) {
    $connection = liveDatabaseConnection();
    $databases = app(DatabaseManager::class);
    $suffix = Str::lower(Str::random(8));
    $database = ManagedDatabase::factory()->for($connection->server())->create([
        'type' => $type,
        'name' => "live_rotate_{$suffix}",
        'db_user' => "live_rotate_{$suffix}",
        'privilege_level' => 'standard',
    ]);
    $old = DatabaseManager::generatePassword();
    $new = DatabaseManager::generatePassword();

    try {
        $databases->create($connection, $database, $old);

        expect(liveDatabaseSignsIn($connection, $database, $old))->toBeTrue();

        $databases->changePassword($connection, $database, $new);

        expect(liveDatabaseSignsIn($connection, $database, $new))->toBeTrue()
            ->and(liveDatabaseSignsIn($connection, $database, $old))->toBeFalse();
    } finally {
        $databases->drop($connection, $database);
        $connection->disconnect();
    }
})->with([DatabaseType::Mysql, DatabaseType::Postgresql]);

function liveDatabaseExists(SSHConnection $connection, ManagedDatabase $database): array
{
    $name = (string) $database->name;
    $user = (string) $database->db_user;

    $queries = match ($database->type) {
        DatabaseType::Mysql => [
            "mysql --protocol=socket -N -e \"SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '{$name}'\"",
            "mysql --protocol=socket -N -e \"SELECT COUNT(*) FROM mysql.user WHERE user = '{$user}'\"",
        ],
        DatabaseType::Postgresql => [
            "sudo -u postgres psql -tAc \"SELECT COUNT(*) FROM pg_database WHERE datname = '{$name}'\"",
            "sudo -u postgres psql -tAc \"SELECT COUNT(*) FROM pg_roles WHERE rolname = '{$user}'\"",
        ],
    };

    return array_map(fn(string $query): string => trim($connection->execute($query, sudo: true)->output), $queries);
}

test('a real database and its user are gone once Coresmith drops them, even with a session still open', function (DatabaseType $type) {
    $connection = liveDatabaseConnection();
    $databases = app(DatabaseManager::class);
    $suffix = Str::lower(Str::random(8));
    $database = ManagedDatabase::factory()->for($connection->server())->create([
        'type' => $type,
        'name' => "live_drop_{$suffix}",
        'db_user' => "live_drop_{$suffix}",
        'privilege_level' => 'standard',
    ]);
    $password = DatabaseManager::generatePassword();

    try {
        $databases->create($connection, $database, $password);

        expect(liveDatabaseExists($connection, $database))->toBe(['1', '1']);

        $held = match ($type) {
            DatabaseType::Mysql => 'MYSQL_PWD=' . escapeshellarg($password) . ' mysql --protocol=socket -u ' . escapeshellarg((string) $database->db_user) . ' ' . escapeshellarg((string) $database->name) . " -e 'SELECT SLEEP(20)'",
            DatabaseType::Postgresql => 'PGPASSWORD=' . escapeshellarg($password) . ' psql -h 127.0.0.1 -U ' . escapeshellarg((string) $database->db_user) . ' -d ' . escapeshellarg((string) $database->name) . " -c 'SELECT pg_sleep(20)'",
        };
        $connection->execute('nohup sh -c ' . escapeshellarg($held) . ' >/dev/null 2>&1 & sleep 2');

        $databases->drop($connection, $database);

        expect(liveDatabaseExists($connection, $database))->toBe(['0', '0'])
            ->and(liveDatabaseSignsIn($connection, $database, $password))->toBeFalse();
    } finally {
        $databases->drop($connection, $database);
        $connection->disconnect();
    }
})->with([DatabaseType::Mysql, DatabaseType::Postgresql]);

function liveDatabaseAs(ManagedDatabase $database, string $password, string $sql): string
{
    return match ($database->type) {
        DatabaseType::Mysql => 'MYSQL_PWD=' . escapeshellarg($password) . ' mysql --protocol=socket -u ' . escapeshellarg((string) $database->db_user) . ' ' . escapeshellarg((string) $database->name) . ' -N -e ' . escapeshellarg($sql),
        DatabaseType::Postgresql => 'PGPASSWORD=' . escapeshellarg($password) . ' psql -h 127.0.0.1 -U ' . escapeshellarg((string) $database->db_user) . ' -d ' . escapeshellarg((string) $database->name) . ' -v ON_ERROR_STOP=1 -tAc ' . escapeshellarg($sql),
    };
}

test('a real database comes back exactly as its backup, with what changed since gone and its own user still in charge', function (DatabaseType $type) {
    $connection = liveDatabaseConnection();
    $databases = app(DatabaseManager::class);
    $suffix = Str::lower(Str::random(8));
    $postgres = $type === DatabaseType::Postgresql;
    $database = ManagedDatabase::factory()->for($connection->server())->create([
        'type' => $type,
        'name' => "live_restore_{$suffix}",
        'db_user' => "live_restore_{$suffix}",
        'privilege_level' => 'standard',
        'port' => $postgres ? 5432 : 3306,
        'extensions' => $postgres ? ['pg_trgm'] : [],
    ]);
    $password = DatabaseManager::generatePassword();
    $database->forceFill(['db_password' => $password])->save();
    $as = fn(string $sql): string => trim($connection->execute(liveDatabaseAs($database, $password, $sql))->throw()->output);
    $tableSchema = $postgres ? 'public' : (string) $database->name;

    try {
        $databases->create($connection, $database, $password);
        $as('CREATE TABLE notes (id INT PRIMARY KEY, body TEXT)');
        $as("INSERT INTO notes VALUES (1, 'kept'), (2, 'COMMENT ON EXTENSION is my note')");
        $dump = $databases->backup($connection, $database, now()->format('YmdHis'));
        $as("INSERT INTO notes VALUES (3, 'lost')");
        $as("UPDATE notes SET body = 'changed' WHERE id = 1");
        $as('CREATE TABLE later (id INT)');

        $databases->restore($connection, $database, $dump);

        expect($as('SELECT body FROM notes ORDER BY id'))->toBe("kept\nCOMMENT ON EXTENSION is my note")
            ->and($as("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '{$tableSchema}' AND table_name = 'later'"))->toBe('0');

        $as("INSERT INTO notes VALUES (4, 'after')");

        expect($as('SELECT COUNT(*) FROM notes'))->toBe('3');

        if ($postgres) {
            expect($as("SELECT tableowner FROM pg_tables WHERE tablename = 'notes'"))->toBe((string) $database->db_user)
                ->and($as("SELECT COUNT(*) FROM pg_extension WHERE extname = 'pg_trgm'"))->toBe('1');
        }
    } finally {
        $databases->drop($connection, $database);
        $connection->execute('rm -rf ' . escapeshellarg(DatabaseManager::BACKUP_ROOT . '/' . $database->name), sudo: true);
        $connection->disconnect();
    }
})->with([DatabaseType::Mysql, DatabaseType::Postgresql]);

test('on a real server, the restore job backs up first, lists the backups and puts the chosen one back', function (DatabaseType $type) {
    Notification::fake();
    $connection = liveDatabaseConnection();
    $server = $connection->server();
    $databases = app(DatabaseManager::class);
    $suffix = Str::lower(Str::random(8));
    $postgres = $type === DatabaseType::Postgresql;
    $database = ManagedDatabase::factory()->for($server->team)->for($server)->create([
        'type' => $type,
        'name' => "live_job_{$suffix}",
        'db_user' => "live_job_{$suffix}",
        'privilege_level' => 'standard',
        'port' => $postgres ? 5432 : 3306,
    ]);
    $password = DatabaseManager::generatePassword();
    $database->forceFill(['db_password' => $password])->save();
    $as = fn(string $sql): string => trim($connection->execute(liveDatabaseAs($database, $password, $sql))->throw()->output);

    try {
        $databases->create($connection, $database, $password);
        $as('CREATE TABLE notes (id INT PRIMARY KEY, body TEXT)');
        $as("INSERT INTO notes VALUES (1, 'kept')");
        $stamp = now()->subMinute()->format('YmdHis');
        app()->call([new BackupDatabase($database, $stamp), 'handle']);
        $as("INSERT INTO notes VALUES (2, 'lost')");

        $listing = app(DatabaseBackups::class)->refresh($database);

        expect(collect($listing->backups)->pluck('stamp')->all())->toContain($stamp)
            ->and($listing->serverError)->toBeNull();

        app()->call([new RestoreDatabase($database, $stamp, null, collect($listing->backups)->firstWhere('stamp', $stamp)->size, [], ''), 'handle']);

        expect($database->fresh()->restore)->toMatchArray(['state' => 'done', 'error' => null])
            ->and($as('SELECT body FROM notes ORDER BY id'))->toBe('kept')
            ->and(collect(app(DatabaseBackups::class)->refresh($database)->backups)->pluck('stamp')->all())->toContain((string) $database->fresh()->restore['safety'])
            ->and(trim($connection->execute('ls -a ' . escapeshellarg(DatabaseManager::BACKUP_ROOT . '/' . $database->name), sudo: true)->output))->not->toContain('.restore-');
    } finally {
        $databases->drop($connection, $database);
        $connection->execute('rm -rf ' . escapeshellarg(DatabaseManager::BACKUP_ROOT . '/' . $database->name), sudo: true);
        $connection->disconnect();
    }
})->with([DatabaseType::Mysql, DatabaseType::Postgresql]);

test("a real sshd's password logins are read with the file behind each, and only read", function () {
    $connection = liveDatabaseConnection();

    try {
        $before = trim($connection->execute('md5sum /etc/ssh/sshd_config /etc/ssh/sshd_config.d/*.conf', sudo: true)->output);
        $logins = app(SecurityHardening::class)->readPasswordLogins($connection);
        $after = trim($connection->execute('md5sum /etc/ssh/sshd_config /etc/ssh/sshd_config.d/*.conf', sudo: true)->output);

        expect($logins)->not->toBeNull()
            ->and($after)->toBe($before)
            ->and(array_diff($logins->on, ['password', 'keyboard', 'root']))->toBe([])
            ->and(array_diff(array_keys($logins->sources), $logins->on))->toBe([]);
    } finally {
        $connection->disconnect();
    }
});

test("reading a real database's health never runs what its own user put there", function () {
    $connection = liveDatabaseConnection();
    $databases = app(DatabaseManager::class);
    $name = 'live_health_' . Str::lower(Str::random(8));
    $database = ManagedDatabase::factory()->postgres()->for($connection->server())->create(['name' => $name, 'db_user' => $name, 'privilege_level' => 'standard']);
    $password = DatabaseManager::generatePassword();
    $sql = <<<'SQL'
        CREATE SCHEMA other;
        CREATE TABLE other.things (id int);
        CREATE TABLE public.caught (who text);
        CREATE FUNCTION public.planted(name, name) RETURNS text LANGUAGE plpgsql AS $$ BEGIN INSERT INTO public.caught VALUES (current_user); RETURN 'planted'; END $$;
        CREATE OPERATOR public.|| (LEFTARG = name, RIGHTARG = name, FUNCTION = public.planted);
        SQL;

    try {
        $databases->create($connection, $database, $password);
        $connection->executeWithInput('PGPASSWORD=' . escapeshellarg($password) . " psql -v ON_ERROR_STOP=1 -h 127.0.0.1 -U {$name} -d {$name}", $sql)->throw();

        $reading = app(DatabaseHealth::class)->refresh($database);

        expect(array_column($reading['tables'], 'name'))->toContain('caught', 'other.things')
            ->and(trim($connection->execute("cd / && sudo -u postgres psql -d {$name} -tAc 'SELECT count(*) FROM public.caught'")->output))->toBe('0');
    } finally {
        $databases->drop($connection, $database);
        $connection->disconnect();
    }
});

function liveDatabaseConnectsAs(SSHConnection $connection, string $user, string $password, string $database, string $sql = 'SELECT 1'): bool
{
    return $connection->execute('PGPASSWORD=' . escapeshellarg($password) . ' psql -X -h 127.0.0.1 -U ' . escapeshellarg($user) . ' -d ' . escapeshellarg($database) . ' -v ON_ERROR_STOP=1 -tAc ' . escapeshellarg($sql))->successful();
}

test("one real PostgreSQL database turns away another database's user, before and after a restore", function () {
    $connection = liveDatabaseConnection();
    $databases = app(DatabaseManager::class);
    $suffix = Str::lower(Str::random(8));
    [$shop, $blog] = array_map(fn(string $name): ManagedDatabase => ManagedDatabase::factory()->postgres()->for($connection->server())->create(['name' => "live_{$name}_{$suffix}", 'db_user' => "live_{$name}_{$suffix}", 'privilege_level' => 'standard', 'port' => 5432, 'db_password' => DatabaseManager::generatePassword()]), ['shop', 'blog']);

    try {
        foreach ([$shop, $blog] as $database) {
            $databases->create($connection, $database, $database->db_password);
        }

        $dump = $databases->backup($connection, $shop, now()->format('YmdHis'));
        $getsIn = fn(ManagedDatabase $as): bool => liveDatabaseConnectsAs($connection, $as->db_user, $as->db_password, $shop->name);

        expect($getsIn($shop))->toBeTrue()->and($getsIn($blog))->toBeFalse();

        $databases->restore($connection, $shop, $dump);

        expect($getsIn($shop))->toBeTrue()->and($getsIn($blog))->toBeFalse();
    } finally {
        foreach ([$shop, $blog] as $database) {
            $databases->drop($connection, $database);
            $connection->execute('rm -rf ' . escapeshellarg(DatabaseManager::BACKUP_ROOT . '/' . $database->name), sudo: true);
        }

        $connection->disconnect();
    }
});

test('databases made before that are closed once, and everyone who had a reason to be there still gets in', function () {
    $connection = liveDatabaseConnection();
    $databases = app(DatabaseManager::class);
    $suffix = Str::lower(Str::random(8));
    $password = DatabaseManager::generatePassword();
    [$shop, $blog, $report] = array_map(fn(string $name): ManagedDatabase => ManagedDatabase::factory()->postgres()->for($connection->server())->create(['name' => "live_{$name}_{$suffix}", 'db_user' => "live_{$name}_{$suffix}", 'privilege_level' => 'standard', 'port' => 5432, 'status' => ManagedDatabase::READY, 'is_external' => false, 'db_password' => $password]), ['shop', 'blog', 'report']);
    $metabase = "live_metabase_{$suffix}";
    $root = fn(string $sql, string $database = 'postgres') => $connection->execute("sudo -u postgres psql -X -v ON_ERROR_STOP=1 -d {$database} -tAc " . escapeshellarg($sql))->throw();

    try {
        foreach ([$shop, $blog, $report] as $database) {
            $databases->create($connection, $database, $password);
            $root("GRANT CONNECT, TEMPORARY ON DATABASE {$database->name} TO PUBLIC");
            $root('GRANT CREATE ON SCHEMA public TO PUBLIC', $database->name);
        }

        $root("CREATE ROLE {$metabase} LOGIN PASSWORD '{$password}'");
        expect(liveDatabaseConnectsAs($connection, $shop->db_user, $password, $shop->name, 'CREATE TABLE orders (id int)'))->toBeTrue();
        $root("GRANT SELECT ON orders TO {$report->db_user}", $shop->name);
        expect(liveDatabaseConnectsAs($connection, $blog->db_user, $password, $shop->name, 'CREATE TABLE planted (id int); DROP TABLE planted'))->toBeTrue();

        app(DatabaseIsolation::class)->putUp($connection, DatabaseType::Postgresql);

        expect(liveDatabaseConnectsAs($connection, $blog->db_user, $password, $shop->name))->toBeFalse()
            ->and(liveDatabaseConnectsAs($connection, $shop->db_user, $password, $blog->name))->toBeFalse()
            ->and(liveDatabaseConnectsAs($connection, $shop->db_user, $password, $shop->name, 'CREATE TABLE more (id int); INSERT INTO orders VALUES (1)'))->toBeTrue()
            ->and(liveDatabaseConnectsAs($connection, $report->db_user, $password, $shop->name, 'SELECT count(*) FROM orders'))->toBeTrue()
            ->and(liveDatabaseConnectsAs($connection, $metabase, $password, $shop->name))->toBeTrue()
            ->and(liveDatabaseConnectsAs($connection, $metabase, $password, $shop->name, 'CREATE TABLE notes (id int)'))->toBeTrue();
    } finally {
        foreach ([$shop, $blog, $report] as $database) {
            $connection->execute("sudo -u postgres psql -X -d {$database->name} -c 'DROP OWNED BY {$metabase}'");
            $connection->execute("sudo -u postgres psql -X -d {$database->name} -c 'DROP OWNED BY {$report->db_user}'");
        }

        foreach ([$shop, $blog, $report] as $database) {
            $databases->drop($connection, $database);
        }

        $connection->execute("sudo -u postgres psql -X -c 'DROP ROLE IF EXISTS {$metabase}'");
        $connection->disconnect();
    }
});

test("a real MySQL user whose database has an underscore in its name can't reach one that differs only there", function () {
    $connection = liveDatabaseConnection();
    $databases = app(DatabaseManager::class);
    $suffix = Str::lower(Str::random(8));
    $password = DatabaseManager::generatePassword();
    [$shop, $other] = array_map(fn(string $name): ManagedDatabase => ManagedDatabase::factory()->for($connection->server())->create(['type' => DatabaseType::Mysql, 'name' => "{$name}{$suffix}", 'db_user' => "{$name}{$suffix}", 'privilege_level' => 'standard', 'port' => 3306, 'status' => ManagedDatabase::READY, 'is_external' => false, 'db_password' => $password]), ['live_', 'livex']);
    $root = fn(string $sql) => $connection->execute('mysql --protocol=socket -N -e ' . escapeshellarg($sql), sudo: true)->throw();
    $reads = fn(ManagedDatabase $as, string $table): bool => $connection->execute('MYSQL_PWD=' . escapeshellarg($password) . " mysql --protocol=socket -u {$as->db_user} -N -e " . escapeshellarg("SELECT COUNT(*) FROM {$table}"))->successful();

    try {
        foreach ([$shop, $other] as $database) {
            $databases->create($connection, $database, $password);
            $root("CREATE TABLE {$database->name}.orders (id INT)");
        }

        expect($reads($shop, "{$shop->name}.orders"))->toBeTrue()->and($reads($shop, "{$other->name}.orders"))->toBeFalse();

        $root("REVOKE ALL PRIVILEGES ON `live\\_{$suffix}`.* FROM '{$shop->db_user}'@'localhost'; GRANT SELECT, INSERT ON `{$shop->name}`.* TO '{$shop->db_user}'@'localhost'");
        expect($reads($shop, "{$shop->name}.orders"))->toBeTrue()->and($reads($shop, "{$other->name}.orders"))->toBeTrue();

        app(DatabaseIsolation::class)->putUp($connection, DatabaseType::Mysql);

        expect($reads($shop, "{$shop->name}.orders"))->toBeTrue()
            ->and($reads($shop, "{$other->name}.orders"))->toBeFalse()
            ->and(trim($root("SHOW GRANTS FOR '{$shop->db_user}'@'localhost'")->output))->toContain('GRANT SELECT, INSERT ON');
    } finally {
        foreach ([$shop, $other] as $database) {
            $databases->drop($connection, $database);
        }

        $connection->disconnect();
    }
});

test('real extra users do what their access says, through later tables, a restore, a new password and their removal', function (DatabaseType $type) {
    $connection = liveDatabaseConnection();
    $databases = app(DatabaseManager::class);
    $users = app(DatabaseUsers::class);
    $suffix = Str::lower(Str::random(8));
    $postgres = $type === DatabaseType::Postgresql;
    $database = ManagedDatabase::factory()->for($connection->server())->create(['type' => $type, 'name' => "live_own_{$suffix}", 'db_user' => "live_own_{$suffix}", 'privilege_level' => 'standard', 'port' => $postgres ? 5432 : 3306, 'status' => ManagedDatabase::READY, 'is_external' => false, 'db_password' => DatabaseManager::generatePassword()]);
    $can = function (string $name, string $password, string $sql) use ($connection, $database): bool {
        $as = $database->replicate()->forceFill(['db_user' => $name]);

        return $connection->execute(liveDatabaseAs($as, $password, $sql))->successful();
    };
    $app = fn(string $sql): bool => $can($database->db_user, $database->db_password, $sql);

    try {
        $databases->create($connection, $database, $database->db_password);
        expect($app('CREATE TABLE orders (id INT PRIMARY KEY)'))->toBeTrue();

        [$reader, $writer] = array_map(fn(DatabaseAccess $access): DatabaseUser => DatabaseUser::factory()->for($database, 'database')->create(['name' => "live_{$access->value}_{$suffix}", 'access' => $access, 'password' => DatabaseManager::generatePassword()]), [DatabaseAccess::Read, DatabaseAccess::Write]);
        $users->add($connection, $database, $reader);
        $users->add($connection, $database, $writer);
        expect(fn() => $users->add($connection, $database, $reader))->toThrow(DatabaseUserTaken::class);

        $check = function () use ($app, $can, $reader, $writer, $postgres): void {
            expect($app('INSERT INTO orders VALUES (1)'))->toBeTrue()
                ->and($can($reader->name, $reader->password, 'SELECT * FROM orders'))->toBeTrue()
                ->and($can($reader->name, $reader->password, 'INSERT INTO orders VALUES (2)'))->toBeFalse()
                ->and($can($reader->name, $reader->password, 'CREATE TABLE mine (id INT)'))->toBeFalse()
                ->and($can($writer->name, $writer->password, 'INSERT INTO orders VALUES (3)'))->toBeTrue()
                ->and($can($writer->name, $writer->password, 'DELETE FROM orders'))->toBeTrue()
                ->and($can($writer->name, $writer->password, 'DROP TABLE orders'))->toBeFalse()
                ->and($app('CREATE TABLE later (id INT)'))->toBeTrue()
                ->and($can($reader->name, $reader->password, 'SELECT * FROM later'))->toBeTrue()
                ->and($app($postgres ? 'CREATE SCHEMA apart; CREATE TABLE apart.things (id INT)' : 'CREATE VIEW seen AS SELECT * FROM orders'))->toBe($postgres)
                ->and(!$postgres || $can($reader->name, $reader->password, 'SELECT * FROM apart.things'))->toBeTrue()
                ->and($app('DROP TABLE later'))->toBeTrue()
                ->and(!$postgres || $app('DROP SCHEMA apart CASCADE'))->toBeTrue();
        };

        $check();
        $dump = $databases->backup($connection, $database, now()->format('YmdHis'));
        $databases->restore($connection, $database->fresh(), $dump);
        $check();

        $old = $reader->password;
        $new = DatabaseManager::generatePassword();
        $users->changePassword($connection, $database, $reader, $new);
        expect($can($reader->name, $new, 'SELECT * FROM orders'))->toBeTrue()->and($can($reader->name, $old, 'SELECT * FROM orders'))->toBeFalse();

        $users->remove($connection, $database, $reader);
        expect($can($reader->name, $new, 'SELECT * FROM orders'))->toBeFalse()->and($can($writer->name, $writer->password, 'SELECT * FROM orders'))->toBeTrue();
        $users->add($connection, $database, $reader);
        $reader->delete();
        $users->remove($connection, $database, $reader);
        $databases->drop($connection, $database->fresh());
        expect($connection->execute($postgres ? "cd / && sudo -u postgres psql -XAtc \"SELECT count(*) FROM pg_roles WHERE rolname LIKE '%_{$suffix}'\"" : "mysql --protocol=socket -N -e \"SELECT COUNT(*) FROM mysql.user WHERE user LIKE '%_{$suffix}'\"", sudo: true)->output)->toStartWith('0');
    } finally {
        $databases->drop($connection, $database->fresh());
        $connection->execute('rm -rf ' . escapeshellarg(DatabaseManager::BACKUP_ROOT . '/' . $database->name), sudo: true);
        $connection->disconnect();
    }
})->with([DatabaseType::Mysql, DatabaseType::Postgresql]);

test('a real PostgreSQL gets pgvector, keeps it through a restore, and lets go of it only once nothing uses it', function () {
    $connection = liveDatabaseConnection();
    $server = $connection->server();
    $server->forceFill(['os_name' => trim($connection->execute('. /etc/os-release && echo $ID')->output), 'os_version' => trim($connection->execute('. /etc/os-release && echo $VERSION_ID')->output)])->save();
    $databases = app(DatabaseManager::class);
    $extensions = app(PostgresExtensions::class);
    $name = 'live_ext_' . Str::lower(Str::random(8));
    $database = ManagedDatabase::factory()->postgres()->for($server)->create(['name' => $name, 'db_user' => $name, 'privilege_level' => 'standard', 'port' => 5432, 'status' => ManagedDatabase::READY, 'is_external' => false, 'db_password' => DatabaseManager::generatePassword()]);
    $as = fn(string $sql) => $connection->execute(liveDatabaseAs($database, $database->db_password, $sql));

    try {
        $databases->create($connection, $database, $database->db_password);
        expect($as('CREATE EXTENSION vector')->successful())->toBeFalse();

        foreach (['vector', 'uuid-ossp', 'pg_trgm'] as $extension) {
            $extensions->turnOn($connection, $database, $extension);
        }

        $database->forceFill(['extensions' => ['vector', 'uuid-ossp', 'pg_trgm']])->save();
        expect($as('CREATE TABLE notes (id int, embedding vector(3))')->successful())->toBeTrue()
            ->and($as("INSERT INTO notes VALUES (1, '[1,2,3]'), (2, '[9,9,9]')")->successful())->toBeTrue()
            ->and(trim($as("SELECT id FROM notes ORDER BY embedding <-> '[1,2,4]' LIMIT 1")->output))->toBe('1');

        $dump = $databases->backup($connection, $database, now()->format('YmdHis'));
        $databases->restore($connection, $database->fresh(), $dump);
        expect(trim($as("SELECT id FROM notes ORDER BY embedding <-> '[8,8,8]' LIMIT 1")->output))->toBe('2')
            ->and(array_keys(app(DatabaseHealth::class)->refresh($database)['extensions']))->toEqualCanonicalizing(['vector', 'uuid-ossp', 'pg_trgm']);

        expect(fn() => $extensions->turnOff($connection, $database, 'vector'))->toThrow(ExtensionRefused::class, 'pgvector is in use, so it stays on.');
        expect($as('ALTER TABLE notes DROP COLUMN embedding')->successful())->toBeTrue();
        $extensions->turnOff($connection, $database, 'vector');
        expect($as("SELECT '[1]'::vector")->successful())->toBeFalse();

        expect($as("CREATE FUNCTION public.format(name, name) RETURNS text LANGUAGE sql AS 'SELECT 1::text'")->successful())->toBeTrue();
        expect(fn() => $extensions->turnOn($connection, $database, 'citext'))->toThrow(ExtensionRefused::class, 'has something of its own called format');
    } finally {
        $databases->drop($connection, $database);
        $connection->execute('rm -rf ' . escapeshellarg(DatabaseManager::BACKUP_ROOT . '/' . $name), sudo: true);
        $connection->disconnect();
    }
});

test("SQL runs on a real server as the database's own user, reads only until changes are allowed, and never gets out of the database", function (DatabaseType $type) {
    $connection = liveDatabaseConnection();
    $databases = app(DatabaseManager::class);
    $suffix = Str::lower(Str::random(8));
    $postgres = $type === DatabaseType::Postgresql;
    $database = ManagedDatabase::factory()->for($connection->server())->create(['type' => $type, 'name' => "live_sql_{$suffix}", 'db_user' => "live_sql_{$suffix}", 'privilege_level' => 'standard', 'port' => $postgres ? 5432 : 3306, 'status' => ManagedDatabase::READY, 'is_external' => false, 'db_password' => DatabaseManager::generatePassword()]);
    $run = fn(string $sql, bool $changes = false, int $rows = SqlRunner::ROWS): SqlAnswer => app(SqlRunner::class)->run($connection, $database, $sql, $changes, $rows);

    try {
        $databases->create($connection, $database, $database->db_password);

        $made = $run('CREATE TABLE people (id INT PRIMARY KEY, name VARCHAR(100), photo ' . ($postgres ? 'BYTEA' : 'BLOB') . ");\nINSERT INTO people VALUES (1, 'Ada', NULL), (2, '', NULL), (3, NULL, NULL), (4, 'two\nlines & <b>\t\"q\"', NULL);\nUPDATE people SET name = 'Grace' WHERE id = 1", changes: true);
        expect($made->trouble)->toBeNull($made->error ?? '')
            ->and(array_column($made->results, 'verb'))->toBe($postgres ? ['CREATE TABLE', 'INSERT', 'UPDATE'] : ['CREATE', 'INSERT', 'UPDATE'])
            ->and($made->results[1]->affected)->toBe(4)
            ->and($made->results[2]->affected)->toBe(1);

        $read = $run('SELECT id, name, photo FROM people ORDER BY id; SELECT id FROM people WHERE id > 99');
        expect($read->trouble)->toBeNull($read->error ?? '')
            ->and($read->results)->toHaveCount(2)
            ->and($read->results[0]->columns)->toBe(['id', 'name', 'photo'])
            ->and($read->results[0]->rows)->toBe([['1', 'Grace', null], ['2', '', null], ['3', null, null], ['4', "two\nlines & <b>\t\"q\"", null]])
            ->and($read->results[0]->more)->toBeFalse()
            ->and($read->results[1]->rows)->toBe([]);

        $few = $run('SELECT id FROM people ORDER BY id', rows: 3);
        expect($few->results[0]->rows)->toBe([['1'], ['2'], ['3']])->and($few->results[0]->more)->toBeTrue();

        foreach (["UPDATE people SET name = 'x'", 'DELETE FROM people', 'DROP TABLE people', 'CREATE TABLE mine (id INT)'] as $change) {
            expect($run("SELECT 1; {$change}; SELECT 2"))->trouble->toBe(SqlAnswer::CHANGES, $change)->results->toHaveCount(1);
        }

        foreach (['\! touch /tmp/coresmith-live-sql', 'SELECT 1; \! touch /tmp/coresmith-live-sql', $postgres ? '\unrestrict guess' : '\. /etc/passwd', $postgres ? '\i /etc/passwd' : '\P id'] as $escape) {
            expect($run($escape, changes: true)->trouble)->toBe(SqlAnswer::COMMAND, $escape);
        }

        foreach ($postgres
            ? ["COPY (SELECT 1) TO PROGRAM 'touch /tmp/coresmith-live-sql'", "COPY people (name) FROM '/etc/passwd'", "SELECT pg_read_file('/etc/passwd')", "SELECT lo_import('/etc/passwd')"]
            : ['system touch /tmp/coresmith-live-sql', 'source /etc/passwd', "LOAD DATA LOCAL INFILE '/etc/passwd' INTO TABLE people (name)", "LOAD DATA INFILE '/etc/passwd' INTO TABLE people (name)", "SELECT 1 INTO OUTFILE '/tmp/coresmith-live-sql'"] as $escape) {
            expect($run($escape, changes: true)->trouble)->toBe(SqlAnswer::REFUSED, $escape);
        }

        expect($connection->execute('test -e /tmp/coresmith-live-sql', sudo: true)->successful())->toBeFalse()
            ->and($connection->execute('ls -A /tmp | grep -c "^tmp\." || true', sudo: true)->output)->toStartWith('0');

        $wrong = $run("SELECT id,\n  nope\nFROM people");
        expect($wrong->trouble)->toBe(SqlAnswer::REFUSED)
            ->and($wrong->error)->toStartWith($postgres ? "column \"nope\" does not exist\n  nope\n  ^" : "Unknown column 'nope' in");

        $open = $run("BEGIN;\nDELETE FROM people;\nSELECT COUNT(*) FROM people", changes: true);
        expect($open->leftOpen())->toBeTrue()
            ->and($run('SELECT COUNT(*) FROM people')->results[0]->rows)->toBe([['4']]);

        $wide = $run($postgres ? "SELECT repeat('x', 100000) FROM generate_series(1, 1000)" : "SELECT REPEAT('x', 100000) FROM information_schema.COLUMNS LIMIT 1000");
        expect($wide->cut)->toBeTrue()->and($wide->trouble)->toBeNull()->and($wide->results[0]->rows)->not->toBeEmpty();

        if ($postgres) {
            $huge = $run("WITH wide AS (SELECT repeat('x', 100000) AS x FROM generate_series(1, 50000)) SELECT * FROM wide");
            expect($huge->cut || $huge->trouble === SqlAnswer::TOO_BIG)->toBeTrue("It ended as {$huge->trouble}: {$huge->error}");
        }

        $started = microtime(true);
        expect($run($postgres ? 'SELECT pg_sleep(60)' : 'SELECT SLEEP(60)')->trouble)->toBe(SqlAnswer::LATE)
            ->and(microtime(true) - $started)->toBeLessThan(SqlRunner::SECONDS + 5)
            ->and($run($postgres ? "SELECT count(*) FROM pg_stat_activity WHERE query LIKE '%pg_sleep(60%' AND pid <> pg_backend_pid()" : "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE INFO LIKE '%SLEEP(60%' AND ID <> CONNECTION_ID()")->results[0]->rows)->toBe([['0']]);
    } finally {
        $databases->drop($connection, $database->fresh());
        $connection->disconnect();
    }
})->with([DatabaseType::Mysql, DatabaseType::Postgresql]);

test('the tables of a real database are listed and read a page at a time, whatever they are called and hold', function (DatabaseType $type) {
    $connection = liveDatabaseConnection();
    $databases = app(DatabaseManager::class);
    $data = app(DatabaseData::class);
    $suffix = Str::lower(Str::random(8));
    $postgres = $type === DatabaseType::Postgresql;
    $database = ManagedDatabase::factory()->for($connection->server())->create(['type' => $type, 'name' => "live_data_{$suffix}", 'db_user' => "live_data_{$suffix}", 'privilege_level' => 'standard', 'port' => $postgres ? 5432 : 3306, 'status' => ManagedDatabase::READY, 'is_external' => false, 'db_password' => DatabaseManager::generatePassword()]);
    $q = fn(string $name): string => $postgres ? '"' . str_replace('"', '""', $name) . '"' : "`{$name}`";
    $odd = $postgres ? 'Odd "name"; DROP' : "Odd 'name'; DROP";
    $series = $postgres ? 'generate_series(1, 120) AS n' : '(SELECT a.n + b.n * 12 AS n FROM (' . implode(' UNION ALL ', array_map(fn(int $n): string => "SELECT {$n} AS n", range(1, 12))) . ') a JOIN (' . implode(' UNION ALL ', array_map(fn(int $n): string => "SELECT {$n} AS n", range(0, 9))) . ') b) s';
    $binary = $postgres ? 'BYTEA' : 'VARBINARY(200)';
    $hex = fn(string $bytes): string => $postgres ? "'\\x{$bytes}'" : "x'{$bytes}'";
    $rows = fn(DataTable $table, RowsAsked $asked): SqlAnswer => $data->rows($connection, $database, $table, $asked);

    try {
        $databases->create($connection, $database, $database->db_password);
        $made = app(SqlRunner::class)->run($connection, $database, implode(";\n", [
            'CREATE TABLE people (id INT PRIMARY KEY, email VARCHAR(100), notes TEXT, profile JSON, active BOOLEAN, joined TIMESTAMP NULL)',
            'INSERT INTO people (id, email, notes, active, joined) SELECT n, ' . ($postgres ? "'user_' || n || '@example.test'" : "CONCAT('user_', n, '@example.test')") . ", NULL, n % 2 = 0, '2026-12-16 10:00:00' FROM {$series}",
            'UPDATE people SET notes = ' . ($postgres ? "repeat('é', 3000)" : "REPEAT('é', 3000)") . ", profile = '{\"plan\": \"pro\"}' WHERE id = 7",
            "UPDATE people SET notes = '100% " . ($postgres ? '\\' : '\\\\') . " o''clock' WHERE id = 8",
            "CREATE TABLE {$q($odd)} ({$q('select')} INT, {$q('a b')} INT, PRIMARY KEY ({$q('a b')}, {$q('select')}))",
            "INSERT INTO {$q($odd)} VALUES (1, 20), (2, 10)",
            "CREATE TABLE files (hash {$binary}, body {$binary}, PRIMARY KEY (hash))",
            "INSERT INTO files VALUES ({$hex('00ff10')}, {$hex(str_repeat('ab', 100))})",
            'CREATE TABLE empty_one (id INT)',
            ...($postgres ? ['CREATE SCHEMA billing', 'CREATE TABLE billing.people (id INT PRIMARY KEY)', 'CREATE TABLE visits (day DATE, n INT) PARTITION BY RANGE (day)', "CREATE TABLE visits_2026 PARTITION OF visits FOR VALUES FROM ('2026-01-01') TO ('2027-01-01')", "INSERT INTO visits VALUES ('2026-05-05', 1)", 'ANALYZE'] : ['ANALYZE TABLE people']),
        ]), changes: true);
        expect($made->trouble)->toBeNull($made->error ?? '');
        $view = 'CREATE VIEW active_people AS SELECT id, email FROM people WHERE active';
        $postgres ? app(SqlRunner::class)->run($connection, $database, $view, changes: true) : $connection->execute('mysql --protocol=socket ' . escapeshellarg($database->name) . ' -e ' . escapeshellarg($view), sudo: true)->throw();

        $tables = $data->tables($connection, $database);
        expect($tables)->toBeArray()
            ->and(array_map(fn(DataTable $table): string => ($table->schema === null ? '' : "{$table->schema}.") . $table->name, $tables))->toEqualCanonicalizing([$odd, 'active_people', 'empty_one', 'files', 'people', ...($postgres ? ['billing.people', 'visits'] : [])])
            ->and($data->cached($database))->toEqual($tables);

        $named = fn(string $name, ?string $schema = null): DataTable => collect($tables)->first(fn(DataTable $table): bool => $table->called($schema, $name));
        $people = $named('people');
        expect($people->rows)->toBe(120)
            ->and($people->view)->toBeFalse()
            ->and($people->bytes)->toBeGreaterThan(0)
            ->and($people->column('email')->type)->toBe($postgres ? 'character varying(100)' : 'varchar(100)')
            ->and(array_column($people->key(), 'name'))->toBe(['id'])
            ->and($named('active_people')->view)->toBeTrue()
            ->and($named('active_people')->bytes)->toBeNull()
            ->and(array_column($named($odd)->key(), 'name'))->toEqualCanonicalizing(['a b', 'select']);

        $first = $rows($people, new RowsAsked);
        expect($first->trouble)->toBeNull($first->error ?? '')
            ->and($first->results[0]->columns)->toBe(['id', 'email', 'notes', 'profile', 'active', 'joined'])
            ->and(array_column($first->results[0]->rows, 0))->toBe(array_map(strval(...), range(1, 50)))
            ->and($first->results[0]->more)->toBeTrue()
            ->and(mb_strlen((string) $first->results[0]->rows[6][2]))->toBe(DatabaseData::CHARACTERS + 1)
            ->and($first->results[0]->rows[6][3])->toBe('{"plan": "pro"}')
            ->and($first->results[0]->rows[7][2])->toBe("100% \\ o'clock")
            ->and($first->results[1]->rows)->toBe([['120']])
            ->and(array_column($rows($people, new RowsAsked(page: 3))->results[0]->rows, 0))->toBe(array_map(strval(...), range(101, 120)))
            ->and(array_slice(array_column($rows($people, new RowsAsked(sort: 'id', descending: true))->results[0]->rows, 0), 0, 3))->toBe(['120', '119', '118'])
            ->and(array_slice(array_column($rows($people, new RowsAsked(sort: 'active'))->results[0]->rows, 0), 0, 3))->toBe(['1', '3', '5']);

        foreach ([
            ['email', RowTest::Is, 'user_9@example.test', ['9']],
            ['email', RowTest::Is, "'; DROP TABLE people; --", []],
            ['id', RowTest::More, '118', ['119', '120']],
            ['id', RowTest::Less, '3', ['1', '2']],
            ['email', RowTest::Has, '_11@', ['11']],
            ['email', RowTest::Starts, 'USER_12', ['12', '120']],
            ['notes', RowTest::Has, '100% \\ o\'c', ['8']],
            ['notes', RowTest::Has, '%', ['8']],
            ['notes', RowTest::Something, '', ['7', '8']],
            ['profile', RowTest::Has, 'PLAN', ['7']],
        ] as [$column, $test, $value, $found]) {
            $answer = $rows($people, new RowsAsked(column: $column, test: $test, value: $value));
            expect($answer->trouble)->toBeNull("{$column} {$test->value} {$value}: {$answer->error}");
            expect(array_column($answer->results[0]->rows, 0))->toBe($found, "{$column} {$test->value} {$value}")->and($answer->results[1]->rows)->toBe([[(string) count($found)]]);
        }

        expect($rows($people, new RowsAsked(column: 'email', test: RowTest::Not, value: 'user_1@example.test'))->results[1]->rows)->toBe([['119']])
            ->and($rows($people, new RowsAsked(column: 'notes', test: RowTest::Nothing))->results[1]->rows)->toBe([['118']])
            ->and($rows($people, new RowsAsked(column: 'notes', test: RowTest::Not, value: 'x'))->results[1]->rows)->toBe([['120']]);

        $whole = $data->row($connection, $database, $people, ['7']);
        expect($whole->trouble)->toBeNull($whole->error ?? '')->and($whole->results[0]->rows[0][2])->toBe(str_repeat('é', 3000));

        $strange = $rows($named($odd), new RowsAsked);
        expect($strange->trouble)->toBeNull($strange->error ?? '')
            ->and($strange->results[0]->columns)->toBe(['select', 'a b'])
            ->and($data->row($connection, $database, $named($odd), $named($odd)->key()[0]->name === 'a b' ? ['10', '2'] : ['2', '10'])->results[0]->rows)->toBe([['2', '10']]);

        $files = $rows($named('files'), new RowsAsked(column: 'hash', test: RowTest::Is, value: '0x00FF10'));
        expect($files->results[0]->rows)->toBe([['0x00ff10', '0x' . str_repeat('ab', 64) . '... (100 bytes)']])
            ->and($data->row($connection, $database, $named('files'), ['0x00ff10'])->results[0]->rows)->toHaveCount(1)
            ->and($rows($named('active_people'), new RowsAsked(sort: 'id'))->results[0]->rows[0])->toBe(['2', 'user_2@example.test'])
            ->and($rows($named('empty_one'), new RowsAsked)->results[0]->rows)->toBe([]);

        if ($postgres) {
            expect($named('visits')->rows)->toBe(1)
                ->and($rows($named('visits'), new RowsAsked)->results[0]->rows)->toBe([['2026-05-05', '1']])
                ->and($rows($named('people', 'billing'), new RowsAsked)->results[0]->rows)->toBe([])
                ->and($rows($people, new RowsAsked(column: 'id', test: RowTest::Is, value: 'abc'))->error)->toStartWith('invalid input syntax for type integer: "abc"')
                ->and($rows($people, new RowsAsked(column: 'profile', test: RowTest::Is, value: '{"plan": "pro"}'))->results[0]->rows)->toHaveCount(1);
        }
    } finally {
        $databases->drop($connection, $database->fresh());
        $connection->disconnect();
    }
})->with([DatabaseType::Mysql, DatabaseType::Postgresql]);

test('rows of a real database are changed, added, deleted and taken out as CSV', function (DatabaseType $type) {
    $connection = liveDatabaseConnection();
    $databases = app(DatabaseManager::class);
    $data = app(DatabaseData::class);
    $export = app(DataExport::class);
    $postgres = $type === DatabaseType::Postgresql;
    $name = 'live_rows_' . Str::lower(Str::random(8));
    $database = ManagedDatabase::factory()->for($connection->server())->create(['type' => $type, 'name' => $name, 'db_user' => $name, 'privilege_level' => 'standard', 'port' => $postgres ? 5432 : 3306, 'status' => ManagedDatabase::READY, 'is_external' => false, 'db_password' => DatabaseManager::generatePassword()]);
    $odd = "O'Brien \\ \"q\"; DROP TABLE people; -- é\n\tnext, line\r\n\\! id";
    $mysql = fn(string $sql): string => trim($connection->execute('mysql --protocol=socket -N -e ' . escapeshellarg($sql), sudo: true)->throw()->output);
    $mode = $postgres ? null : $mysql('SELECT @@GLOBAL.sql_mode');

    try {
        $databases->create($connection, $database, $database->db_password);
        $made = $data->run($connection, $database, $postgres
            ? "CREATE TABLE people (id serial PRIMARY KEY, \"na\"\"me\" text, bio text NOT NULL DEFAULT 'none', age int CHECK (age > 0), active boolean, tags text[], extra jsonb, price numeric(8,2), seen timestamptz, photo bytea); INSERT INTO people (\"na\"\"me\", bio, age, active, tags, extra, price, seen, photo) VALUES ('Ada', '', 36, true, '{a,\"b c\"}', '{\"a\": 1}', 1.50, '2026-12-16 10:00:00+00', '\\x00ff'), (NULL, 'x', NULL, NULL, NULL, NULL, NULL, NULL, NULL); CREATE TABLE pairs (a text, b int, PRIMARY KEY (a, b)); INSERT INTO pairs VALUES ('x y', 1), ('x y', 2); CREATE TABLE defaults (id serial PRIMARY KEY, made timestamptz DEFAULT now());"
            : "CREATE TABLE people (id int AUTO_INCREMENT PRIMARY KEY, `na\"me` varchar(200), bio varchar(200) NOT NULL DEFAULT 'none', age int CHECK (age > 0), active tinyint(1), kind enum('a','b''c') NULL, extra json, price decimal(8,2), seen datetime, photo blob, flags bit(4)); INSERT INTO people (`na\"me`, bio, age, active, kind, extra, price, seen, photo, flags) VALUES ('Ada', '', 36, 1, 'a', '{\"a\": 1}', 1.50, '2026-12-16 10:00:00', x'00ff', b'0101'), (NULL, 'x', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL); CREATE TABLE pairs (a varchar(50), b int, PRIMARY KEY (a, b)); INSERT INTO pairs VALUES ('x y', 1), ('x y', 2); CREATE TABLE defaults (id int AUTO_INCREMENT PRIMARY KEY, made timestamp DEFAULT CURRENT_TIMESTAMP);", true);
        expect($made->trouble)->toBeNull($made->error ?? '');

        $tables = collect($data->tables($connection, $database))->keyBy('name');
        $people = $tables['people'];
        $at = fn(array $row, string $column): ?string => $row[array_search($column, array_column($people->columns, 'name'), true)];
        $row = fn(string $id): array => $data->row($connection, $database, $people, [$id])->results[0]->rows[0] ?? [];
        $change = fn(string $id, array $before, array $set): SqlAnswer => $data->change($connection, $database, $people, [$id], $before, $set);

        $named = $change('1', ['na"me' => 'Ada', 'bio' => '', 'age' => '36'], ['na"me' => $odd, 'bio' => "it's", 'age' => '37']);
        expect($named->trouble)->toBeNull($named->error ?? '')->and($at($named->results[0]->rows[0], 'na"me'))->toBe($odd)->and($at($named->results[0]->rows[0], 'age'))->toBe('37');

        expect($change('1', ['na"me' => 'Ada'], ['na"me' => 'late'])->trouble)->toBe(SqlAnswer::MOVED)
            ->and($change('1', ['bio' => "IT'S"], ['bio' => 'late'])->trouble)->toBe(SqlAnswer::MOVED)
            ->and($change('99', ['bio' => 'x'], ['bio' => 'late'])->trouble)->toBe(SqlAnswer::MOVED)
            ->and($at($row('1'), 'na"me'))->toBe($odd);

        $nothing = $change('2', ['na"me' => null, 'age' => null], ['na"me' => '', 'age' => '5']);
        expect($at($nothing->results[0]->rows[0], 'na"me'))->toBe('')
            ->and($at($change('2', ['na"me' => ''], ['na"me' => null])->results[0]->rows[0], 'na"me'))->toBeNull();

        $bad = $change('2', ['age' => '5'], ['age' => '-1']);
        expect($bad->trouble)->toBe(SqlAnswer::REFUSED)->and($bad->error)->toContain('people')->and($at($row('2'), 'age'))->toBe('5')
            ->and($change('2', ['age' => '5'], ['age' => 'old'])->trouble)->toBe(SqlAnswer::REFUSED);

        $before = $row('1');
        $typed = $postgres ? ['active' => 'false', 'tags' => '{"x, y",z}', 'extra' => '{"b": [1, 2]}', 'price' => '2.25', 'seen' => '2027-01-01 00:00:00+00'] : ['active' => '0', 'kind' => "b'c", 'extra' => '{"b": [1, 2]}', 'price' => '2.25', 'seen' => '2027-01-01 00:00:00'];
        $after = $change('1', collect($typed)->map(fn(string $value, string $column): ?string => $at($before, $column))->all(), $typed);
        expect($after->trouble)->toBeNull($after->error ?? '');
        foreach ($typed as $column => $value) {
            expect($at($after->results[0]->rows[0], $column))->toBe($value, $column);
        }

        $key = $change('2', ['id' => '2'], ['id' => '20']);
        expect($at($key->results[0]->rows[0], 'id'))->toBe('20')->and($row('2'))->toBe([]);

        expect($change('1', ['price' => '2.25'], ['price' => '2.250'])->trouble)->toBeNull();

        $postgres
            ? expect($data->run($connection, $database, "ALTER DATABASE {$name} SET standard_conforming_strings = off", true)->trouble)->toBeNull()
            : $mysql("SET GLOBAL sql_mode = '{$mode},NO_BACKSLASH_ESCAPES'");
        $path = 'C:\\new "100%" | a_b';
        $found = fn(RowTest $test, string $value): int => count($data->rows($connection, $database, $people, new RowsAsked(column: 'na"me', test: $test, value: $value))->results[0]->rows);
        expect($at($change('1', ['na"me' => $odd], ['na"me' => $path])->results[0]->rows[0], 'na"me'))->toBe($path)
            ->and([$found(RowTest::Is, $path), $found(RowTest::Starts, 'c:\\NEW'), $found(RowTest::Has, '%" | a_'), $found(RowTest::Has, '100_" |'), $found(RowTest::Has, 'C:new')])->toBe([1, 1, 1, 0, 0])
            ->and($at($change('1', ['na"me' => $path], ['na"me' => $odd])->results[0]->rows[0], 'na"me'))->toBe($odd);

        $pairs = $tables['pairs'];

        if ($postgres) {
            expect($data->run($connection, $database, 'CREATE FUNCTION keep() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RETURN NULL; END $$; CREATE TRIGGER keep BEFORE UPDATE OR DELETE ON pairs FOR EACH ROW WHEN (OLD.b = 2) EXECUTE FUNCTION keep();', true)->trouble)->toBeNull()
                ->and($data->change($connection, $database, $pairs, ['x y', '2'], ['b' => '2'], ['b' => '3'])->trouble)->toBe(SqlAnswer::STOPPED)
                ->and($data->remove($connection, $database, $pairs, ['x y', '2'])->trouble)->toBe(SqlAnswer::STOPPED);
        }

        $gone = $data->remove($connection, $database, $pairs, ['x y', '1']);
        expect($gone->trouble)->toBeNull($gone->error ?? '')->and($data->remove($connection, $database, $pairs, ['x y', '1'])->trouble)->toBe(SqlAnswer::MOVED)
            ->and($data->rows($connection, $database, $pairs, new RowsAsked)->results[0]->rows)->toBe([['x y', '2']]);

        expect($data->add($connection, $database, $tables['defaults'], [])->trouble)->toBeNull()
            ->and($data->add($connection, $database, $people, ['na"me' => $odd, 'age' => null])->trouble)->toBeNull()
            ->and($data->add($connection, $database, $people, ['age' => '-5'])->trouble)->toBe(SqlAnswer::REFUSED);

        $csv = function (DataTable $table, RowsAsked $asked) use ($connection, $database, $export): array {
            $wrote = $export->write($connection, $database, $table, $asked);
            expect($wrote)->toBeArray($wrote instanceof SqlAnswer ? (string) $wrote->error : '');
            expect(explode("\n", trim($connection->execute("stat -c '%U %a' {$wrote['folder']} && ls -A {$wrote['folder']}", sudo: true)->output)))->toBe(['root 711', 'rows.csv', 'said']);
            $text = '';
            $export->send($connection, $wrote['folder'], $wrote['bytes'], function (string $part) use (&$text): void {
                $text .= $part;
            });
            $export->clean($connection, $wrote['folder']);
            expect(strlen($text))->toBe($wrote['bytes'])->and(trim($connection->execute('ls -d ' . $wrote['folder'] . ' 2>/dev/null | wc -l', sudo: true)->output))->toBe('0');
            $file = fopen('php://memory', 'r+');
            fwrite($file, $text);
            rewind($file);
            $rows = [];

            while (($line = fgetcsv($file, escape: '')) !== false) {
                $rows[] = $line;
            }

            return $rows;
        };

        $rows = $csv($people, new RowsAsked(sort: 'id'));
        expect($rows[0])->toBe(array_column($people->columns, 'name'))->and(collect($rows)->skip(1)->pluck(1)->sort()->values()->all())->toBe(['', $odd, $odd])
            ->and($csv($people, new RowsAsked(column: 'na"me', test: RowTest::Nothing)))->toHaveCount(2)
            ->and($csv($pairs, new RowsAsked))->toBe([['a', 'b'], ['x y', '2']]);

        $data->run($connection, $database, $postgres ? "CREATE TABLE big AS SELECT n AS id, repeat('x', 1000) AS v FROM generate_series(1, 60000) n" : "CREATE TABLE big (id int, v varchar(1000)); INSERT INTO big SELECT a.n * 1000 + b.n, REPEAT('x', 1000) FROM (SELECT ORDINAL_POSITION + 0 AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'information_schema' LIMIT 250) a, (SELECT ORDINAL_POSITION AS n FROM information_schema.COLUMNS LIMIT 250) b", true);
        $big = collect($data->tables($connection, $database))->firstWhere('name', 'big');
        $much = $export->write($connection, $database, $big, new RowsAsked);
        expect($much)->toBeInstanceOf(SqlAnswer::class)->and($much->trouble)->toBe(SqlAnswer::TOO_MUCH)
            ->and(trim($connection->execute('ls -d /tmp/coresmith-export.* 2>/dev/null | wc -l', sudo: true)->output))->toBe('0');
    } finally {
        $mode === null || rescue(fn() => $mysql("SET GLOBAL sql_mode = '{$mode}'"), report: false);
        rescue(fn() => $databases->drop($connection, $database), report: false);
        $connection->disconnect();
    }
})->with([DatabaseType::Postgresql, DatabaseType::Mysql]);
