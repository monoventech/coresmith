<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\RowTest;
use App\Enums\TeamRole;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\CoresmithDatabase;
use App\Services\Database\DatabaseData;
use App\Services\Database\DataQueries;
use App\Services\Database\DataTable;
use App\Services\Database\RowsAsked;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

const DATA_RUN = 'coresmith-sql: old';

beforeEach(fn() => Str::createRandomStringsUsing(fn(int $length): string => str_repeat('K', $length)));

afterEach(function () {
    Str::createRandomStringsNormally();
    SSHConnectionManager::createTransportUsing(null);
});

function dataDatabase(DatabaseType $type = DatabaseType::Postgresql, array $attributes = []): ManagedDatabase
{
    $server = Server::factory()->for(Team::factory())->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'ssh_user' => 'root']);

    return ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => $type, 'name' => 'shop', 'db_user' => 'shop_app', 'db_password' => 'sekret', 'port' => $type === DatabaseType::Mysql ? 3306 : 5432, 'status' => ManagedDatabase::READY, 'is_external' => false, ...$attributes]);
}

function dataMember(ManagedDatabase $database, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create();
    $database->team->members()->attach($user, ['role' => $role->value]);
    $user->forceFill(['current_team_id' => $database->team_id])->save();

    return $user->fresh();
}

/**
 * @param  list<string>  $answers
 */
function dataTransport(string ...$answers): FakeSSHTransport
{
    $transport = new FakeSSHTransport;
    $answers === [] || $transport->respondToSequence(DATA_RUN, array_map(fn(string $answer): array => [$answer], $answers));
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return $transport;
}

function dataPrinted(string $text, int $code = 0, string $said = ''): string
{
    $key = str_repeat('K', 12);

    return strtr("Timing is on.\n{$text}", ['{t}' => "t{$key}", '{r}' => "r{$key}", '{f}' => "f{$key}", '{n}' => "n{$key}"]) . "\nm{$key} {$code}\n{$said}";
}

/**
 * @param  list<list<string|null>>  $rows
 */
function dataResult(array $columns, array $rows): string
{
    return '{t}{r}' . implode('{f}', $columns) . implode('', array_map(fn(array $row): string => '{r}' . implode('{f}', array_map(fn(?string $cell): string => $cell ?? '{n}', $row)), $rows)) . '{r}(' . count($rows) . (count($rows) === 1 ? ' row' : ' rows') . ")\nTime: 1.5 ms\n";
}

function dataListing(array $columns = [['id', 'bigint', 1], ['email', 'text', null]], array $table = []): string
{
    return dataPrinted(dataResult(['json_build_object'], [[json_encode(['schema' => null, 'name' => 'people', 'view' => false, 'rows' => 120, 'bytes' => 81920, ...$table, 'columns' => $columns])]]));
}

function dataTail(FakeSSHTransport $transport, int $run = 0): string
{
    return Str::after($transport->sent()[$run][1], "\n");
}

test('the page opens for those who may see the password, and once an hour says so in the audit log', function (TeamRole $role, int $status) {
    $database = dataDatabase();
    $transport = dataTransport();
    $user = dataMember($database, $role);
    $address = route('servers.databases.data.index', [$database->server, $database]);

    $page = $this->actingAs($user)->get("{$address}?table=people&schema=billing&sort=email&dir=desc&page=3");
    $page->assertStatus($status);
    $this->get($address);

    if ($status !== 200) {
        expect(Activity::query()->where('description', 'database_data_opened')->count())->toBe(0);

        return;
    }

    $page->assertInertia(fn(AssertableInertia $page) => $page->component('databases/Data')
        ->where('view', ['tab' => 'tables', 'table' => ['schema' => 'billing', 'name' => 'people'], 'page' => 3, 'sort' => 'email', 'descending' => true, 'starter' => null])
        ->where('database.name', 'shop')
        ->where('blocked', null)
        ->where('urls.rows', route('servers.databases.data.rows', [$database->server, $database]))
        ->where('crumbs', fn($crumbs): bool => collect($crumbs)->pluck('label')->take(-2)->values()->all() === ['shop', 'Data'])
        ->etc());
    expect(Activity::query()->where('description', 'database_data_opened')->sole()->causer_id)->toBe($user->id)
        ->and($transport->commands())->toBe([]);
})->with([
    'an owner' => [TeamRole::Owner, 200],
    'an admin' => [TeamRole::Admin, 200],
    'a member' => [TeamRole::Member, 403],
    'a developer who was not given it' => [TeamRole::Developer, 404],
]);

test('the SQL tab opened on a table starts from that table, with its name quoted', function (DatabaseType $type, string $sql) {
    $database = dataDatabase($type);

    $this->actingAs(dataMember($database))->get(route('servers.databases.data.index', [$database->server, $database, 'tab' => 'sql', 'table' => 'a"b`c', 'schema' => $type === DatabaseType::Postgresql ? 'billing' : null]))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('view.tab', 'sql')->where('view.starter', $sql)->etc());
})->with([
    [DatabaseType::Postgresql, "SELECT *\nFROM \"billing\".\"a\"\"b`c\"\nLIMIT 50;"],
    [DatabaseType::Mysql, "SELECT *\nFROM `a\"b``c`\nLIMIT 50;"],
]);

