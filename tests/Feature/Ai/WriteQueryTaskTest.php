<?php

declare(strict_types=1);

use App\Enums\AiOffReason;
use App\Enums\AiRequestStatus;
use App\Enums\AiTask;
use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Exceptions\AiBriefMissing;
use App\Jobs\RunAiTask;
use App\Models\AiRequest;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Ai\AiStatus;
use App\Services\Ai\Brief;
use App\Services\Ai\ModelSource;
use App\Services\Ai\Tasks\WriteQueryTask;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Support\AiFixtures;
use Tests\Support\FakeModelSource;
use Tests\Support\FakeSSHTransport;

const WRITE_QUERY_TABLES = [
    ['schema' => null, 'name' => 'audits', 'view' => false, 'rows' => 9, 'bytes' => 1, 'columns' => [['id', 'bigint', 1]]],
    ['schema' => null, 'name' => 'customers', 'view' => false, 'rows' => 1284, 'bytes' => 1, 'columns' => [['id', 'bigint', 1], ['email', 'text', null]]],
    ['schema' => 'billing', 'name' => 'Orders', 'view' => false, 'rows' => null, 'bytes' => 1, 'columns' => [['id', 'bigint', 1], ['customer_id', 'bigint', null], ['total', 'numeric(10,2)', null]]],
    ['schema' => null, 'name' => 'recent', 'view' => true, 'rows' => null, 'bytes' => null, 'columns' => [['id', 'bigint', null]]],
];

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

function writeQueryDatabase(?array $tables = WRITE_QUERY_TABLES, array $attributes = []): ManagedDatabase
{
    $team = AiFixtures::team();
    $server = Server::factory()->for($team)->active()->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu']);
    $database = ManagedDatabase::factory()->for($server)->for($team)->create(['type' => DatabaseType::Postgresql, 'name' => 'shop', 'db_user' => 'shop', 'db_password' => 'S3cr:t', 'port' => 5432, 'status' => ManagedDatabase::READY, 'is_external' => false, ...$attributes]);
    $tables === null || Cache::put("database:{$database->id}:tables", $tables, 600);

    return $database;
}

function writeQueryBrief(ManagedDatabase $database, array $input): Brief
{
    return app(WriteQueryTask::class)->brief((new AiRequest)->forceFill(['input' => $input, 'task' => AiTask::WriteQuery])->setRelation('subject', $database));
}

function writeQueryCheck(string $sql, string $says = 'Counts them.'): ?array
{
    return app(WriteQueryTask::class)->check(['sql' => $sql, 'says' => $says], new Brief('x', context: ['tables' => ['audits', 'customers', 'orders', 'recent']]));
}

test('the brief has the words, the SQL they have and the tables, with the ones they mean first', function () {
    $brief = writeQueryBrief(writeQueryDatabase(), ['words' => 'orders of customers, newest first', 'sql' => 'SELECT 1']);

    expect($brief->text)->toContain('Engine: PostgreSQL')->toContain('What they want: orders of customers, newest first')->toContain("to change if they ask for that:\nSELECT 1")
        ->toContain('customers, about 1284 rows: id bigint key, email text')->toContain('billing.Orders: id bigint key, customer_id bigint, total numeric(10,2)')->toContain('recent (a view): id bigint')
        ->and(strpos($brief->text, 'billing.Orders:'))->toBeLessThan(strpos($brief->text, 'audits, about'))
        ->and($brief->context['tables'])->toBe(['audits', 'customers', 'orders', 'recent']);
});

test('a database with a great many tables sends the likely ones whole and the rest by name', function () {
    $many = array_map(fn(int $n): array => ['schema' => null, 'name' => "table_{$n}", 'view' => false, 'rows' => 1, 'bytes' => 1, 'columns' => array_map(fn(int $c): array => ["column_number_{$c}", 'character varying(255)', null], range(1, 30))], range(1, 80));
    $brief = writeQueryBrief(writeQueryDatabase([...$many, WRITE_QUERY_TABLES[1]]), ['words' => 'how many customers are there']);

    expect(strlen($brief->text))->toBeLessThan(30_000)->and(strpos($brief->text, 'customers, about 1284 rows'))->toBeLessThan(400)->and($brief->text)->toContain('Other tables, without their columns: table_');
});

