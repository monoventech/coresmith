<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\Redis\RedisKeys;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

const KEYS_SIZES = "ok\n# Keyspace\r\ndb0:keys=3,expires=0,avg_ttl=0\r\ndb1:keys=18400,expires=9,avg_ttl=0\r\n";

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->server = Server::factory()->for($this->team)->active()->create(['name' => 'forge-01', 'ssh_user' => 'root', 'host_key_fingerprint' => null]);
    $this->cache = ManagedDatabase::factory()->redis()->for($this->server)->for($this->team)->create(['name' => 'cache', 'port' => 6380, 'db_password' => 'sekret', 'status' => ManagedDatabase::READY]);
    $this->ssh = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $this->ssh);
});

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

function keysMember(TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create(['current_team_id' => test()->team->id]);
    test()->team->members()->attach($user, ['role' => $role->value, 'sees_everything' => true]);

    return $user->fresh();
}

function keysAsk(string $what, array $body = [], ?ManagedDatabase $database = null): TestResponse
{
    $database ??= test()->cache;

    return test()->postJson(route("servers.databases.keys.{$what}", [$database->server, $database]), $body);
}

test('a Redis has a data page of its own, reached from its page and noted once', function () {
    $owner = keysMember();
    $this->cache->applications()->attach(Application::factory()->for($this->server)->for($this->team)->create(['name' => 'atlas']));
    $this->actingAs($owner)->get(route('servers.databases.show', [$this->server, $this->cache]))->assertInertia(fn(AssertableInertia $page) => $page->where('data_href', route('servers.databases.keys.index', [$this->server, $this->cache]))->etc());

    foreach ([1, 2] as $visit) {
        $this->get(route('servers.databases.keys.index', [$this->server, $this->cache]))->assertInertia(fn(AssertableInertia $page) => $page->component('databases/Keys')
            ->where('database.name', 'cache')->where('database.shared', false)->where('used_by', ['atlas'])->where('blocked', null)->etc());
    }

    expect(Activity::query()->where('description', 'database_data_opened')->count())->toBe(1);
});

test('keys come from the first numbered database that has any, with nothing private on the command line', function () {
    $this->ssh->respondTo('keyspace', KEYS_SIZES)->respondTo("'\\''SCAN'\\''", "ok\n17\n300\n" . bin2hex('user:10') . " string -1 72\n" . bin2hex('user:9') . " hash 60000 1536\n" . bin2hex("\xff\x00") . " set -1 -1\n");

    $this->actingAs(keysMember());

    keysAsk('find', ['search' => 'user:', 'kind' => null, 'cursor' => '0'])->assertOk()->assertJson(['number' => 0, 'numbers' => [['number' => 0, 'keys' => 3], ['number' => 1, 'keys' => 18400]], 'cursor' => '17', 'looked' => 300])
        ->assertJsonPath('keys.2.name', '\xff\x00')
        ->assertJsonPath('keys.0', ['id' => bin2hex('user:9'), 'name' => 'user:9', 'kind' => 'hash', 'expires' => 60_000, 'bytes' => 1536, 'size' => "1.5\u{a0}KB"])
        ->assertJsonPath('keys.1.name', 'user:10')->assertJsonPath('keys.1.expires', null)->assertJsonPath('keys.2.size', null);

    $sent = $this->ssh->sent();
    [$password, $question] = explode("\n", $sent[1][1], 2);
    expect($password)->toBe('sekret')
        ->and(json_decode($question, true))->toMatchArray(['cursor' => '0', 'match' => bin2hex('*user:*'), 'exact' => bin2hex('user:'), 'kind' => '', 'most' => 50])
        ->and(implode("\n", $this->ssh->commands()))->not->toContain('sekret')->not->toContain('user:')
        ->and(Activity::query()->get()->toJson())->not->toContain('sekret')->not->toContain(bin2hex('user:'));
});

