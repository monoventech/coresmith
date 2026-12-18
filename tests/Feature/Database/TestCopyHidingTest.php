<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Exceptions\HidingRefused;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DataColumn;
use App\Services\Database\DataTable;
use App\Services\Database\TestCopies\DataHider;
use App\Services\Database\TestCopies\HiddenColumn;
use App\Services\SSH\SSHConnection;
use Tests\Support\FakeSSHTransport;

function hidingTable(string $name, array $columns, ?string $schema = null, bool $view = false): DataTable
{
    return new DataTable($schema, $name, $view, 10, 8192, array_map(fn(array $column): DataColumn => new DataColumn(...$column), $columns));
}

function hidingCopy(DatabaseType $type): array
{
    $server = Server::factory()->active()->create(['name' => 'forge-01']);
    $copy = ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => $type, 'name' => 'shop_test', 'db_user' => 'shop_test', 'status' => ManagedDatabase::READY, 'is_external' => false]);
    $transport = new FakeSSHTransport;

    return [$copy, $transport, (new SSHConnection($server, $transport))->connect()];
}

test('each kind of hiding gives a stand-in that keeps unset and blank values, fits the column and never comes from the real value alone', function (DatabaseType $type, array $wanted) {
    $hides = [new HiddenColumn(null, 'users', 'email', HiddenColumn::EMAIL), new HiddenColumn(null, 'users', 'name', HiddenColumn::TEXT), new HiddenColumn(null, 'users', 'note', HiddenColumn::EMPTY), new HiddenColumn(null, 'users', 'phone', HiddenColumn::EMPTY)];
    $facts = [$hides[0]->key() => ['length' => 20, 'nullable' => false], $hides[1]->key() => ['length' => null, 'nullable' => true], $hides[2]->key() => ['length' => null, 'nullable' => true], $hides[3]->key() => ['length' => 30, 'nullable' => false]];

    $sql = DataHider::statements($type, $hides, $facts, 'salt');

    expect($sql)->toContain(...$wanted)->and(substr_count($sql, 'UPDATE '))->toBe(1);
})->with([
    'PostgreSQL' => [DatabaseType::Postgresql, [
        'UPDATE "public"."users" SET',
        "\"email\" = CASE WHEN \"email\" IS NULL OR \"email\" = '' THEN \"email\" ELSE left('user_' || left(md5('salt' || \"email\"::text), 16) || '@example.invalid', 20) END",
        "\"name\" = CASE WHEN \"name\" IS NULL OR \"name\" = '' THEN \"name\" ELSE 'hidden_' || left(md5('salt' || \"name\"::text), 16) END",
        '"note" = NULL',
        "\"phone\" = ''",
        "BEGIN;\nSET LOCAL search_path = pg_catalog;\nSET LOCAL row_security = off;\nSELECT 'coresmith-hiding users';\n",
        "\nCOMMIT;\nANALYZE \"public\".\"users\";\n",
    ]],
    'MySQL' => [DatabaseType::Mysql, [
        'UPDATE `users` SET',
        "`email` = CASE WHEN `email` IS NULL OR `email` = '' THEN `email` ELSE LEFT(CONCAT('user_', LEFT(MD5(CONCAT('salt', `email`)), 16), '@example.invalid'), 20) END",
        "`name` = CASE WHEN `name` IS NULL OR `name` = '' THEN `name` ELSE CONCAT('hidden_', LEFT(MD5(CONCAT('salt', `name`)), 16)) END",
        '`note` = NULL',
        "`phone` = ''",
        "SET SESSION FOREIGN_KEY_CHECKS = 0;\nSTART TRANSACTION;\n",
    ]],
]);

test('every table runs after its own mark, in one transaction, and odd names are quoted rather than trusted', function (DatabaseType $type, array $wanted) {
    $hides = [new HiddenColumn('sales', 'we"ird', 'back`tick', HiddenColumn::TEXT), new HiddenColumn(null, 'dot.ted', 'naïve', HiddenColumn::EMAIL), new HiddenColumn('sales', 'we"ird', "o'brien", HiddenColumn::EMPTY)];

    $sql = DataHider::statements($type, $hides, [], 'salt');

    expect($sql)->toContain(...$wanted)->and(substr_count($sql, 'UPDATE '))->toBe(2)->and(substr_count($sql, 'coresmith-hiding '))->toBe(2);
})->with([
    'PostgreSQL' => [DatabaseType::Postgresql, ['UPDATE "sales"."we""ird" SET "back`tick" = ', ', "o\'brien" = NULL;', 'UPDATE "public"."dot.ted" SET "naïve" = ', "SELECT 'coresmith-hiding we\"ird';"]],
    'MySQL' => [DatabaseType::Mysql, ['UPDATE `we"ird` SET `back``tick` = ', ', `o\'brien` = NULL;', 'UPDATE `dot.ted` SET `naïve` = ', "SELECT 'coresmith-hiding we\"ird';"]],
]);

