<?php

declare(strict_types=1);

use App\Enums\AiTask;
use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Exceptions\AiBriefMissing;
use App\Models\AiRequest;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Ai\Brief;
use App\Services\Ai\Tasks\ExplainQueryTask;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Cache;
use Tests\Support\FakeSSHTransport;

const EXPLAIN_QUERY_TABLES = <<<'JSON'
    { "orders" : {"rows" : 2400000, "columns" : ["id bigint", "customer_id bigint", "total numeric(10,2)"], "indexes" : ["CREATE UNIQUE INDEX orders_pkey ON public.orders USING btree (id)"]}, 
     "order_items" : {"rows" : 9000000, "columns" : ["id bigint"], "indexes" : []} }
    JSON;

function explainQueryDatabase(DatabaseType $type = DatabaseType::Postgresql, string $sql = 'SELECT * FROM "orders" WHERE customer_id = $1'): ManagedDatabase
{
    $server = Server::factory()->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null, 'os_name' => 'ubuntu']);
    $database = ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => $type, 'name' => 'shop', 'db_user' => 'shop_app', 'db_password' => 'S3cr:t', 'port' => $type === DatabaseType::Mysql ? 3306 : 5432, 'status' => ManagedDatabase::READY, 'is_external' => false]);
    $mysql = $type === DatabaseType::Mysql;

    Cache::put('database-queries:' . $database->getKey(), ['state' => 'read', 'since' => null, 'total' => 4000.0, 'queries' => [['id' => '77', 'sql' => $sql, 'calls' => 1000, 'total' => 4000.0, 'rows' => 12000, 'examined' => $mysql ? 5000000 : null, 'scans' => $mysql ? 1000 : null]]], 120);

    return $database;
}

function explainQueryBrief(ManagedDatabase $database, FakeSSHTransport $transport, string $query = '77'): Brief
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return app(ExplainQueryTask::class)->brief((new AiRequest)->forceFill(['input' => ['query' => $query], 'task' => AiTask::ExplainQuery])->setRelation('subject', $database));
}

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

test('the brief has the query, how long it takes, the tables it uses and its plan, and nothing from the rows', function () {
    $transport = (new FakeSSHTransport)->respondTo('json_object_agg', "could not change directory to \"/root\": Permission denied\n" . EXPLAIN_QUERY_TABLES)->respondTo('mktemp', "/tmp/tmp.ExPlAiN123\n")->respondTo('GENERIC_PLAN', "Seq Scan on orders  (cost=0.00..52000.00 rows=12 width=24)\n  Filter: (customer_id = \$1)\n");
    $brief = explainQueryBrief(explainQueryDatabase(), $transport);

    expect($brief->text)->toContain('Engine: PostgreSQL')
        ->toContain("It ran 1000 times, 4.0\u{00A0}ms on average, and returns or changes 12 rows each time.")
        ->toContain('SELECT * FROM "orders" WHERE customer_id = $1')
        ->toContain("orders, about 2400000 rows\n  columns: id bigint, customer_id bigint, total numeric(10,2)\n  indexes: CREATE UNIQUE INDEX orders_pkey ON public.orders USING btree (id)")
        ->toContain('Seq Scan on orders')
        ->not->toContain('order_items')->not->toContain('Permission denied')->not->toContain('S3cr')
        ->and($brief->context)->toBe(['tables' => ['orders'], 'postgres' => true]);
});

test("the plan is made as the database's own user, who can change nothing, and its password stays off the command line", function () {
    $transport = (new FakeSSHTransport)->respondTo('json_object_agg', EXPLAIN_QUERY_TABLES)->respondTo('mktemp', "/tmp/tmp.ExPlAiN123\n");
    explainQueryBrief(explainQueryDatabase(), $transport);

    $commands = $transport->commands();
    $plan = collect($commands)->first(fn(string $command): bool => str_contains($command, 'GENERIC_PLAN'));

    expect($plan)->toContain("'runuser' '-u' 'nobody'")->toContain('default_transaction_read_only=on')->toContain("'-U' 'shop_app'")->not->toContain('postgres psql')
        ->and(implode("\n", $commands))->not->toContain('S3cr')
        ->and($transport->uploads()['/tmp/tmp.ExPlAiN123'])->toBe("127.0.0.1:5432:shop:shop_app:S3cr\\:t\n")
        ->and($commands)->toContain("rm -f '/tmp/tmp.ExPlAiN123'");
});