test('a wildcard is kept as it was typed, and the rest is taken literally', function (string $typed, string $pattern) {
    $this->ssh->respondTo('keyspace', KEYS_SIZES)->respondTo("'\\''SCAN'\\''", "ok\n0\n100\n");

    $this->actingAs(keysMember());
    keysAsk('find', ['number' => 1, 'search' => $typed])->assertOk()->assertJson(['number' => 1, 'keys' => [], 'cursor' => null]);

    expect(hex2bin(json_decode(explode("\n", $this->ssh->sent()[1][1], 2)[1], true)['match']))->toBe($pattern)->and($this->ssh->commands()[1])->toContain("'6380' '1'");
})->with([['cache:*', 'cache:*'], ['a[1]\b', '*a\[1\]\\\b*'], ['', ''], ['sess?', 'sess?']]);

test('a value is read with what it is and how long it has', function () {
    $lines = ['ok', 'hash', '60000', '512', '2', '-', '4 ' . bin2hex('name') . ' 3 ' . bin2hex('Ada'), '4 ' . bin2hex('note') . ' 0 '];
    $this->ssh->respondToSequence('GETRANGE', [[implode("\n", $lines) . "\n", 0], ["ok\nnone\n", 0], ["ok\nReJSON-RL\n-1\n99\n0\n-\n", 0]]);
    $this->actingAs(keysMember());
    $key = bin2hex('user:9');

    keysAsk('read', ['number' => 0, 'key' => $key])->assertExactJson(['value' => [
        'kind' => 'hash', 'expires' => 60_000, 'bytes' => 512, 'size' => "512\u{a0}B", 'total' => 2, 'after' => null, 'shown' => true,
        'items' => [['name' => 'name', 'text' => 'Ada', 'length' => 3, 'kept' => 3], ['name' => 'note', 'text' => '', 'length' => 0, 'kept' => 0]],
    ]]);
    keysAsk('read', ['number' => 0, 'key' => $key])->assertExactJson(['value' => null]);
    keysAsk('read', ['number' => 0, 'key' => $key])->assertJsonPath('value.shown', false);

    foreach (['', 'zz', 'abc', '61; rm'] as $wrong) {
        keysAsk('read', ['number' => 0, 'key' => $wrong])->assertStatus(422);
    }

    expect($this->ssh->commands())->toHaveCount(3);
});

test('deleting and emptying ask for what they need and never log a key', function () {
    $this->ssh->respondToSequence('UNLINK', [["ok\n1\n", 0], ["ok\n0\n", 0]])->respondTo('FLUSHDB', "ok\n");
    $this->actingAs(keysMember());
    $key = ['number' => 1, 'key' => bin2hex('laravel_session:abc')];

    keysAsk('delete', $key)->assertExactJson(['deleted' => true]);
    keysAsk('delete', $key)->assertExactJson(['deleted' => false]);
    keysAsk('empty', ['number' => 1, 'name' => 'cash'])->assertStatus(422)->assertJsonPath('message', 'Type cache to empty it.');
    keysAsk('empty', ['number' => 1, 'name' => 'cache'])->assertExactJson(['emptied' => true]);

    $logged = Activity::query()->whereIn('description', ['redis_key_deleted', 'redis_emptied'])->orderBy('id')->get();
    expect($logged->pluck('description')->all())->toBe(['redis_key_deleted', 'redis_emptied'])->and($logged->toJson())->not->toContain('laravel_session')->and($logged[1]->properties['number'])->toBe(1);
    $this->get(route('audit-log.index'))->assertOk();
});

test('a Redis that apps share can be read but not emptied, and Coresmith\'s own never shows', function () {
    $shared = ManagedDatabase::factory()->redis()->for($this->server)->for($this->team)->create(['name' => 'shared', 'port' => ManagedDatabase::SHARED_REDIS_PORT, 'db_password' => null, 'status' => ManagedDatabase::READY]);
    $this->ssh->respondTo('keyspace', KEYS_SIZES)->respondTo("'\\''SCAN'\\''", "ok\n0\n100\n");
    $this->actingAs(keysMember());

    keysAsk('find', [], $shared)->assertOk()->assertJsonPath('trouble', null);
    keysAsk('empty', ['number' => 0, 'name' => 'shared'], $shared)->assertForbidden();
    expect($this->ssh->sent()[0][1])->toStartWith("\n");

    $this->server->forceFill(['runs_coresmith' => true])->save();
    keysAsk('find', [], $shared->fresh())->assertNotFound();
    $this->get(route('servers.databases.show', [$this->server, $shared]))->assertInertia(fn(AssertableInertia $page) => $page->where('data_href', null)->etc());
    keysAsk('find')->assertOk();
});