test('PostgreSQL pauses the triggers on hidden tables and their partitions, brings each back as it was, and rebuilds the views made from them', function () {
    $hides = [new HiddenColumn(null, 'users', 'email', HiddenColumn::EMAIL)];
    $triggers = [['public', 'users', 'audit', 'O'], ['public', 'users_2026', 'sync', 'A'], ['public', 'users', 'mirror', 'R']];

    $sql = DataHider::statements(DatabaseType::Postgresql, $hides, [], 'salt', $triggers, [['public', 'user_stats'], ['reports', 'monthly']]);

    expect($sql)->toContain(
        "SET LOCAL row_security = off;\nALTER TABLE ONLY \"public\".\"users\" DISABLE TRIGGER \"audit\";\nALTER TABLE ONLY \"public\".\"users_2026\" DISABLE TRIGGER \"sync\";\nALTER TABLE ONLY \"public\".\"users\" DISABLE TRIGGER \"mirror\";\nSELECT 'coresmith-hiding users';\nUPDATE ",
        "ALTER TABLE ONLY \"public\".\"users\" ENABLE TRIGGER \"audit\";\nALTER TABLE ONLY \"public\".\"users_2026\" ENABLE ALWAYS TRIGGER \"sync\";\nALTER TABLE ONLY \"public\".\"users\" ENABLE REPLICA TRIGGER \"mirror\";\nSET LOCAL search_path TO DEFAULT;\nSELECT 'coresmith-hiding user_stats';\nREFRESH MATERIALIZED VIEW \"public\".\"user_stats\";\nSELECT 'coresmith-hiding monthly';\nREFRESH MATERIALIZED VIEW \"reports\".\"monthly\";\nCOMMIT;\nANALYZE \"public\".\"users\";\nANALYZE \"public\".\"user_stats\";\nANALYZE \"reports\".\"monthly\";\n",
    )->not->toContain('session_replication_role');
});

test('MySQL hides tables with update triggers first, so rows the triggers copy elsewhere get hidden after them', function () {
    $hides = [new HiddenColumn(null, 'audit_log', 'email', HiddenColumn::EMAIL), new HiddenColumn(null, 'Users', 'email', HiddenColumn::EMAIL), new HiddenColumn(null, 'notes', 'body', HiddenColumn::TEXT)];

    $sql = DataHider::statements(DatabaseType::Mysql, $hides, [], 'salt', [[null, 'users', 'users_audit', 'O']]);

    expect(strpos($sql, 'UPDATE `Users`'))->toBeLessThan(strpos($sql, 'UPDATE `audit_log`'))
        ->and(strpos($sql, 'UPDATE `audit_log`'))->toBeLessThan(strpos($sql, 'UPDATE `notes`'))
        ->and($sql)->not->toContain('TRIGGER');
});