test("nobody reads another team's data, Redis or Coresmith's own database here", function (Closure $database, Closure $user) {
    $database = $database();
    $transport = dataTransport();
    $this->actingAs($user($database));
    $address = fn(string $route): string => route("servers.databases.data.{$route}", [$database->server, $database]);

    $this->get($address('index'))->assertNotFound();
    $this->getJson($address('tables'))->assertNotFound();
    $this->postJson($address('rows'), ['table' => 'people'])->assertNotFound();
    $this->postJson($address('row'), ['table' => 'people', 'key' => '["1"]'])->assertNotFound();
    $this->postJson($address('sql'), ['sql' => 'SELECT 1'])->assertNotFound();
    $this->postJson($address('change'), ['table' => 'people', 'set' => '{"email":"x"}'])->assertNotFound();
    $this->postJson($address('remove'), ['table' => 'people', 'key' => '["1"]'])->assertNotFound();
    $this->postJson($address('export'), ['table' => 'people'])->assertNotFound();
    expect($transport->commands())->toBe([]);
})->with([
    "another team's" => [fn() => dataDatabase(), function (ManagedDatabase $database): User {
        $stranger = User::factory()->create();
        Team::factory()->create()->members()->attach($stranger, ['role' => TeamRole::Owner->value]);

        return $stranger;
    }],
    'Redis' => [fn() => dataDatabase(DatabaseType::Redis), dataMember(...)],
    "Coresmith's own" => [function (): ManagedDatabase {
        $database = dataDatabase();
        $database->server->forceFill(['runs_coresmith' => true])->save();
        app()->instance(CoresmithDatabase::class, new CoresmithDatabase(['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'shop', 'username' => 'coresmith']));

        return $database;
    }, dataMember(...)],
]);

test('tables are listed with their columns, kept for the next page, and read again when asked', function () {
    $database = dataDatabase();
    $transport = dataTransport(dataListing(), dataListing(table: ['name' => 'orders']));
    $this->actingAs(dataMember($database));
    $address = route('servers.databases.data.tables', [$database->server, $database]);

    $this->getJson($address)->assertOk()->assertExactJson(['tables' => [['schema' => null, 'name' => 'people', 'view' => false, 'rows' => 120, 'bytes' => 81920, 'columns' => [['id', 'bigint', 1], ['email', 'text', null]], 'size' => "80\u{00A0}KB"]], 'more' => false]);
    $this->getJson($address)->assertJsonPath('tables.0.name', 'people');
    expect($transport->sent())->toHaveCount(1);

    $this->getJson("{$address}?fresh=1")->assertJsonPath('tables.0.name', 'orders');
    expect($transport->sent())->toHaveCount(2)
        ->and(implode("\n", $transport->commands()))->not->toContain('sekret')->not->toContain(base64_encode('sekret'))->toContain('default_transaction_read_only=on')
        ->and(base64_decode(Str::before($transport->sent()[0][1], "\n")))->toBe("127.0.0.1:5432:shop:shop_app:sekret\n");
});

test("a MySQL database's tables and columns come together", function () {
    $database = dataDatabase(DatabaseType::Mysql);
    $row = fn(string $name, array $value): string => "\n  <row>\n\t<field name=\"{$name}\">" . htmlspecialchars((string) json_encode($value)) . "</field>\n  </row>\n";
    $printed = fn(string $sql, string $rows, int $count): string => "--------------\n{$sql}\n--------------\n\n<?xml version=\"1.0\"?>\n\n<resultset statement=\"x\">{$rows}</resultset>\n{$count} rows in set (0.00 sec)\n\n";
    $ok = fn(string $sql): string => "--------------\n{$sql}\n--------------\n\nQuery OK, 0 rows affected (0.00 sec)\n\n";
    $transport = dataTransport($ok('SET SESSION x') . $ok('SET SESSION y') . $printed('SELECT a', $row('t', ['name' => 'people', 'view' => 0, 'rows' => 3, 'bytes' => 16384]) . $row('t', ['name' => 'empty', 'view' => 1, 'rows' => null, 'bytes' => null]), 2) . $printed('SELECT b', $row('c', ['people', 'id', 'int', 1]) . $row('c', ['people', 'email', 'varchar(255)', null]), 2) . "Bye\n\nm" . str_repeat('K', 12) . " 0\n");

    $this->actingAs(dataMember($database))->getJson(route('servers.databases.data.tables', [$database->server, $database]))->assertOk()
        ->assertJsonPath('tables.0.columns', [['id', 'int', 1], ['email', 'varchar(255)', null]])
        ->assertJsonPath('tables.1', ['schema' => null, 'name' => 'empty', 'view' => true, 'rows' => null, 'bytes' => null, 'columns' => [], 'size' => null]);
    expect(dataTail($transport))->toStartWith('SET SESSION sql_select_limit = 10001 ')->toContain('SET SESSION TRANSACTION READ ONLY;')
        ->and($transport->commands()[0])->toContain("'--binary-mode' '--local-infile=0'")->not->toContain('sekret');
});

test('rows come a page at a time, sorted and filtered, with long values cut and the total beside them', function () {
    $database = dataDatabase();
    $transport = dataTransport(dataListing(), dataPrinted(dataResult(['id', 'email'], [['51', str_repeat('é', 1001)], ['52', null]]) . dataResult(['count'], [['1234']])));

    $this->actingAs(dataMember($database))->postJson(route('servers.databases.data.rows', [$database->server, $database]), ['table' => 'people', 'page' => 2, 'sort' => 'email', 'descending' => true, 'column' => 'email', 'test' => 'has', 'value' => "50%_o'c"])
        ->assertOk()
        ->assertExactJson(['rows' => [['51', str_repeat('é', 1000)], ['52', null]], 'cut' => [[0, 1]], 'from' => 51, 'to' => 52, 'more' => false, 'total' => ['count' => 1234, 'exact' => true], 'sql' => "SELECT *\nFROM \"people\"\nWHERE \"email\"::text ILIKE '%50|%|_o''c%' ESCAPE '|'\nORDER BY \"email\" DESC, \"id\" DESC\nLIMIT 50;"]);

    expect(dataTail($transport, 1))->toBe('SELECT left(t."id"::text, 1001) AS "id", left(t."email"::text, 1001) AS "email" FROM "public"."people" t WHERE t."email"::text ILIKE \'%50|%|_o\'\'c%\' ESCAPE \'|\' ORDER BY t."email" DESC, t."id" DESC LIMIT 51 OFFSET 50;' . "\n" . 'SELECT COUNT(*) FROM "public"."people" t WHERE t."email"::text ILIKE \'%50|%|_o\'\'c%\' ESCAPE \'|\';' . "\n");
});

test('a big table shows about how many rows it has instead of counting them', function () {
    $database = dataDatabase();
    $transport = dataTransport(dataListing(table: ['rows' => 9_000_000, 'bytes' => 900_000_000]), dataPrinted(dataResult(['id', 'email'], array_map(fn(int $n): array => [(string) $n, 'x'], range(1, 51)))));
    $this->actingAs(dataMember($database));

    $this->postJson(route('servers.databases.data.rows', [$database->server, $database]), ['table' => 'people'])
        ->assertJsonCount(50, 'rows')->assertJsonPath('more', true)->assertJsonPath('from', 1)->assertJsonPath('to', 50)->assertJsonPath('total', ['count' => 9_000_000, 'exact' => false]);
    expect(dataTail($transport, 1))->not->toContain('COUNT');
});

test('rows that were read show even when counting the table took too long', function () {
    $database = dataDatabase();
    dataTransport(dataListing(), dataPrinted(dataResult(['id', 'email'], array_map(fn(int $n): array => [(string) $n, 'x'], range(1, 51))) . "Time: 15000 ms\n", 124, "Cancel request sent\npsql:<stdin>:2: ERROR:  canceling statement due to user request\n"));

    $this->actingAs(dataMember($database))->postJson(route('servers.databases.data.rows', [$database->server, $database]), ['table' => 'people', 'column' => 'email', 'test' => 'has', 'value' => 'x'])
        ->assertJsonCount(50, 'rows')->assertJsonPath('more', true)->assertJsonPath('total', null)->assertJsonMissingPath('trouble');
});

test('a table that changed is looked up again, and one that is gone says so', function () {
    $database = dataDatabase();
    $refused = dataPrinted("Time: 0.1 ms\n", 3, "psql:<stdin>:1: ERROR:  column t.email does not exist\n");
    $transport = dataTransport(dataListing(), $refused, dataListing([['id', 'bigint', 1], ['address', 'text', null]]), dataPrinted(dataResult(['id', 'address'], [['1', 'a@b.test']])), $refused, dataListing(table: ['name' => 'orders']));
    $this->actingAs(dataMember($database));
    $address = route('servers.databases.data.rows', [$database->server, $database]);
    $this->getJson(route('servers.databases.data.tables', [$database->server, $database]))->assertOk();

    $this->postJson($address, ['table' => 'people'])->assertJsonPath('rows', [['1', 'a@b.test']]);
    expect($transport->sent())->toHaveCount(4);

    $this->postJson($address, ['table' => 'people'])->assertExactJson(['trouble' => ['kind' => 'gone', 'text' => "There's no table called people any more.", 'words' => null]]);
});

test("a filter the database can't read shows its own words, and asks again only when the table changed", function () {
    $database = dataDatabase();
    $refused = dataPrinted("Time: 0.1 ms\n", 3, "psql:<stdin>:1: ERROR:  invalid input syntax for type bigint: \"abc\"\nLINE 2: SELECT x\n               ^\n");
    $transport = dataTransport(dataListing(), $refused, $refused, dataListing());
    $this->actingAs(dataMember($database));

    foreach ([2, 4] as $runs) {
        $this->postJson(route('servers.databases.data.rows', [$database->server, $database]), ['table' => 'people', 'column' => 'id', 'test' => 'is', 'value' => 'abc'])
            ->assertJsonPath('trouble', ['kind' => 'refused', 'text' => 'PostgreSQL refused it.', 'words' => "invalid input syntax for type bigint: \"abc\"\nSELECT x\n       ^"]);
        expect($transport->sent())->toHaveCount($runs);
    }
});

test('one row is read in full by its key, spaces and all', function () {
    $database = dataDatabase();
    $transport = dataTransport(dataListing([['code', 'text', 2], ['shop', 'bigint', 1], ['notes', 'text', null]]), dataPrinted(dataResult(['code', 'shop', 'notes'], [[' a ', '7', str_repeat('x', 5000)]])));
    $this->actingAs(dataMember($database));
    $address = route('servers.databases.data.row', [$database->server, $database]);

    $this->postJson($address, ['table' => 'people', 'key' => json_encode(['7', " a '"])])->assertJsonPath('row.2', str_repeat('x', 5000));
    expect(dataTail($transport, 1))->toContain("WHERE t.\"shop\" = '7' AND t.\"code\" = ' a ''' LIMIT 1;")->toContain('left(t."notes"::text, 200001)');

    $this->postJson($address, ['table' => 'people', 'key' => '["7"]'])->assertExactJson(['row' => null]);
    expect($transport->sent())->toHaveCount(2);
});

test('SQL only reads until changes are allowed, and what changed goes to the audit log without the SQL', function () {
    $database = dataDatabase();
    $transport = dataTransport(
        dataPrinted(dataResult(['id'], [['1']]) . "Time: 0.2 ms\n", 3, "psql:<stdin>:2: ERROR:  cannot execute UPDATE in a read-only transaction\n"),
        dataPrinted("UPDATE 3\nTime: 2.4 ms\nCREATE TABLE\nTime: 1200 ms\n" . dataResult(['n'], [['1']]), 0, "psql:<stdin>:2: NOTICE:  hello\n"),
    );
    $user = dataMember($database);
    $this->actingAs($user);
    $address = route('servers.databases.data.sql', [$database->server, $database]);
    Cache::put("database:{$database->id}:tables", [['name' => 'people']], 600);

    $this->postJson($address, ['sql' => "SELECT id FROM people;\r\nUPDATE people SET name = 'hush'"])->assertOk()
        ->assertJsonPath('results', [['columns' => ['id'], 'rows' => [['1']], 'more' => false, 'done' => '1 row', 'took' => '2 ms']])
        ->assertJsonPath('trouble', ['kind' => 'changes', 'text' => 'That changes data, and this page only reads until you allow changes.', 'words' => null]);
    expect(Cache::has("database:{$database->id}:tables"))->toBeTrue()
        ->and(dataTail($transport))->toBe("SELECT id FROM people;\nUPDATE people SET name = 'hush'\n")
        ->and(Activity::query()->where('description', 'database_sql_ran')->count())->toBe(0);

    $this->postJson($address, ['sql' => "UPDATE people SET name = 'hush' WHERE id < 4", 'changes' => true])->assertOk()
        ->assertJsonPath('trouble', null)->assertJsonPath('notices', 'hello')
        ->assertJsonPath('results.0', ['columns' => null, 'rows' => [], 'more' => false, 'done' => '3 rows changed', 'took' => '2 ms'])
        ->assertJsonPath('results.1.done', 'Create table done')->assertJsonPath('results.1.took', '1.2 s');
    $logged = Activity::query()->where('description', 'database_sql_ran')->sole();
    expect($transport->commands()[1])->toContain('default_transaction_read_only=off')
        ->and($logged->causer_id)->toBe($user->id)
        ->and($logged->properties->all())->toBe(['changed' => ['3 rows changed', 'create table done']])
        ->and(Cache::has("database:{$database->id}:tables"))->toBeFalse()
        ->and(Activity::query()->get()->toJson())->not->toContain('hush');
});

test('a statement that wipes data asks first, and only when changes are allowed', function () {
    $database = dataDatabase(attributes: ['last_backup_at' => null]);
    $transport = dataTransport(dataPrinted("DELETE 9\nTime: 2.4 ms\n"));
    $this->actingAs(dataMember($database));
    $address = route('servers.databases.data.sql', [$database->server, $database]);

    $this->postJson($address, ['sql' => 'DELETE FROM people', 'changes' => true])->assertExactJson(['dangers' => ['It deletes every row in people.'], 'backup' => null, 'goes_back' => false]);
    expect($transport->commands())->toBe([]);

    $this->postJson($address, ['sql' => 'DELETE FROM people', 'changes' => true, 'sure' => true])->assertJsonPath('results.0.done', '9 rows deleted');
    $this->postJson($address, ['sql' => 'DELETE FROM people'])->assertJsonMissingPath('dangers');
});

test('a transaction left open is called out', function () {
    $database = dataDatabase();
    dataTransport(dataPrinted("BEGIN\nTime: 0.1 ms\nUPDATE 3\nTime: 0.2 ms\n"));

    $this->actingAs(dataMember($database))->postJson(route('servers.databases.data.sql', [$database->server, $database]), ['sql' => 'BEGIN; UPDATE people SET a = 1 WHERE id = 1', 'changes' => true])->assertJsonPath('open', true);
});

test('each way a query can end has words of its own', function (string $answer, string $kind, string $text, ?string $words) {
    $database = dataDatabase();
    dataTransport($answer);

    $this->actingAs(dataMember($database))->postJson(route('servers.databases.data.sql', [$database->server, $database]), ['sql' => 'SELECT 1'])->assertOk()->assertJsonPath('trouble', ['kind' => $kind, 'text' => $text, 'words' => $words]);
})->with([
    'too slow' => fn() => [dataPrinted("Time: 15000 ms\n", 124, "Cancel request sent\npsql:<stdin>:1: ERROR:  canceling statement due to user request\n"), 'late', 'It took longer than 15 seconds, so Coresmith stopped it.', null],
    'a command' => fn() => [dataPrinted('', 3, "psql:<stdin>:1: error: backslash commands are restricted; only \\unrestrict is allowed\n"), 'command', "Commands that start with a backslash don't work here, only SQL does.", null],
    'too big' => fn() => [dataPrinted("Time: 1 ms\n", 3, "psql:<stdin>:1: out of memory for query result\n"), 'too big', 'The result is too big to read here. Add a LIMIT, then run it again.', null],
    'an old psql' => fn() => ["coresmith-sql: old\n", 'too old', "PostgreSQL on forge-01 is missing a security update this page needs. Install the server's package updates, then try again.", null],
    'a refused sign-in' => fn() => [Str::after(dataPrinted('', 2, "psql: error: connection to server at \"127.0.0.1\", port 5432 failed: FATAL:  password authentication failed\n"), "Timing is on.\n"), 'sign in', "PostgreSQL on forge-01 didn't let Coresmith in as shop_app.", 'connection to server at "127.0.0.1", port 5432 failed: FATAL:  password authentication failed'],
    'its own words' => fn() => [dataPrinted("Time: 1 ms\n", 3, "psql:<stdin>:1: ERROR:  relation \"nope\" does not exist\n"), 'refused', 'PostgreSQL refused it.', 'relation "nope" does not exist'],
]);

test("a server that can't be reached says so, and the next try isn't held up by it", function () {
    $database = dataDatabase();
    $transport = dataTransport()->refuseConnections();
    $this->actingAs(dataMember($database));
    $address = route('servers.databases.data.sql', [$database->server, $database]);

    foreach ([1, 2] as $try) {
        $this->postJson($address, ['sql' => 'SELECT 1'])->assertJsonPath('trouble', ['kind' => 'unreachable', 'text' => "Coresmith couldn't reach forge-01. Check it's online, then try again.", 'words' => null]);
    }
});

test('one person runs one query at a time', function () {
    $database = dataDatabase();
    dataTransport(dataPrinted(dataResult(['n'], [['1']])));
    $user = dataMember($database);
    $address = route('servers.databases.data.sql', [$database->server, $database]);
    $lock = Cache::lock("database-sql:{$user->id}", 45);
    $lock->get();

    $this->actingAs($user)->postJson($address, ['sql' => 'SELECT 1'])->assertStatus(409)->assertJsonPath('message', 'Your last query is still running. It stops by itself after 15 seconds.');
    $lock->release();
    $this->postJson($address, ['sql' => 'SELECT 1'])->assertOk();
});

test('nothing is read while the database is being filled, is stopped or has no password here', function (Closure $set, string $text) {
    $database = dataDatabase();
    $set($database);
    $transport = dataTransport();
    $this->actingAs(dataMember($database));

    $this->get(route('servers.databases.data.index', [$database->server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('blocked.text', $text)->etc());
    $this->postJson(route('servers.databases.data.sql', [$database->server, $database]), ['sql' => 'SELECT 1'])->assertJsonPath('trouble.text', $text);
    expect($transport->commands())->toBe([]);
})->with([
    'a restore' => [fn(ManagedDatabase $database) => $database->forceFill(['restore' => ['state' => 'running', 'stamp' => '20261216100000']])->save(), "Coresmith is putting data into shop. Come back when it's done."],
    'a stopped engine' => [fn(ManagedDatabase $database) => DatabaseEngine::of($database->server, $database->type)->forceFill(['trouble' => DatabaseEngine::DOWN])->save(), "PostgreSQL on forge-01 isn't running, so there's nothing to read."],
    'no password' => [fn(ManagedDatabase $database) => $database->forceFill(['db_password' => null])->save(), "Coresmith doesn't have the password of shop. Rotate it on the database's page, then come back."],
]);

test('a request that makes no sense is turned away before any server is asked', function (string $route, array $input, string $field) {
    $database = dataDatabase();
    $transport = dataTransport();

    $this->actingAs(dataMember($database))->postJson(route("servers.databases.data.{$route}", [$database->server, $database]), $input)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect($transport->commands())->toBe([]);
})->with([
    ['rows', [], 'table'],
    ['rows', ['table' => 'people', 'page' => 0], 'page'],
    ['rows', ['table' => 'people', 'column' => 'id'], 'test'],
    ['rows', ['table' => 'people', 'column' => 'id', 'test' => 'or 1=1'], 'test'],
    ['row', ['table' => 'people', 'key' => 'nope'], 'key'],
    ['sql', ['sql' => '  '], 'sql'],
    ['sql', ['sql' => str_repeat('x', 100_001)], 'sql'],
]);

function dataCounted(int $found, ?string $did = null): string
{
    return "BEGIN\nTime: 0.1 ms\n" . dataResult(['found'], array_fill(0, $found, ['1'])) . ($did ?? "UPDATE {$found}") . "\nTime: 0.2 ms\nCOMMIT\nTime: 0.1 ms\n";
}

test('a row is changed by its key and the values it had, and comes back as it is now', function () {
    $database = dataDatabase();
    $transport = dataTransport(dataListing(), dataPrinted(dataCounted(1)), dataPrinted(dataResult(['id', 'email'], [['7', '']])), dataPrinted(dataCounted(0)));
    $this->actingAs(dataMember($database));
    $change = fn(array $set, array $before): TestResponse => $this->postJson(route('servers.databases.data.change', [$database->server, $database]), ['schema' => null, 'table' => 'people', 'key' => '["7"]', 'before' => json_encode($before), 'set' => json_encode($set)]);

    $change(['email' => ''], ['email' => "o'ne"])->assertOk()->assertExactJson(['row' => ['7', '']]);
    expect(dataTail($transport, 1))->toBe("BEGIN;\nSELECT 1 AS found FROM \"public\".\"people\" t WHERE t.\"id\" = '7' AND t.\"email\"::text IS NOT DISTINCT FROM 'o''ne' FOR UPDATE;\nUPDATE \"public\".\"people\" t SET \"email\" = '' WHERE t.\"id\" = '7' AND t.\"email\"::text IS NOT DISTINCT FROM 'o''ne';\nCOMMIT;\n")
        ->and($transport->commands()[1])->toContain('default_transaction_read_only=off');

    $change(['email' => null], ['email' => 'old'])->assertOk()->assertJsonPath('trouble.kind', 'moved')->assertJsonPath('trouble.text', "This row isn't as it was when you opened it, so nothing changed.");
    expect(dataTail($transport, 3))->toContain('SET "email" = NULL');

    $logged = Activity::query()->where('description', 'database_row_changed')->sole();
    expect($logged->properties->all())->toBe(['table' => 'people', 'columns' => ['email']])->and($logged->toJson())->not->toContain("o'ne");
});

test('a changed key is read back by its new value, and MySQL compares as it was written', function () {
    $database = dataDatabase(DatabaseType::Mysql);
    $row = fn(string $name, array $value): string => "\n  <row>\n\t<field name=\"{$name}\">" . htmlspecialchars((string) json_encode($value)) . "</field>\n  </row>\n";
    $printed = fn(string $sql, string $rows, int $count): string => "--------------\n{$sql}\n--------------\n\n<?xml version=\"1.0\"?>\n\n<resultset statement=\"x\">{$rows}</resultset>\n{$count} rows in set (0.00 sec)\n\n";
    $ok = fn(string $sql, int $rows = 0): string => "--------------\n{$sql}\n--------------\n\nQuery OK, {$rows} rows affected (0.00 sec)\n\n";
    $end = "Bye\n\nm" . str_repeat('K', 12) . " 0\n";
    $transport = dataTransport(
        $ok('SET SESSION x') . $ok('SET SESSION y') . $printed('SELECT a', $row('t', ['name' => 'people', 'view' => 0, 'rows' => 3, 'bytes' => 16384]), 1) . $printed('SELECT b', $row('c', ['people', 'id', 'int', 1]) . $row('c', ['people', 'email', 'varchar(255)', null]) . $row('c', ['people', 'photo', 'blob', null]), 3) . $end,
        $ok('SET SESSION x') . $ok('START TRANSACTION') . $printed('SELECT 1', "\n  <row>\n\t<field name=\"found\">1</field>\n  </row>\n", 1) . $ok('UPDATE people', 1) . $ok('COMMIT') . $end,
        $ok('SET SESSION x') . $ok('SET SESSION y') . $printed('SELECT c', "\n  <row>\n\t<field name=\"id\">8</field>\n\t<field name=\"email\">a\\b</field>\n\t<field name=\"photo\" xsi:nil=\"true\" />\n  </row>\n", 1) . $end,
    );
    $this->actingAs(dataMember($database));
    $change = fn(array $set, array $before): TestResponse => $this->postJson(route('servers.databases.data.change', [$database->server, $database]), ['table' => 'people', 'key' => '["7"]', 'before' => json_encode($before), 'set' => json_encode($set)]);

    $change(['id' => '8', 'email' => 'a\b'], ['id' => '7', 'email' => null])->assertOk()->assertExactJson(['row' => ['8', 'a\b', null]]);
    expect(dataTail($transport, 1))->toContain("START TRANSACTION;\nSELECT 1 AS found FROM `people` WHERE `people`.`id` = '7' AND CAST(`people`.`id` AS CHAR) COLLATE utf8mb4_bin <=> '7' AND CAST(`people`.`email` AS CHAR) COLLATE utf8mb4_bin <=> NULL FOR UPDATE;\nUPDATE `people` SET `id` = '8', `email` = _utf8mb4 x'615c62' WHERE `people`.`id` = '7' AND CAST(`people`.`id` AS CHAR) COLLATE utf8mb4_bin <=> '7' AND CAST(`people`.`email` AS CHAR) COLLATE utf8mb4_bin <=> NULL LIMIT 1;\nCOMMIT;")
        ->and(dataTail($transport, 2))->toContain("WHERE t.`id` = '8' LIMIT 1;");

    $change(['photo' => '0x00'], ['photo' => null])->assertStatus(422)->assertJsonPath('message', "photo can't be changed here. Use the SQL tab instead.");
    $change(['nope' => '1'], ['nope' => null])->assertStatus(422);
});

test('a row is added with only what was filled in, and one is deleted by its key', function () {
    $database = dataDatabase();
    $transport = dataTransport(dataListing(), dataPrinted("INSERT 0 1\nTime: 0.1 ms\n"), dataPrinted("INSERT 0 1\nTime: 0.1 ms\n"), dataPrinted(dataCounted(1)), dataPrinted(dataCounted(0)), dataPrinted('', 3, "ERROR:  duplicate key value violates unique constraint \"people_pkey\"\n"), dataListing());
    $this->actingAs(dataMember($database));
    $add = fn(string $set): TestResponse => $this->postJson(route('servers.databases.data.change', [$database->server, $database]), ['table' => 'people', 'set' => $set]);
    $remove = fn(): TestResponse => $this->postJson(route('servers.databases.data.remove', [$database->server, $database]), ['table' => 'people', 'key' => '["7"]']);

    $add('{"email":"a@b.c"}')->assertExactJson(['added' => true]);
    $add('{}')->assertExactJson(['added' => true]);
    $remove()->assertExactJson(['removed' => true]);
    $remove()->assertJsonPath('trouble.kind', 'moved');
    $add('{"id":"1"}')->assertJsonPath('trouble.kind', 'refused')->assertJsonPath('trouble.words', 'duplicate key value violates unique constraint "people_pkey"');

    expect(dataTail($transport, 1))->toBe("INSERT INTO \"public\".\"people\" (\"email\") VALUES ('a@b.c');\n")
        ->and(dataTail($transport, 2))->toBe("INSERT INTO \"public\".\"people\" DEFAULT VALUES;\n")
        ->and(dataTail($transport, 3))->toContain("DELETE FROM \"public\".\"people\" t WHERE t.\"id\" = '7';\nCOMMIT;")
        ->and(Activity::query()->whereIn('description', ['database_row_added', 'database_row_deleted'])->orderBy('description')->pluck('description')->countBy()->all())->toBe(['database_row_added' => 2, 'database_row_deleted' => 1]);
});

test('a backslash means the same whatever the database is set to', function () {
    $table = DataTable::from(['schema' => null, 'name' => 'people', 'view' => false, 'rows' => 1, 'bytes' => 1, 'columns' => [['id', 'bigint', 1], ['email', 'text', null]]]);
    $queries = app(DataQueries::class);
    $asked = new RowsAsked(column: 'email', test: RowTest::Starts, value: "C:\\it's|50%");

    expect($queries->add(DatabaseType::Postgresql, $table, ['email' => "C:\\it's"]))->toBe("INSERT INTO \"public\".\"people\" (\"email\") VALUES (E'C:\\\\it''s');")
        ->and($queries->add(DatabaseType::Mysql, $table, ['email' => "C:\\it's"]))->toBe("INSERT INTO `people` (`email`) VALUES (_utf8mb4 x'" . bin2hex("C:\\it's") . "');")
        ->and($queries->rows(DatabaseType::Postgresql, $table, $asked, 10, 50))->toContain("ILIKE E'C:|\\\\it''s||50|%%' ESCAPE '|' ORDER BY")
        ->and($queries->rows(DatabaseType::Mysql, $table, $asked, 10, 50))->toContain("LIKE _utf8mb4 x'" . bin2hex("C:|\\it's||50|%%") . "' ESCAPE '|' ORDER BY");
});

test('a row that a trigger kept as it was says so', function () {
    $database = dataDatabase();
    dataTransport(dataListing(), dataPrinted(dataCounted(1, 'UPDATE 0')), dataPrinted(dataCounted(1, 'DELETE 0')));
    $this->actingAs(dataMember($database));
    $said = ['kind' => 'stopped', 'text' => 'The database kept the row as it was. A trigger on the table may have stopped the change.', 'words' => null];

    $this->postJson(route('servers.databases.data.change', [$database->server, $database]), ['table' => 'people', 'key' => '["7"]', 'before' => '{"email":"a"}', 'set' => '{"email":"b"}'])->assertOk()->assertExactJson(['trouble' => $said]);
    $this->postJson(route('servers.databases.data.remove', [$database->server, $database]), ['table' => 'people', 'key' => '["7"]'])->assertOk()->assertExactJson(['trouble' => $said]);

    expect(Activity::query()->whereIn('description', ['database_row_changed', 'database_row_deleted'])->exists())->toBeFalse();
});

test('a row sent twice by the same form is added once, and another one is added too', function () {
    $database = dataDatabase();
    $transport = dataTransport(dataListing(), dataPrinted("INSERT 0 1\nTime: 0.1 ms\n"));
    $this->actingAs(dataMember($database));
    $add = fn(string $set, ?string $once): TestResponse => $this->postJson(route('servers.databases.data.change', [$database->server, $database]), ['table' => 'people', 'set' => $set, 'once' => $once])->assertOk()->assertExactJson(['added' => true]);

    $add('{"email":"a@b.c"}', 'form-0001');
    $add('{"email":"a@b.c"}', 'form-0001');
    expect($transport->sent())->toHaveCount(2);

    $add('{"email":"d@b.c"}', 'form-0001');
    $add('{"email":"a@b.c"}', 'form-0002');
    $add('{"email":"a@b.c"}', null);
    expect($transport->sent())->toHaveCount(5)->and(Activity::query()->where('description', 'database_row_added')->count())->toBe(4);
});

test("a change that lost contact midway says it may have been saved, and one that never started doesn't", function () {
    $database = dataDatabase();
    $transport = dataTransport(dataListing())->dropConnectionOn('default_transaction_read_only=off');
    $this->actingAs(dataMember($database));
    $add = fn(): TestResponse => $this->postJson(route('servers.databases.data.change', [$database->server, $database]), ['table' => 'people', 'set' => '{"email":"a@b.c"}', 'once' => 'form-0001']);

    $add()->assertJsonPath('trouble', ['kind' => 'unreachable', 'text' => "Coresmith lost touch with forge-01, so it doesn't know whether that was saved. Read the rows again before you try once more.", 'words' => null]);

    $transport->refuseConnections();
    $add()->assertJsonPath('trouble.text', "Coresmith couldn't reach forge-01. Check it's online, then try again.");
});

test('a table whose columns were cut off at the end of a long list counts as one without a key', function () {
    $database = dataDatabase(DatabaseType::Mysql);
    $listed = fn(string $statement, array $values): string => "--------------\n{$statement}\n--------------\n\n<?xml version=\"1.0\"?>\n\n<resultset statement=\"x\">" . implode('', array_map(fn(array $value): string => "\n  <row>\n\t<field name=\"t\">" . htmlspecialchars((string) json_encode($value)) . "</field>\n  </row>\n", $values)) . "</resultset>\n" . count($values) . " rows in set (0.00 sec)\n\n";
    $table = fn(string $name): array => ['name' => $name, 'view' => 0, 'rows' => 3, 'bytes' => 16384];
    $columns = [['people', 'id', 'int', 1], ...array_map(fn(int $n): array => ['wide', "c{$n}", 'int', $n === 1 ? 1 : null], range(1, 9_999))];
    dataTransport("--------------\nSET SESSION x\n--------------\n\nQuery OK, 0 rows affected (0.00 sec)\n\n--------------\nSET SESSION y\n--------------\n\nQuery OK, 0 rows affected (0.00 sec)\n\n" . $listed('SELECT a', [$table('people'), $table('wide')]) . $listed('SELECT b', $columns) . "Bye\n\nm" . str_repeat('K', 12) . " 0\n");

    $tables = app(DatabaseData::class)->tables(app(SSHConnectionManager::class)->brief($database->server, 5), $database);

    expect(array_map(fn(DataTable $table): int => count($table->key()), $tables))->toBe([1, 0])->and($tables[1]->columns)->toHaveCount(9_999);
});

test('a table is downloaded as CSV with its filter and order, and nothing stays on the server', function () {
    $database = dataDatabase();
    $transport = dataTransport(dataListing());
    $csv = "id,email\n1,\"o'ne\"\n";
    $transport->respondTo('coresmith-export.*', 'export 0 ' . strlen($csv) . " /tmp/coresmith-export.abcDEF0123\n")->respondTo('dd if=', $csv);
    $this->actingAs(dataMember($database));

    $answer = $this->postJson(route('servers.databases.data.export', [$database->server, $database]), ['table' => 'people', 'sort' => 'email', 'column' => 'email', 'test' => 'has', 'value' => 'hush@']);
    $answer->assertOk()->assertHeader('Content-Type', 'text/csv; charset=utf-8')->assertDownload('people.csv');
    expect($answer->streamedContent())->toBe($csv)
        ->and(dataTail($transport, 1))->toBe("COPY (SELECT t.\"id\", t.\"email\" FROM \"public\".\"people\" t WHERE t.\"email\"::text ILIKE '%hush@%' ORDER BY t.\"email\" ASC, t.\"id\" ASC LIMIT 100000) TO STDOUT WITH (FORMAT csv, HEADER true);\n")
        ->and(implode("\n", $transport->commands()))->not->toContain('hush@')->not->toContain('sekret')
        ->and($transport->commands())->toContain("rm -rf '/tmp/coresmith-export.abcDEF0123'")
        ->and(Activity::query()->where('description', 'database_rows_downloaded')->sole()->properties['table'])->toBe('people');
});

test('one person downloads one table at a time', function () {
    $database = dataDatabase();
    $transport = dataTransport(dataListing());
    $transport->respondTo('coresmith-export.*', "export 0 3 /tmp/coresmith-export.abcDEF0123\n")->respondTo('dd if=', 'id,');
    $this->actingAs(dataMember($database));
    $ask = fn(): TestResponse => $this->postJson(route('servers.databases.data.export', [$database->server, $database]), ['table' => 'people']);

    $first = $ask()->assertOk()->assertDownload('people.csv');
    $ask()->assertStatus(409)->assertJsonPath('message', 'Your last download is still on its way. Try again when it has arrived.');
    expect($first->streamedContent())->toBe('id,');

    $transport->respondTo('coresmith-export.*', "export 3 0 /tmp/coresmith-export.abcDEF0123\nERROR:  permission denied for table people\n");
    $ask()->assertJsonPath('trouble.kind', 'refused');
    $ask()->assertJsonPath('trouble.kind', 'refused');
});

test('a download from a PostgreSQL without its security update asks for it', function () {
    $database = dataDatabase();
    dataTransport(dataListing())->respondTo('coresmith-export.*', "export old\n");

    $this->actingAs(dataMember($database))->postJson(route('servers.databases.data.export', [$database->server, $database]), ['table' => 'people'])->assertOk()->assertJsonPath('trouble.kind', 'too old');
});

test('a download that is too much or goes wrong says so, and clears up', function (string $said, string $kind, int $cleared) {
    $database = dataDatabase();
    $transport = dataTransport(dataListing(), dataListing());
    $transport->respondTo('coresmith-export.*', $said);

    $this->actingAs(dataMember($database))->postJson(route('servers.databases.data.export', [$database->server, $database]), ['table' => 'people'])->assertOk()->assertJsonPath('trouble.kind', $kind);

    expect(collect($transport->commands())->filter(fn(string $command): bool => str_starts_with($command, 'rm -rf'))->count())->toBe($cleared)->and(Activity::query()->where('description', 'database_rows_downloaded')->exists())->toBeFalse();
})->with([
    'too big' => ["export 141 52428800 /tmp/coresmith-export.abcDEF0123\n", 'too much', 1],
    'too slow' => ["export 124 10 /tmp/coresmith-export.abcDEF0123\n", 'too much', 1],
    'refused' => ["export 3 0 /tmp/coresmith-export.abcDEF0123\nERROR:  permission denied for table people\n", 'refused', 1],
    'an odd answer' => ["export 0 5 /etc\n", 'unreachable', 0],
]);