test('with nothing cached the tables are read, and none at all is said as it is', function () {
    $transport = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    expect(fn() => writeQueryBrief(writeQueryDatabase(null), ['words' => 'anything']))->toThrow(fn(AiBriefMissing $missing) => expect($missing->reason)->toBe('tables_unread'))
        ->and($transport->commands())->not->toBe([])
        ->and(fn() => writeQueryBrief(writeQueryDatabase([]), ['words' => 'anything']))->toThrow(fn(AiBriefMissing $missing) => expect($missing->reason)->toBe('no_tables'));
});

test('one enormous table leaves room for the others', function () {
    $wide = ['schema' => null, 'name' => 'customers_wide', 'view' => false, 'rows' => 1, 'bytes' => 1, 'columns' => array_map(fn(int $n): array => ["customer_field_{$n}", 'character varying(255)', null], range(1, 900))];
    $text = writeQueryBrief(writeQueryDatabase([$wide, ...WRITE_QUERY_TABLES]), ['words' => 'customer fields'])->text;

    expect($text)->toMatch('/customer_field_1 character varying\(255\), .* and \d+ more columns/')->toContain('customers, about 1284 rows: id bigint key, email text')->and(strlen($text))->toBeLessThan(10_000);
});

test('values the app keeps secret stay out of the brief, and ordinary SQL goes as it was written', function () {
    $database = writeQueryDatabase();
    $application = Application::factory()->for($database->server)->for($database->team)->create(['env_variables' => "MAIL_PASSWORD=null\nSTRIPE_SECRET=whatever-it-is-99"]);
    $database->forceFill(['application_id' => $application->id])->save();
    $sql = "UPDATE customers SET remember_token = NULL, updated_at = now() WHERE email IS null AND key = 'whatever-it-is-99'";

    expect(writeQueryBrief($database->fresh(), ['words' => 'set null where email is null', 'sql' => $sql])->text)->not->toContain('whatever-it-is-99')
        ->toContain("What they want: set null where email is null\n")
        ->toContain("UPDATE customers SET remember_token = NULL, updated_at = now() WHERE email IS null AND key = 'hidden-value'\n");
});

test('an answer is kept when it is one statement on tables that exist', function (string $sql, bool $changes) {
    expect(writeQueryCheck($sql))->toBe(['sql' => rtrim($sql, "; \n") . ';', 'says' => 'Counts them.', 'changes' => $changes]);
})->with([
    'a count' => ["SELECT COUNT(*)\nFROM customers;", false],
    'a join with quotes and a schema' => ['SELECT o.total FROM billing."Orders" o JOIN "customers" c ON c.id = o.customer_id', false],
    'a subquery and a CTE' => ["WITH big AS (\n  SELECT id FROM customers\n), small (a) AS (SELECT 1)\nSELECT * FROM big JOIN small ON true WHERE id IN (SELECT customer_id FROM orders)", false],
    'from inside functions' => ["SELECT EXTRACT(year FROM o.made), TRIM(BOTH ' ' FROM c.email) FROM orders o, LATERAL (SELECT 1) x JOIN customers c ON c.id IS DISTINCT FROM o.customer_id", false],
    'a set-returning function' => ['SELECT day FROM generate_series(1, 7) AS day', false],
    'the catalogue' => ['SELECT relname FROM pg_class UNION SELECT table_name FROM information_schema.tables', false],
    'a semicolon in a value' => ["SELECT * FROM customers WHERE email = 'a;b' -- from nowhere", false],
    'an update' => ['UPDATE customers SET email = lower(email) WHERE id = 5', true],
    'an upsert' => ["INSERT INTO customers (id, email) VALUES (1, 'x') ON CONFLICT (id) DO UPDATE SET email = 'x'", true],
    'a change behind a CTE' => ['WITH old AS (SELECT id FROM customers) DELETE FROM audits WHERE id IN (SELECT id FROM old)', true],
    'a new table' => ['CREATE TABLE notes (id bigint PRIMARY KEY)', true],
    'a lock' => ['SELECT id FROM customers WHERE id = 1 FOR UPDATE SKIP LOCKED', false],
]);

test('an answer that makes tables up, does several things or is not SQL is not kept', function (string $sql) {
    expect(writeQueryCheck($sql))->toBeNull();
})->with([
    'a made-up table' => ['SELECT * FROM users'],
    'a made-up table beside a real one' => ['SELECT * FROM customers JOIN invoices ON true'],
    'two statements' => ['SELECT 1 FROM customers; DELETE FROM customers'],
    'a command of the client' => ['\\! rm -rf /'],
    'a command for the server' => ["COPY customers TO PROGRAM 'cat'"],
    'prose' => ['You could select everything from customers.'],
    'a very long one' => ['SELECT ' . str_repeat('1, ', 3000) . '1 FROM customers'],
]);