test('the facts asked for are exactly the hidden columns, and the answer leaves out the ones that are gone', function () {
    $hides = [new HiddenColumn(null, 'users', 'email', HiddenColumn::EMAIL), new HiddenColumn('crm', 'leads', "o'brien", HiddenColumn::TEXT), new HiddenColumn(null, 'users', 'gone', HiddenColumn::TEXT)];

    expect(DataHider::facts(DatabaseType::Postgresql, $hides))->toContain("('public', 'users', 'email'), ('crm', 'leads', 'o''brien'), ('public', 'users', 'gone')", "t.table_type = 'BASE TABLE'", "c.table_schema NOT IN ('pg_catalog', 'information_schema') AND c.table_schema !~ '^pg_'", "c.udt_name = 'citext'")
        ->and(DataHider::facts(DatabaseType::Mysql, $hides))->toContain("('users', 'email'), ('leads', 'o''brien'), ('users', 'gone')", 'c.TABLE_SCHEMA = DATABASE()', "t.TABLE_TYPE = 'BASE TABLE'", "c.DATA_TYPE IN ('char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext')")
        ->and(DataHider::facts(DatabaseType::Postgresql, $hides))->toContain("(n.nspname, c.relname) IN (('public', 'users'), ('crm', 'leads'))", 'coalesce(p.relid::oid, c.oid) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace LEFT JOIN LATERAL pg_partition_tree(c.oid) p ON true', "NOT t.tgisinternal AND t.tgenabled <> 'D'", "c.relkind = 'm' AND c.relispopulated ORDER BY u.depth")
        ->and(DataHider::facts(DatabaseType::Mysql, $hides))->toContain("EVENT_MANIPULATION = 'UPDATE' AND EVENT_OBJECT_TABLE IN ('users', 'leads')")
        ->and(DataHider::marked("coresmith-trigger [\"public\", \"users\", \"audit\", \"O\"]\nNOTICE: hi\ncoresmith-view [\"public\", \"stats\"]\ncoresmith-trigger {\"no\": 1}\n", 'coresmith-trigger'))->toBe([['public', 'users', 'audit', 'O']]);

    $read = DataHider::read(DatabaseType::Postgresql, $hides, "NOTICE: hello\ncoresmith-hiding [null, \"users\", \"email\", 255, true]\ncoresmith-hiding [\"crm\", \"leads\", \"o'brien\", null, false]\n");
    $folded = DataHider::read(DatabaseType::Mysql, [new HiddenColumn(null, 'Users', 'Email', HiddenColumn::EMAIL)], "coresmith-hiding [null, \"users\", \"email\", 191, 1]\n");

    expect($read)->toBe([$hides[0]->key() => ['length' => 255, 'nullable' => true], $hides[1]->key() => ['length' => null, 'nullable' => false]])
        ->and(array_values($folded))->toBe([['length' => 191, 'nullable' => true]]);
});

test('emails are suggested anywhere, names and phones only in tables of people, and never keys, views, foreign tables, arrays or numbers', function () {
    $tables = [
        hidingTable('users', [['id', 'bigint', 1], ['email', 'character varying(255)'], ['first_name', 'character varying(100)'], ['password', 'character varying(255)'], ['remember_token', 'character varying(100)'], ['tags', 'text[]'], ['age', 'integer']]),
        hidingTable('orders', [['id', 'bigint', 1], ['billing_email', 'text'], ['name', 'text']]),
        hidingTable('wp_users', [['user_email', 'character varying(100)'], ['display_name', 'citext']]),
        hidingTable('products', [['name', 'text'], ['phone', 'text']]),
        hidingTable('customer_emails', [['email', 'text']], view: true),
        hidingTable('auth_user', [['email', 'text', 1], ['last_name', 'character(40)']], schema: 'django'),
        new DataTable(null, 'remote_users', false, null, null, [new DataColumn('email', 'text')], foreign: true),
    ];

    expect(array_map(fn(HiddenColumn $hide): string => "{$hide->label()} {$hide->as}", DataHider::suggest(DatabaseType::Postgresql, $tables)))->toBe([
        'users.email email', 'users.first_name text', 'orders.billing_email email', 'wp_users.user_email email', 'wp_users.display_name text', 'django.auth_user.last_name text',
    ])->and(DataHider::hideable(DatabaseType::Mysql, new DataColumn('bio', 'mediumtext')))->toBeTrue()
        ->and(DataHider::hideable(DatabaseType::Mysql, new DataColumn('state', "enum('a','b')")))->toBeFalse();
});

test('hiding stops before changing anything when a hidden column is gone, and names the table and the error, never a row', function (string $facts, string $done, string $message) {
    [$copy, $transport, $connection] = hidingCopy(DatabaseType::Postgresql);
    $transport->respondTo("-d 'shop_test' -At", $facts)->respondTo('ON_ERROR_STOP=1 -Atq', $done, 3)->respondTo('mktemp', "/tmp/tmp.hide\n");
    $hides = [new HiddenColumn(null, 'users', 'email', HiddenColumn::EMAIL), new HiddenColumn(null, 'users', 'username', HiddenColumn::EMPTY)];

    $refused = rescue(fn() => app(DataHider::class)->hide($connection, $copy, $hides, 'T3mpPassw0rd'), fn(HidingRefused $e): HidingRefused => $e, false);

    expect($refused)->toBeInstanceOf(HidingRefused::class)->and($refused->getMessage())->toBe($message)
        ->and(collect($transport->commands())->contains(fn(string $command): bool => str_contains($command, 'ON_ERROR_STOP=1 -Atq')))->toBe($message !== 'users.username is missing');
})->with([
    'a column that is gone' => ["coresmith-hiding [null, \"users\", \"email\", 255, true]\n", '', 'users.username is missing'],
    'an update the engine refused' => ["coresmith-hiding [null, \"users\", \"email\", 255, true]\ncoresmith-hiding [null, \"users\", \"username\", 40, false]\n", "BEGIN\nSET\ncoresmith-hiding users\nERROR:  duplicate key value violates unique constraint \"users_username_key\"\nDETAIL:  Key (username)=(ada@real.example) already exists.\n", 'users: duplicate key value violates unique constraint "users_username_key"'],
]);

