<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Models\ManagedDatabase;
use App\Models\SavedQuery;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;

function savedQueryDatabase(DatabaseType $type = DatabaseType::Postgresql): ManagedDatabase
{
    $server = Server::factory()->for(Team::factory())->active()->create(['name' => 'forge-01']);

    return ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => $type, 'name' => 'shop', 'db_password' => 'sekret', 'status' => ManagedDatabase::READY, 'is_external' => false]);
}

function savedQueryMember(ManagedDatabase $database, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create(['current_team_id' => $database->team_id]);
    $database->team->members()->attach($user, ['role' => $role->value]);

    return $user->fresh();
}

function savedQueryCall(string $method, ManagedDatabase $database, array $body = [], ?SavedQuery $query = null): TestResponse
{
    $name = ['POST' => 'store', 'PUT' => 'update', 'DELETE' => 'destroy'][$method];

    return test()->json($method, route("servers.databases.data.queries.{$name}", [$database->server, $database, ...($query === null ? [] : [$query])]), $body);
}

test('a query is saved, changed and deleted, and everyone who opens the data sees it', function () {
    $database = savedQueryDatabase();
    $owner = savedQueryMember($database);
    $this->actingAs($owner);

    savedQueryCall('POST', $database, ['name' => '  Orders   this week ', 'sql' => "\r\nSELECT *\r\nFROM orders;\n"])->assertOk();
    $query = SavedQuery::query()->sole();
    expect($query->only(['name', 'sql', 'created_by', 'database_id']))->toBe(['name' => 'Orders this week', 'sql' => "SELECT *\nFROM orders;", 'created_by' => $owner->id, 'database_id' => $database->id])
        ->and(DB::table('saved_queries')->value('sql'))->not->toContain('orders');

    $this->actingAs(savedQueryMember($database, TeamRole::Admin));
    savedQueryCall('PUT', $database, ['sql' => 'SELECT 1;'], $query)->assertOk()->assertExactJson(['id' => $query->id, 'saved' => [['id' => $query->id, 'name' => 'Orders this week', 'sql' => 'SELECT 1;']]]);
    savedQueryCall('DELETE', $database, [], $query)->assertOk()->assertExactJson(['id' => $query->id, 'saved' => []]);

    $logged = Activity::query()->where('description', 'like', 'saved_query_%')->orderBy('id')->get();
    expect($logged->pluck('description')->all())->toBe(['saved_query_added', 'saved_query_changed', 'saved_query_deleted'])
        ->and($logged->pluck('properties')->map->all()->unique()->values()->all())->toBe([['query' => 'Orders this week']]);
});

test('the SQL tab lists them by name, as people count', function () {
    $database = savedQueryDatabase(DatabaseType::Mysql);
    SavedQuery::factory()->for($database, 'database')->forEachSequence(['name' => 'report 10'], ['name' => 'Report 2'], ['name' => 'all customers'])->create();
    SavedQuery::factory()->create(['name' => 'of another database']);

    $this->actingAs(savedQueryMember($database))->get(route('servers.databases.data.index', [$database->server, $database, 'tab' => 'sql']))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('queries', fn($queries): bool => collect($queries)->pluck('name')->all() === ['all customers', 'Report 2', 'report 10'])
            ->where('urls.queries', route('servers.databases.data.queries.store', [$database->server, $database]))->etc());
});

test('a name is needed once, and a query has to fit', function (array $body, string $message) {
    $database = savedQueryDatabase();
    SavedQuery::factory()->for($database, 'database')->create(['name' => 'Orders']);

    $this->actingAs(savedQueryMember($database));
    savedQueryCall('POST', $database, $body)->assertStatus(422)->assertJsonPath('message', $message);
    expect(SavedQuery::query()->count())->toBe(1);
})->with([
    'no name' => [['name' => ' ', 'sql' => 'SELECT 1'], 'Give it a name.'],
    'a long name' => [['name' => str_repeat('n', 81), 'sql' => 'SELECT 1'], 'Pick a name of up to 80 characters.'],
    'a name that is taken' => [['name' => 'ORDERS', 'sql' => 'SELECT 1'], "There's already a query called ORDERS. Pick another name."],
    'no SQL' => [['name' => 'Empty', 'sql' => ' '], 'Write some SQL first.'],
    'a long one' => [['name' => 'Long', 'sql' => str_repeat('x', 20_001)], 'That is too long to save. Coresmith keeps queries of up to 20,000 characters.'],
]);

test('a database has fifty at most, and changing one can not rename it', function () {
    $database = savedQueryDatabase();
    $queries = SavedQuery::factory()->count(SavedQuery::MOST)->for($database, 'database')->create();
    $this->actingAs(savedQueryMember($database));

    savedQueryCall('POST', $database, ['name' => 'One more', 'sql' => 'SELECT 1'])->assertStatus(422)->assertJsonPath('message', 'shop has 50 saved queries, which is the most it can have. Delete one first.');
    savedQueryCall('PUT', $database, ['name' => 'Renamed', 'sql' => 'SELECT 2'], $queries->first())->assertStatus(422);
    expect($queries->first()->fresh()->sql)->toBe('SELECT 1;');
});

test('only people who may see the password use them, and only on their own database', function () {
    $database = savedQueryDatabase();
    $other = savedQueryDatabase();
    $query = SavedQuery::factory()->for($other, 'database')->create();
    $redis = ManagedDatabase::factory()->redis()->for($database->server)->for($database->team)->create(['status' => ManagedDatabase::READY]);

    $this->actingAs(savedQueryMember($database, TeamRole::Member));
    savedQueryCall('POST', $database, ['name' => 'Mine', 'sql' => 'SELECT 1'])->assertForbidden();

    $this->actingAs(savedQueryMember($database));
    savedQueryCall('PUT', $database, ['sql' => 'SELECT 2'], $query)->assertNotFound();
    savedQueryCall('DELETE', $database, [], $query)->assertNotFound();
    savedQueryCall('DELETE', $other, [], $query)->assertNotFound();
    savedQueryCall('POST', $redis, ['name' => 'Mine', 'sql' => 'SELECT 1'])->assertNotFound();

    expect(SavedQuery::query()->sole()->sql)->toBe('SELECT 1;');
});