test('only people who may see the password get in', function () {
    $postgres = ManagedDatabase::factory()->for($this->server)->for($this->team)->create(['type' => DatabaseType::Postgresql, 'name' => 'shop', 'status' => ManagedDatabase::READY]);
    $this->actingAs(keysMember(TeamRole::Member));
    keysAsk('find')->assertForbidden();
    $this->get(route('servers.databases.keys.index', [$this->server, $this->cache]))->assertForbidden();

    $this->actingAs(keysMember());
    keysAsk('find', [], $postgres)->assertNotFound();
    expect($this->ssh->commands())->toBe([]);
});

test('what Redis says back is put in plain words', function (string $output, string $text, ?string $words) {
    $this->ssh->respondTo('keyspace', $output);
    $this->actingAs(keysMember());

    keysAsk('find')->assertOk()->assertJsonPath('trouble.text', $text)->assertJsonPath('trouble.words', $words);
})->with([
    'not running' => ["Could not connect to Redis at 127.0.0.1:6380: Connection refused\n", "Redis on forge-01 isn't answering. Check that it's running, then try again.", null],
    'another password' => ["AUTH failed: WRONGPASS invalid username-password pair or user is disabled.\nNOAUTH Authentication required.\n", "Redis on forge-01 didn't accept the password Coresmith has. Rotate it on the database's page, then come back.", null],
    'something else' => ["ERR unknown command 'EVAL'\n", 'Redis refused it.', "ERR unknown command 'EVAL'"],
]);

test('text stays text, and bytes that are not text are spelled out', function (string $bytes, string $shown) {
    expect(RedisKeys::readable($bytes))->toBe($shown);
})->with([
    ["naïve\nline\ttab", "naïve\nline\ttab"],
    ["\x00\x01 ok", '\x00\x01 ok'],
    ["h\xc3\xa9llo \xe2\x82", 'h\xc3\xa9llo \xe2\x82'],
    ["caf\xe9", 'caf\xe9'],
    ["\xff\xfeab", '\xff\xfeab'],
    ['', ''],
]);

test('a text cut in the middle of a character loses only the half', function () {
    expect(RedisKeys::readable("h\xc3\xa9llo \xe2\x82", true))->toBe('héllo ')->and(RedisKeys::readable("\xff\xfe", true))->toBe('\xff\xfe');
});

test('a Redis that takes too long is not called unreachable, and a change that may have gone through says so', function () {
    $this->ssh->respondTo('keyspace', '', 124)->respondTo('UNLINK', '', 124);
    $this->actingAs(keysMember());

    keysAsk('find')->assertOk()->assertJsonPath('trouble.text', 'Redis on forge-01 took too long to answer, so Coresmith stopped waiting.');
    keysAsk('delete', ['number' => 0, 'key' => '61'])->assertJsonPath('trouble.text', 'Redis on forge-01 took too long to answer, so Coresmith stopped waiting. It may still have gone through, so read the keys again before you try once more.');
    expect($this->ssh->commands()[0])->toContain('timeout -s INT -k 2')->toEndWith("'12'");
});

test('someone who sees only some apps is not told the names of the others', function () {
    $developer = User::factory()->create(['current_team_id' => $this->team->id]);
    $this->team->members()->attach($developer, ['role' => TeamRole::Developer->value]);
    $apps = array_map(fn(string $name): string => Application::factory()->for($this->server)->for($this->team)->create(['name' => $name, 'created_by' => $name === 'atlas' ? $developer->id : null])->id, ['atlas', 'billing']);
    $this->cache->forceFill(['created_by' => $developer->id])->save();
    $this->cache->applications()->attach($apps);

    $this->actingAs($developer->fresh())->get(route('servers.databases.keys.index', [$this->server, $this->cache]))->assertInertia(fn(AssertableInertia $page) => $page->where('used_by', ['atlas'])->etc());
});