test('MySQL gives what it read and its indexes, and no plan', function () {
    $transport = (new FakeSSHTransport)->respondTo('information_schema', "table\torders\t2400000\ntable\tcustomers\t900\ncolumn\torders\tid bigint unsigned\ncolumn\torders\tcustomer_id bigint\nindex\torders\tUNIQUE INDEX PRIMARY (id)\n");
    $brief = explainQueryBrief(explainQueryDatabase(DatabaseType::Mysql, 'SELECT * FROM `orders` WHERE `customer_id` = ?'), $transport);

    expect($brief->text)->toContain('Engine: MySQL')->toContain('It reads 5000 rows each time, and no index was used.')->toContain("columns: id bigint unsigned, customer_id bigint\n  indexes: UNIQUE INDEX PRIMARY (id)")->not->toContain('customers,')->not->toContain('plan for it')
        ->and(implode("\n", $transport->commands()))->not->toContain('GENERIC_PLAN');
});

test('a server out of reach still gets an answer from the query alone, and a query that has gone does not', function () {
    expect(explainQueryBrief(explainQueryDatabase(), (new FakeSSHTransport)->refuseConnections())->text)->toContain('Coresmith could not read the tables it uses.');
    expect(fn() => explainQueryBrief(explainQueryDatabase(), new FakeSSHTransport, '99'))->toThrow(AiBriefMissing::class);
});

test('an index is only shown when it is one statement on a table the query uses', function (string $index, ?string $shown) {
    $brief = new Brief('x', context: ['tables' => ['orders'], 'postgres' => true]);
    $answer = app(ExplainQueryTask::class)->check(['cause' => 'It reads every order.', 'steps' => ['Add an index.'], 'index' => $index], $brief);

    expect($answer)->toBe(['cause' => 'It reads every order.', 'steps' => ['Add an index.'], 'index' => $shown]);
})->with([
    'plain' => ['CREATE INDEX CONCURRENTLY orders_customer ON orders (customer_id)', 'CREATE INDEX CONCURRENTLY orders_customer ON orders (customer_id);'],
    'with a method, a schema and a condition' => ['CREATE INDEX orders_open ON public."orders" USING btree (customer_id) WHERE paid_at IS NULL;', 'CREATE INDEX orders_open ON public."orders" USING btree (customer_id) WHERE paid_at IS NULL;'],
    'none' => ['', null],
    'another table' => ['CREATE INDEX x ON users (email)', null],
    'two statements' => ['CREATE INDEX x ON orders (id); DROP TABLE orders;', null],
    'something else' => ['DROP INDEX orders_pkey', null],
]);

test('an answer without a reason or a step is not used', function (array $answer) {
    expect(app(ExplainQueryTask::class)->check($answer, new Brief('x', context: ['tables' => []])))->toBeNull();
})->with([[['cause' => '', 'steps' => ['Add an index.'], 'index' => '']], [['cause' => 'Slow.', 'steps' => [], 'index' => '']], [['index' => 'x']]]);

test('only a query in the list can be asked about, by someone who sees the database', function () {
    $database = explainQueryDatabase();
    $owner = User::factory()->create();
    $database->team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $owner->forceFill(['current_team_id' => $database->team_id])->save();
    $url = route('servers.databases.queries.ai.store', [$database->server, $database]);

    $this->actingAs($owner->fresh())->postJson($url, ['query' => '99'])->assertStatus(422)->assertJson(['error' => "That query isn't in the list any more. Reload the page."]);
    $this->actingAs($owner->fresh())->postJson($url, [])->assertStatus(422);
    $this->actingAs($owner->fresh())->postJson($url, ['query' => '77'])->assertOk();
    $this->actingAs(User::factory()->create())->postJson($url, ['query' => '77'])->assertNotFound();
});