test('a system catalog, a view or a column that is not text never gets an UPDATE, because the copy reports no such column', function () {
    [$copy, $transport, $connection] = hidingCopy(DatabaseType::Postgresql);
    $transport->respondTo("-d 'shop_test' -At", '');

    $refused = rescue(fn() => app(DataHider::class)->hide($connection, $copy, [new HiddenColumn('pg_catalog', 'pg_authid', 'rolname', HiddenColumn::TEXT)], 'T3mpPassw0rd'), fn(HidingRefused $e): HidingRefused => $e, false);

    expect($refused?->missing)->toBe('pg_catalog.pg_authid.rolname')->and(collect($transport->sent())->filter(fn(array $sent): bool => str_contains($sent[1], 'UPDATE')))->toBeEmpty();
});

test('PostgreSQL hides as the copy\'s own user through a password file it removes after, and reads the facts as nobody but itself', function () {
    [$copy, $transport, $connection] = hidingCopy(DatabaseType::Postgresql);
    $transport->respondTo("-d 'shop_test' -At", "coresmith-hiding [null, \"users\", \"email\", 255, true]\ncoresmith-trigger [\"public\", \"users\", \"audit\", \"O\"]\ncoresmith-view [\"public\", \"user_stats\"]\n")->respondTo('mktemp', "/tmp/tmp.hide\n");

    app(DataHider::class)->hide($connection, $copy, [new HiddenColumn(null, 'users', 'email', HiddenColumn::EMAIL)], 'T3mpPassw0rd');

    $commands = $transport->commands();
    $owner = collect($commands)->first(fn(string $command): bool => str_contains($command, 'ON_ERROR_STOP=1 -Atq'));
    expect($owner)->toContain("runuser -u nobody -- env PGPASSFILE='/tmp/tmp.hide' psql -X -h 127.0.0.1 -p {$copy->port} -U 'shop_test' -d 'shop_test'")
        ->and($transport->inputFor('ON_ERROR_STOP=1 -Atq'))->toContain('DISABLE TRIGGER "audit"', 'UPDATE "public"."users" SET "email"', 'REFRESH MATERIALIZED VIEW "public"."user_stats"')
        ->and($transport->inputFor("-d 'shop_test' -At"))->not->toContain('UPDATE')->not->toContain('T3mpPassw0rd')
        ->and($transport->uploads()['/tmp/tmp.hide'])->toBe("127.0.0.1:{$copy->port}:shop_test:shop_test:T3mpPassw0rd\n")
        ->and(end($commands))->toContain('rm -f')->toContain('/tmp/tmp.hide')
        ->and(implode("\n", $commands))->not->toContain('T3mpPassw0rd');
});

test('hiding sends its statements on stdin, with a fresh salt each time, to the copy only', function () {
    [$copy, $transport, $connection] = hidingCopy(DatabaseType::Mysql);
    $transport->respondTo("-D 'shop_test'", "coresmith-hiding [null, \"users\", \"email\", 255, 1]\n");
    $hide = [new HiddenColumn(null, 'users', 'email', HiddenColumn::EMAIL)];

    app(DataHider::class)->hide($connection, $copy, $hide, 'unused');
    app(DataHider::class)->hide($connection, $copy, $hide, 'unused');

    $sent = array_values(array_filter(array_column($transport->sent(), 1), fn(string $input): bool => str_contains($input, 'UPDATE `')));
    preg_match_all("/MD5\\(CONCAT\\('([^']+)'/", implode("\n", $sent), $salts);
    expect($sent)->toHaveCount(2)->and(array_unique($salts[1]))->toHaveCount(2)
        ->and(implode("\n", $transport->commands()))->not->toContain('UPDATE')->toContain("mysql --protocol=socket -NBr -D 'shop_test'");
});
