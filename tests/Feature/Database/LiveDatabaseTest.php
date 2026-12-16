<?php

declare(strict_types=1);

use App\Enums\DatabaseAccess;
use App\Enums\DatabaseType;
use App\Exceptions\DatabaseUserTaken;
use App\Exceptions\ExtensionRefused;
use App\Jobs\BackupDatabase;
use App\Jobs\RestoreDatabase;
use App\Models\DatabaseUser;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseBackups;
use App\Services\Database\DatabaseHealth;
use App\Services\Database\DatabaseIsolation;
use App\Services\Database\DatabaseManager;
use App\Services\Database\DatabaseUsers;
use App\Services\Database\PostgresExtensions;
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