test('fences go, a missing answer says what is missing, and silence is no answer', function () {
    expect(writeQueryCheck("```sql\nSELECT id\nFROM customers\n```"))->toMatchArray(['sql' => "SELECT id\nFROM customers;"])
        ->and(writeQueryCheck('', 'There is no table about refunds.'))->toBe(['sql' => null, 'says' => 'There is no table about refunds.', 'changes' => false])
        ->and(writeQueryCheck('SELECT 1', ''))->toBeNull()
        ->and(writeQueryCheck('', app(WriteQueryTask::class)->instructions()))->toBeNull();
});

test('the SQL tab offers it where AI is on, and gives the reason where it is blocked', function () {
    $database = writeQueryDatabase();
    $page = fn(array $ai): TestResponse => $this->actingAs($database->team->owner)->get(route('servers.databases.data.index', [$database->server, $database, 'tab' => 'sql']))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('ai', $ai)->where('limits.words', WriteQueryTask::MOST_WORDS)->where('limits.written', WriteQueryTask::MOST_SQL)->etc());

    $page(['href' => route('servers.databases.data.ai', [$database->server, $database]), 'off' => null, 'upgrade' => null]);

    app()->instance(ModelSource::class, new FakeModelSource([], AiStatus::off(AiOffReason::Paused)));
    $page(['href' => null, 'off' => 'AI help is paused for this team. Contact support to turn it back on.', 'upgrade' => null]);

    app()->instance(ModelSource::class, new FakeModelSource([], AiStatus::off(AiOffReason::NotSetUp)));
    $page(['href' => null, 'off' => null, 'upgrade' => null]);
});

test('only people who may see the password can ask, and what they asked is what is sent', function () {
    Queue::fake();
    $database = writeQueryDatabase();
    $member = fn(TeamRole $role): User => tap(User::factory()->create(['current_team_id' => $database->team_id]), fn(User $user) => $database->team->members()->attach($user, ['role' => $role->value, 'sees_everything' => true]))->fresh();
    $address = route('servers.databases.data.ai', [$database->server, $database]);

    $this->actingAs($member(TeamRole::Member))->postJson($address, ['words' => 'every customer'])->assertForbidden();
    $this->actingAs($member(TeamRole::Admin));
    $this->postJson($address, ['words' => 'hi'])->assertStatus(422)->assertJsonPath('message', 'Say what you want in a sentence, up to 500 characters.');
    $this->postJson($address, ['words' => 'every customer', 'sql' => ''])->assertOk()->assertJsonPath('status', 'pending');

    $asked = AiRequest::query()->sole();
    expect($asked->task)->toBe(AiTask::WriteQuery)->and(Arr::except($asked->input, 'tables'))->toBe(['words' => 'every customer']);
    Queue::assertPushed(RunAiTask::class, 1);

    $asked->forceFill(['status' => AiRequestStatus::Done, 'answer' => ['sql' => null, 'says' => 'No such table.', 'changes' => false]])->save();
    $this->postJson($address, ['words' => 'every customer'])->assertJsonPath('id', $asked->id);
    $this->postJson($address, ['words' => 'every customer', 'again' => true])->assertJsonPath('status', 'pending');
    Cache::put("database:{$database->id}:tables", [...WRITE_QUERY_TABLES, ['schema' => null, 'name' => 'invoices', 'view' => false, 'rows' => 1, 'bytes' => 1, 'columns' => [['id', 'bigint', 1]]]], 600);
    $this->postJson($address, ['words' => 'every customer'])->assertJsonPath('status', 'pending');
    expect(AiRequest::query()->count())->toBe(3);

    $this->getJson(route('ai.show', $asked))->assertOk()->assertJsonPath('answer.says', 'No such table.');
    $this->actingAs($member(TeamRole::Member))->getJson(route('ai.show', $asked))->assertNotFound();

    $this->actingAs($member(TeamRole::Admin));
    $redis = ManagedDatabase::factory()->redis()->for($database->server)->for($database->team)->create(['status' => ManagedDatabase::READY]);
    $this->postJson(route('servers.databases.data.ai', [$database->server, $redis]), ['words' => 'every customer'])->assertNotFound();
});
