<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\Plan;
use App\Enums\PlanFeature;
use App\Enums\PowerState;
use App\Enums\TeamRole;
use App\Exceptions\TestCopyStuck;
use App\Jobs\FillNewDatabase;
use App\Jobs\GoBackInTime;
use App\Jobs\MakeTestCopy;
use App\Jobs\RefreshTestCopy;
use App\Models\Application;
use App\Models\BackupDestination;
use App\Models\DatabaseHistory;
use App\Models\DatabaseHistoryCopy;
use App\Models\DatabaseUser;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Notifications\DatabaseRestoreNotification;
use App\Services\Billing\PlanChangeGuard;
use App\Services\Database\AppPause;
use App\Services\Database\DataColumn;
use App\Services\Database\DataTable;
use App\Services\Database\History\HistoryBucket;
use App\Services\Database\RestoreProgress;
use App\Services\Database\TestCopies\TestCopies;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use App\Services\Teams\TeamAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\CloudBilling;
use Tests\Support\FakeSSHTransport;

const TEST_COPY_STAMP = '20261214023100';

function testCopyServer(?Team $team = null, string $name = 'forge-01'): Server
{
    return Server::factory()->for($team ?? Team::factory()->create())->active()->create(['name' => $name, 'host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'ssh_user' => 'root', 'meta' => ['installed_databases' => ['postgresql', 'mysql']]]);
}

function testCopyOwner(Team $team): User
{
    $user = User::factory()->create(['current_team_id' => $team->id]);
    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

    return $user->fresh();
}

function testCopyTransport(string $listed = "shop-20261214023100.sql.gz\t2048\n"): FakeSSHTransport
{
    $transport = (new FakeSSHTransport)->respondTo('find ', $listed)->respondTo('mktemp', "/tmp/tmp.TeSt123456\n");
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return $transport;
}

function testCopySource(Server $server, string $name = 'shop', DatabaseType $type = DatabaseType::Postgresql): ManagedDatabase
{
    return ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => $type, 'name' => $name, 'db_user' => $name, 'db_password' => 'S0urcePassw0rd', 'port' => $type === DatabaseType::Mysql ? 3306 : 5432, 'status' => ManagedDatabase::READY, 'is_external' => false]);
}

function testCopyOf(ManagedDatabase $source, string $name = 'shop_test', array $hides = []): ManagedDatabase
{
    return ManagedDatabase::factory()->for($source->server)->for($source->team)->create(['type' => $source->type, 'name' => $name, 'db_user' => $name, 'db_password' => 'C0pyPassw0rd', 'port' => $source->port, 'status' => ManagedDatabase::READY, 'is_external' => false, 'branch' => ['of' => (string) $source->id, 'of_name' => $source->name, 'from' => 'newest', 'hides' => $hides, 'made_at' => now()->toIso8601String(), 'refreshed_at' => null]]);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00'));
    Notification::fake();
});

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

test('test copies come with Pro and Business, and a team that leaves them keeps its copies as they are', function () {
    CloudBilling::enable();
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    $source = testCopySource(Server::factory()->for($team)->active()->create());
    $note = "Your test copies stay as they are, and you can't refresh them or make another.";

    expect(Plan::Pro->includes(PlanFeature::TestCopies))->toBeTrue()->and(Plan::Business->includes(PlanFeature::TestCopies))->toBeTrue()->and(Plan::Starter->includes(PlanFeature::TestCopies))->toBeFalse()
        ->and(PlanFeature::TestCopies->note())->toBe('Test copies are part of Pro and Business.')
        ->and(app(PlanChangeGuard::class)->notes($team, Plan::Starter))->not->toContain($note);

    testCopyOf($source);
    expect(app(PlanChangeGuard::class)->notes($team, Plan::Starter))->toContain($note)
        ->and(app(PlanChangeGuard::class)->notes($team, Plan::Business))->not->toContain($note);
});

test('a test copy knows its source, and a source lists only its own copies', function () {
    $server = Server::factory()->active()->create();
    $source = testCopySource($server);
    $other = testCopySource($server, 'blog');
    $copy = testCopyOf($source);
    testCopyOf($other, 'blog_test');

    expect($copy->isTestCopy())->toBeTrue()->and($source->isTestCopy())->toBeFalse()
        ->and($copy->testCopySource()?->is($source))->toBeTrue()
        ->and($source->testCopies()->pluck('name')->all())->toBe(['shop_test']);

    $source->delete();
    expect($copy->fresh()->testCopySource())->toBeNull()->and($copy->fresh()->isTestCopy())->toBeTrue();
});

test('a test copy of the newest backup is made beside its source and remembers what it hides', function () {
    Queue::fake();
    $source = testCopySource(testCopyServer());
    testCopyTransport();
    $hides = [['schema' => null, 'table' => 'users', 'column' => 'email', 'as' => 'email'], ['schema' => 'crm', 'table' => 'leads', 'column' => 'name', 'as' => 'text']];

    $response = $this->actingAs(testCopyOwner($source->team))->post(route('servers.databases.test-copies.store', [$source->server, $source]), ['from' => 'newest', 'hides' => $hides]);
    $copy = ManagedDatabase::query()->where('name', 'shop_test')->sole();

    $response->assertRedirect(route('servers.databases.show', [$source->server, $copy]))->assertSessionHas('success', 'Making shop_test, a test copy of shop.');
    expect($copy->isTestCopy())->toBeTrue()->and($copy->testCopySource()?->is($source))->toBeTrue()
        ->and($copy->branch)->toMatchArray(['from' => 'newest', 'of_name' => 'shop', 'hides' => $hides])
        ->and($copy->restore)->toMatchArray(['state' => 'running', 'stamp' => TEST_COPY_STAMP, 'copy_of' => 'shop', 'test' => true, 'back' => false])
        ->and(Activity::query()->where('description', 'database_test_copied')->sole()->properties->all())->toBe(['of' => 'shop', 'hides' => 2]);
    Queue::assertPushed(FillNewDatabase::class, fn(FillNewDatabase $job): bool => $job->database->is($copy) && $job->stamp === TEST_COPY_STAMP && $job->key === null);
});

test('a copy made now backs up first, and reaches another server only through a bucket', function () {
    Queue::fake();
    $source = testCopySource(testCopyServer());
    $other = testCopyServer($source->team, 'forge-02');
    $owner = testCopyOwner($source->team);
    testCopyTransport();
    $store = fn(?Server $on) => $this->actingAs($owner)->post(route('servers.databases.test-copies.store', [$source->server, $source]), ['from' => 'now', 'on' => $on?->id, 'hides' => []]);

    $store($other)->assertSessionHasErrors(['from' => 'A backup made now reaches another server through your bucket, and this team has none. Make the copy on forge-01, or connect a bucket in Settings, Team first.']);
    $store(null)->assertSessionHas('success');

    Queue::assertPushed(MakeTestCopy::class, fn(MakeTestCopy $job): bool => $job->source->is($source) && $job->copy->name === 'shop_test' && strlen($job->stamp) === 14);
});

test('a source with no backup, a Starter team, or one with no tables to copy is refused before anything is made', function () {
    Queue::fake();
    $source = testCopySource(testCopyServer());
    $owner = testCopyOwner($source->team);
    $store = fn(ManagedDatabase $database, ?User $as = null) => $this->actingAs($as ?? $owner)->post(route('servers.databases.test-copies.store', [$database->server, $database]), ['from' => 'newest', 'hides' => []]);

    testCopyTransport('');
    $store($source)->assertSessionHasErrors(['from' => 'shop has no finished backup yet. Make the copy from a backup made now.']);
    $store(ManagedDatabase::factory()->for($source->server)->for($source->team)->create(['type' => DatabaseType::Redis, 'name' => 'cache', 'status' => ManagedDatabase::READY]))->assertSessionHasErrors(['from' => 'Test copies are for PostgreSQL, MySQL and MariaDB databases.']);

    CloudBilling::enable();
    $starter = Team::factory()->subscribed(Plan::Starter)->create();
    testCopyTransport();
    $store(testCopySource(testCopyServer($starter)), testCopyOwner($starter))->assertSessionHasErrors(['from' => 'Test copies are part of Pro and Business.']);

    expect(ManagedDatabase::query()->whereNotNull('branch')->exists())->toBeFalse();
    Queue::assertNothingPushed();
});

test('a test copy is filled with its own user shut out, hidden, then opened with its stored password', function () {
    $source = testCopySource(testCopyServer());
    $copy = testCopyOf($source, hides: [['schema' => null, 'table' => 'users', 'column' => 'email', 'as' => 'email']]);
    $copy->forceFill(['status' => ManagedDatabase::CREATING, 'restore' => ['state' => 'running', 'copy_of' => 'shop', 'stamp' => TEST_COPY_STAMP, 'step' => 'queued', 'test' => true]])->save();
    $transport = testCopyTransport()->respondToSequence("-d 'shop_test' -Atq", [["coresmith-hiding [null, \"users\", \"email\", 255, true]\n"], ["coresmith-hiding users\n"]]);

    app()->call([new FillNewDatabase($copy->fresh(), $source, TEST_COPY_STAMP, null, 2048, (string) testCopyOwner($source->team)->id), 'handle']);

    $copy->refresh();
    $sent = array_column($transport->sent(), 1);
    $first = collect($sent)->search(fn(string $input): bool => str_contains($input, 'ALTER ROLE "shop_test" WITH PASSWORD') && !str_contains($input, (string) $copy->db_password));
    $hidden = collect($sent)->search(fn(string $input): bool => str_contains($input, 'UPDATE "public"."users" SET "email"'));
    $opened = collect($sent)->search(fn(string $input): bool => str_contains($input, 'ALTER ROLE "shop_test" WITH PASSWORD ' . "'{$copy->db_password}'"), true);
    preg_match("/PASSWORD '([^']+)'/", (string) $sent[$first], $temporary);

    expect($copy->status)->toBe(ManagedDatabase::READY)->and($copy->restore)->toMatchArray(['state' => 'done', 'error' => null])
        ->and($first)->toBeInt()->and($hidden)->toBeGreaterThan($first)->and($opened)->toBeGreaterThan($hidden)
        ->and(implode("\n", $transport->uploads()))->toContain($temporary[1])
        ->and($copy->branch['refreshed_at'])->not->toBeNull();
    Notification::assertSentTo($source->team->members()->first(), DatabaseRestoreNotification::class, fn(DatabaseRestoreNotification $notification): bool => $notification->succeeded && collect($notification->steps)->keys()->sort()->values()->all() === ['copying', 'hiding', 'restoring']);
});

test('when hiding fails, the copy is emptied before anyone gets in, and the page says what to change', function (string $facts, array $done, string $error) {
    $source = testCopySource(testCopyServer());
    $copy = testCopyOf($source, hides: [['schema' => null, 'table' => 'users', 'column' => 'email', 'as' => 'empty']]);
    $copy->forceFill(['status' => ManagedDatabase::CREATING, 'restore' => ['state' => 'running', 'copy_of' => 'shop', 'stamp' => TEST_COPY_STAMP, 'step' => 'queued', 'test' => true]])->save();
    $transport = testCopyTransport()->respondTo("-d 'shop_test' -Atq", $facts)->respondTo('ON_ERROR_STOP=1 -Atq', ...$done);

    app()->call([new FillNewDatabase($copy->fresh(), $source, TEST_COPY_STAMP, null, 2048, (string) testCopyOwner($source->team)->id), 'handle']);

    $copy->refresh();
    $commands = $transport->commands();
    $emptied = collect($commands)->keys()->filter(fn(int $at): bool => str_contains($commands[$at], 'DROP DATABASE'))->last();
    $opened = collect($transport->inputs())->filter(fn(string $input): bool => str_contains($input, "WITH PASSWORD '{$copy->db_password}'"))->keys()->last();

    expect($copy->restore)->toMatchArray(['state' => 'failed', 'error' => $error])
        ->and($emptied)->toBeInt()->and($opened)->toBeGreaterThan($emptied)
        ->and($copy->branch['filling'])->toBeFalse()->and($copy->restoring())->toBeFalse();
})->with([
    'a column that is gone' => ['', [''], "users.email isn't in shop's data any more, so Coresmith emptied shop_test. Change the hidden columns, then refresh it."],
    'the database refused' => ["coresmith-hiding [null, \"users\", \"email\", 255, false]\n", ["coresmith-hiding users\nERROR:  duplicate key value violates unique constraint \"users_email_key\"\nDETAIL:  Key (email)=() already exists.\n", 3], 'Coresmith couldn\'t hide the columns of users in shop_test, so it emptied the copy. The database said: duplicate key value violates unique constraint "users_email_key". Change how they\'re hidden, then refresh it.'],
]);

test('the dialog gets the text columns and the ones that look personal, and hears when the server does not answer', function () {
    $tables = [
        new DataTable(null, 'users', false, 10, 8192, [new DataColumn('id', 'bigint', 1), new DataColumn('email', 'character varying(255)'), new DataColumn('first_name', 'text'), new DataColumn('age', 'integer')]),
        new DataTable(null, 'totals', true, null, null, [new DataColumn('label', 'text')]),
        new DataTable(null, 'counters', false, 1, 8192, [new DataColumn('id', 'bigint', 1), new DataColumn('hits', 'integer')]),
    ];

    expect(TestCopies::listed(DatabaseType::Postgresql, $tables))->toBe([
        'tables' => [['schema' => null, 'name' => 'users', 'columns' => ['email', 'first_name']]],
        'suggested' => [['schema' => null, 'table' => 'users', 'column' => 'email', 'as' => 'email'], ['schema' => null, 'table' => 'users', 'column' => 'first_name', 'as' => 'text']],
    ]);

    expect(TestCopies::listed(DatabaseType::Postgresql, [new DataTable(null, 'remote_users', false, null, null, [new DataColumn('email', 'text')], foreign: true)]))->toBe(['tables' => [], 'suggested' => []]);

    $source = testCopySource(testCopyServer());
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->refuseConnections());
    $this->actingAs(testCopyOwner($source->team))->getJson(route('servers.databases.test-copies.columns', [$source->server, $source]))
        ->assertOk()->assertJson(['error' => "Coresmith couldn't read shop's columns, because forge-01 didn't answer. Try again once it does, or use Restore as a new database for a plain copy."]);
});

test("a refresh keeps the copy's name, users and password, stops and starts its apps, and hides the data again", function () {
    Queue::fake();
    $source = testCopySource(testCopyServer());
    $copy = testCopyOf($source, hides: [['schema' => null, 'table' => 'users', 'column' => 'email', 'as' => 'email']]);
    DatabaseUser::factory()->create(['database_id' => $copy->id, 'name' => 'reports']);
    $app = Application::factory()->for($source->server)->for($source->team)->create(['name' => 'staging', 'power_state' => PowerState::Active, 'current_release' => '20261215-090000']);
    $owner = testCopyOwner($source->team);
    testCopyTransport();

    $this->actingAs($owner)->post(route('servers.databases.test-copies.refresh', [$source->server, $copy]), ['from' => 'newest', 'name' => 'shop_test', 'stop' => [$app->id]])->assertSessionHas('success', 'Refreshing shop_test from shop.');
    Queue::assertPushed(RefreshTestCopy::class, fn(RefreshTestCopy $job): bool => $job->copy->is($copy) && $job->stamp === TEST_COPY_STAMP && $job->stop === [$app->id]);

    $transport = testCopyTransport()->respondToSequence("-d 'shop_test' -Atq", [["coresmith-hiding [null, \"users\", \"email\", 255, true]\n"], ["coresmith-hiding users\n"]]);
    app()->call([new RefreshTestCopy($copy->fresh(), 'newest', TEST_COPY_STAMP, [$app->id], (string) $owner->id), 'handle']);

    $copy->refresh();
    $sent = implode("\n", $transport->inputs());
    expect($copy->restore)->toMatchArray(['state' => 'done', 'error' => null, 'refresh' => true])
        ->and($copy->only(['name', 'db_user', 'db_password']))->toBe(['name' => 'shop_test', 'db_user' => 'shop_test', 'db_password' => 'C0pyPassw0rd'])
        ->and(array_keys($copy->restore['steps']))->toEqualCanonicalizing(['copying', 'stopping', 'restoring', 'hiding', 'starting'])
        ->and($sent)->toContain('ALTER ROLE "reports" NOLOGIN;', 'UPDATE "public"."users" SET "email"', 'ALTER ROLE "reports" LOGIN;', "WITH PASSWORD 'C0pyPassw0rd'")
        ->and(implode("\n", $transport->commands()))->toContain('DROP DATABASE')
        ->and($app->refresh()->power_state)->toBe(PowerState::Active)
        ->and(Activity::query()->where('description', 'database_test_refreshed')->sole()->properties->all())->toBe(['of' => 'shop', 'hides' => 1]);
});

test('a sleeping staging app on the copy stays asleep through the refresh, out of reach of visits, and is armed again after', function () {
    $source = testCopySource(testCopyServer());
    $copy = testCopyOf($source);
    $sleeper = Application::factory()->for($source->server)->for($source->team)->create(['name' => 'staging', 'power_state' => PowerState::Sleeping, 'current_release' => '20261215-090000']);
    $sleeper->databases()->attach($copy->getKey());
    $owner = testCopyOwner($source->team);

    $transport = testCopyTransport();
    app()->call([new RefreshTestCopy($copy->fresh(), 'newest', TEST_COPY_STAMP, [], (string) $owner->id), 'handle']);
    $commands = collect($transport->commands());
    $disarmed = $commands->search("rm -f '/var/lib/coresmith-wake/{$sleeper->slug}'");
    $dropped = $commands->search(fn(string $command): bool => str_contains($command, 'DROP DATABASE'));
    $armed = $commands->keys()->last(fn(int $at): bool => str_starts_with($commands[$at], 'bash -c ') && str_contains($commands[$at], "'{$sleeper->slug}'"));

    expect($copy->refresh()->restore)->toMatchArray(['state' => 'done', 'error' => null])
        ->and(array_keys($copy->restore['steps']))->not->toContain('stopping')
        ->and($disarmed)->not->toBeFalse()
        ->and($disarmed)->toBeLessThan($dropped)
        ->and($armed)->toBeGreaterThan($dropped)
        ->and(AppPause::holds($sleeper))->toBeFalse()
        ->and($sleeper->fresh()->power_state)->toBe(PowerState::Sleeping);
});

test("a refresh needs the copy's name typed, waits for one already running, and stops when the source is gone", function () {
    Queue::fake();
    $source = testCopySource(testCopyServer());
    $copy = testCopyOf($source);
    $owner = testCopyOwner($source->team);
    testCopyTransport();
    $refresh = fn(array $asked = []) => $this->actingAs($owner)->post(route('servers.databases.test-copies.refresh', [$source->server, $copy]), ['from' => 'newest', 'name' => 'shop_test', ...$asked]);

    $refresh(['name' => 'shop'])->assertSessionHasErrors(['name' => 'Type shop_test to confirm.']);
    $copy->forceFill(['restore' => ['state' => 'running', 'step' => 'restoring']])->save();
    $refresh()->assertSessionHas('error', "shop_test is already being filled. Try again once it's done.");
    $copy->forceFill(['restore' => null])->save();
    $source->delete();
    $refresh()->assertSessionHas('error', "shop is gone, so shop_test can't be refreshed.");

    Queue::assertNothingPushed();
});

test('hidden columns changed on a refresh are kept once that refresh has hidden them, and not when it fails', function () {
    Queue::fake();
    $source = testCopySource(testCopyServer());
    $before = [['schema' => null, 'table' => 'users', 'column' => 'email', 'as' => 'email']];
    $copy = testCopyOf($source, hides: $before);
    $owner = testCopyOwner($source->team);
    testCopyTransport();
    $hides = [['schema' => null, 'table' => 'users', 'column' => 'email', 'as' => 'text'], ['schema' => null, 'table' => 'users', 'column' => 'phone', 'as' => 'empty']];

    $this->actingAs($owner)->post(route('servers.databases.test-copies.refresh', [$source->server, $copy]), ['from' => 'newest', 'name' => 'shop_test', 'hides' => $hides])->assertSessionHas('success');

    expect($copy->refresh()->branch['hides'])->toEqual($before);
    Queue::assertPushed(RefreshTestCopy::class, fn(RefreshTestCopy $job): bool => $job->hides == $hides);

    $refresh = function (string $facts) use ($copy, $owner, $hides): FakeSSHTransport {
        $transport = testCopyTransport()->respondTo("-d 'shop_test' -Atq", $facts);
        app()->call([new RefreshTestCopy($copy->fresh(), 'newest', TEST_COPY_STAMP, [], (string) $owner->id, $hides), 'handle']);

        return $transport;
    };

    $refresh("coresmith-hiding [null, \"users\", \"email\", 255, true]\n");
    expect($copy->refresh()->branch['hides'])->toEqual($before)->and($copy->restore['state'])->toBe('failed');

    $transport = $refresh("coresmith-hiding [null, \"users\", \"email\", 255, true]\ncoresmith-hiding [null, \"users\", \"phone\", 40, true]\n");
    expect($copy->refresh()->branch['hides'])->toEqual($hides)->and($copy->restore['state'])->toBe('done')
        ->and($transport->inputFor('ON_ERROR_STOP=1 -Atq'))->toContain('"phone" = NULL');
});

test('a refresh from a backup made now reaches a copy on another server only through a bucket', function () {
    Queue::fake();
    $source = testCopySource(testCopyServer());
    $copy = testCopyOf($source);
    $copy->forceFill(['server_id' => testCopyServer($source->team, 'forge-02')->id])->save();
    testCopyTransport();

    $this->actingAs(testCopyOwner($source->team))->post(route('servers.databases.test-copies.refresh', [$copy->fresh()->server, $copy]), ['from' => 'now', 'name' => 'shop_test'])
        ->assertSessionHasErrors(['from' => "A backup made now reaches forge-02 through your bucket, and this team has none. Refresh it from shop's newest backup, or connect a bucket in Settings, Team first."]);

    expect($copy->fresh()->restore)->toBeNull();
    Queue::assertNothingPushed();
});

test('a fill that dies part way empties the copy before giving its password back, and a copy it cannot empty stays shut', function (bool $empties, string $error) {
    $source = testCopySource(testCopyServer());
    $copy = testCopyOf($source, hides: [['schema' => null, 'table' => 'users', 'column' => 'email', 'as' => 'email']]);
    $copy->forceFill(['restore' => ['state' => 'running', 'copy_of' => 'shop', 'stamp' => TEST_COPY_STAMP, 'step' => 'restoring', 'test' => true], 'branch' => [...$copy->branch, 'filling' => true]])->save();
    $owner = testCopyOwner($source->team);
    $transport = testCopyTransport();
    $empties || $transport->respondTo('DROP DATABASE', 'ERROR:  could not drop', 1);

    (new FillNewDatabase($copy->fresh(), $source, TEST_COPY_STAMP, null, 2048, (string) $owner->id))->failed(new RuntimeException('Timed out.'));

    $copy->refresh();
    $opened = collect($transport->inputs())->contains(fn(string $input): bool => str_contains($input, "WITH PASSWORD 'C0pyPassw0rd'"));
    expect($copy->restore)->toMatchArray(['state' => 'failed', 'error' => $error])
        ->and($copy->restoring())->toBe(!$empties)->and($opened)->toBe($empties)
        ->and(implode("\n", $transport->commands()))->toContain('DROP DATABASE');

    $this->actingAs($owner)->put(route('servers.databases.password.update', [$source->server, $copy]))
        ->assertSessionHas($empties ? 'success' : 'error', $empties ? 'Password rotated. Give the new one to the apps that use it.' : "Coresmith hasn't finished putting data into shop_test. Rotate the password once it has.");
})->with([
    'emptied' => [true, "Making shop_test stopped before it finished, so delete it and try again. shop wasn't touched."],
    'stuck' => [false, "Coresmith couldn't hide shop_test's data or empty it, so nobody can sign in to it. Refresh it to try again, or delete it."],
]);

test('a stuck copy can still be refreshed, and a refresh that dies part way says what it left behind', function () {
    Queue::fake();
    $source = testCopySource(testCopyServer());
    $copy = testCopyOf($source);
    $copy->forceFill(['restore' => ['state' => 'failed', 'copy_of' => 'shop', 'stamp' => TEST_COPY_STAMP, 'test' => true], 'branch' => [...$copy->branch, 'filling' => true]])->save();
    $owner = testCopyOwner($source->team);
    testCopyTransport()->respondTo('DROP DATABASE', 'ERROR:  could not drop', 1);

    $this->actingAs($owner)->post(route('servers.databases.test-copies.refresh', [$source->server, $copy]), ['from' => 'newest', 'name' => 'shop_test'])->assertSessionHas('success');
    Queue::assertPushed(RefreshTestCopy::class);

    (new RefreshTestCopy($copy->fresh(), 'newest', TEST_COPY_STAMP, [], (string) $owner->id))->failed(null);
    expect($copy->fresh()->restore['error'])->toBe("Coresmith couldn't hide shop_test's data or empty it, so nobody can sign in to it. Refresh it to try again, or delete it. Apps that Coresmith stopped for it may still be down, so start them from their pages.");
});

test('a copy whose gate fails half shut is opened again and keeps its data, since nothing new went in', function () {
    $source = testCopySource(testCopyServer());
    $copy = testCopyOf($source, hides: [['schema' => null, 'table' => 'users', 'column' => 'email', 'as' => 'email']]);
    DatabaseUser::factory()->create(['database_id' => $copy->id, 'name' => 'reports']);
    $transport = (new FakeSSHTransport)->respondToSequence('sudo -u postgres psql -v ON_ERROR_STOP=1', [[''], ['ERROR:  could not lock', 1], ['']]);
    $connection = (new SSHConnection($source->server, $transport))->connect();

    $failed = rescue(fn() => app(TestCopies::class)->load($connection, $copy->fresh(), '/var/coresmith/backups/shop/.restore.sql.gz', new RestoreProgress($copy, TEST_COPY_STAMP, (string) testCopyOwner($source->team)->id)), fn(Throwable $e): Throwable => $e, false);

    $inputs = implode("\n", $transport->inputs());
    expect($failed)->toBeInstanceOf(Throwable::class)->not->toBeInstanceOf(TestCopyStuck::class)
        ->and(implode("\n", $transport->commands()))->not->toContain('DROP DATABASE')
        ->and($copy->fresh()->branch['filling'])->toBeFalse()
        ->and(strrpos($inputs, "WITH PASSWORD 'C0pyPassw0rd'"))->toBeGreaterThan(strpos($inputs, 'NOLOGIN'))
        ->and($inputs)->toContain('ALTER ROLE "reports" LOGIN;');
});

test('a refresh stops only the apps the person may change, and the page offers only those', function () {
    Queue::fake();
    $source = testCopySource(testCopyServer());
    $developer = User::factory()->create(['current_team_id' => $source->team_id]);
    $source->team->members()->attach($developer, ['role' => TeamRole::Developer->value, 'sees_everything' => true]);
    $source->forceFill(['created_by' => $developer->id])->save();
    $copy = testCopyOf($source);
    $copy->forceFill(['created_by' => $developer->id])->save();
    $theirs = Application::factory()->for($source->server)->for($source->team)->create(['name' => 'staging']);
    Application::factory()->for($source->server)->for($source->team)->create(['name' => 'preview', 'created_by' => $developer->id]);
    testCopyTransport();
    $this->actingAs($developer->fresh());
    $refresh = fn() => $this->post(route('servers.databases.test-copies.refresh', [$source->server, $copy]), ['from' => 'newest', 'name' => 'shop_test', 'stop' => [$theirs->id]]);

    $refresh()->assertSessionHasErrors(['stop.0' => "One of those apps isn't one you can see. Reload the page and choose again."]);
    app(TeamAccess::class)->grant($source->team, $developer, $theirs);
    $this->get(route('servers.databases.show', [$source->server, $copy]))->assertInertia(fn(AssertableInertia $page) => $page->where('apps', fn($apps): bool => collect($apps)->pluck('name')->all() === ['preview']));
    $refresh()->assertSessionHasErrors(['stop.0' => "You can't stop staging. Untick it, or ask someone who may change it."]);
    Queue::assertNotPushed(RefreshTestCopy::class);
});

test("a test copy never names another team's database as its source", function () {
    $copy = testCopyOf(testCopySource(testCopyServer()));
    $theirs = testCopySource(testCopyServer(name: 'forge-09'), 'theirs');
    $copy->forceFill(['branch' => [...$copy->branch, 'of' => (string) $theirs->id]])->save();

    expect($copy->fresh()->testCopySource())->toBeNull()->and($copy->fresh()->isTestCopy())->toBeTrue();
});

test('rotating a password waits until Coresmith has finished putting data in, for any database', function () {
    $source = testCopySource(testCopyServer());
    $source->forceFill(['restore' => ['state' => 'running', 'stamp' => TEST_COPY_STAMP, 'step' => 'restoring']])->save();
    testCopyTransport();

    $this->actingAs(testCopyOwner($source->team))->put(route('servers.databases.password.update', [$source->server, $source]))
        ->assertSessionHas('error', "Coresmith hasn't finished putting data into shop. Rotate the password once it has.");

    expect($source->fresh()->db_password)->toBe('S0urcePassw0rd');
});

test('a test copy can never go back in time or take an import, because its kept minutes and an import skip the hiding', function () {
    $source = testCopySource(testCopyServer());
    $copy = testCopyOf($source);
    $source->forceFill(['created_at' => now()->subDays(3)])->save();
    $copy->forceFill(['created_at' => now()->subDays(2)])->save();
    $owner = testCopyOwner($source->team);
    $destination = BackupDestination::factory()->create(['team_id' => $source->team_id]);
    $history = DatabaseHistory::query()->create(['server_id' => $source->server_id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::ON, 'line' => 'line', 'bucket' => HistoryBucket::mark($destination), 'folder' => 'folder', 'segment_bytes' => 16_777_216, 'major' => 17]);
    $history->copies()->forceCreate(['id' => Str::lower((string) Str::ulid()), 'line' => 'line', 'bucket' => $history->bucket, 'folder' => 'folder', 'state' => DatabaseHistoryCopy::DONE, 'major' => 17, 'starts_at' => '000000010000000000000003', 'sizes' => [2048], 'bytes' => 2048, 'data_bytes' => 2048, 'taken_at' => now()->subHour(), 'covers_until' => now()->subMinute()]);
    testCopyTransport();

    $this->actingAs($owner)->get(route('servers.databases.show', [$source->server, $copy]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('history.test_copy', true)->where('history.can_go_back', false)->where('can.import', false));
    $this->get(route('servers.databases.show', [$source->server, $source]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('history.test_copy', false)->where('history.can_go_back', true)->where('can.import', true));

    $this->post(route('servers.databases.back', [$source->server, $copy]), ['moment' => now()->subMinutes(30)->format('Y-m-d\TH:i')])->assertNotFound();
    $this->post(route('servers.databases.import', [$source->server, $copy]), ['data_from' => 'postgresql://reader:secret@db.example.invalid:5432/live', 'name' => 'shop_test'])->assertNotFound();
});

test('a test copy of a kept minute is rebuilt from it, and a minute Coresmith did not keep is refused', function () {
    Queue::fake();
    $source = testCopySource(testCopyServer());
    $source->forceFill(['created_at' => now()->subDays(3)])->save();
    $destination = BackupDestination::factory()->create(['team_id' => $source->team_id]);
    $history = DatabaseHistory::query()->create(['server_id' => $source->server_id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::ON, 'line' => 'line', 'bucket' => HistoryBucket::mark($destination), 'folder' => 'folder', 'segment_bytes' => 16_777_216, 'major' => 17]);
    $kept = $history->copies()->forceCreate(['id' => Str::lower((string) Str::ulid()), 'line' => 'line', 'bucket' => $history->bucket, 'folder' => 'folder', 'state' => DatabaseHistoryCopy::DONE, 'major' => 17, 'starts_at' => '000000010000000000000003', 'sizes' => [2048], 'bytes' => 2048, 'data_bytes' => 2048, 'taken_at' => now()->subDay(), 'covers_until' => now()->subMinute()]);
    $owner = testCopyOwner($source->team);
    testCopyTransport();
    $store = fn(string $moment) => $this->actingAs($owner)->post(route('servers.databases.test-copies.store', [$source->server, $source]), ['from' => 'moment', 'moment' => $moment, 'hides' => [['schema' => null, 'table' => 'users', 'column' => 'email', 'as' => 'email']]]);

    $store('2026-12-10T11:00')->assertSessionHasErrors(['moment' => "Coresmith can't go back to that minute. Pick one it has kept."]);
    $store('2026-12-15T11:00')->assertSessionHas('success', 'Making shop_test, a test copy of shop.');

    $copy = ManagedDatabase::query()->where('name', 'shop_test')->sole();
    expect($copy->branch)->toMatchArray(['from' => 'moment'])->and($copy->restore)->toMatchArray(['back' => true, 'test' => true, 'stamp' => '20261215110000']);
    Queue::assertPushed(GoBackInTime::class, fn(GoBackInTime $job): bool => $job->database->is($copy) && $job->copy === (string) $kept->id && $job->stamp === '20261215110000');
});

test('a copy made now is filled by its own job, so a wait for the engine can put it back on the queue', function () {
    Queue::fake([FillNewDatabase::class]);
    $source = testCopySource(testCopyServer());
    $copy = testCopyOf($source);
    $copy->forceFill(['status' => ManagedDatabase::CREATING, 'restore' => ['state' => 'running', 'copy_of' => 'shop', 'of' => (string) $source->id, 'stamp' => TEST_COPY_STAMP, 'step' => 'queued', 'test' => true]])->save();
    testCopyTransport();

    app()->call([new MakeTestCopy($copy->fresh(), $source, TEST_COPY_STAMP, (string) testCopyOwner($source->team)->id), 'handle']);

    Queue::assertPushed(FillNewDatabase::class, fn(FillNewDatabase $job): bool => $job->database->is($copy) && $job->stamp === TEST_COPY_STAMP && $job->key === null);
    expect($copy->fresh()->restore)->toMatchArray(['copy_of' => 'shop', 'test' => true]);
});

test('only someone who may restore the source and make databases can read its columns, make a copy or refresh one', function () {
    Queue::fake();
    $source = testCopySource(testCopyServer());
    $copy = testCopyOf($source);
    testCopyTransport();
    $member = User::factory()->create(['current_team_id' => $source->team_id]);
    $source->team->members()->attach($member, ['role' => TeamRole::Member->value]);
    $this->actingAs($member->fresh());

    $this->getJson(route('servers.databases.test-copies.columns', [$source->server, $source]))->assertForbidden();
    $this->post(route('servers.databases.test-copies.store', [$source->server, $source]), ['from' => 'newest', 'hides' => []])->assertForbidden();
    $this->post(route('servers.databases.test-copies.refresh', [$source->server, $copy]), ['from' => 'newest', 'name' => 'shop_test'])->assertForbidden();

    Queue::assertNothingPushed();
});

test('a refresh whose hiding fails empties the copy, gives back the stored password and starts the apps again', function () {
    $source = testCopySource(testCopyServer());
    $copy = testCopyOf($source, hides: [['schema' => null, 'table' => 'users', 'column' => 'gone', 'as' => 'text']]);
    $app = Application::factory()->for($source->server)->for($source->team)->create(['name' => 'staging', 'power_state' => PowerState::Active, 'current_release' => '20261215-090000']);
    $owner = testCopyOwner($source->team);
    $copy->forceFill(['restore' => ['state' => 'running', 'stamp' => TEST_COPY_STAMP, 'step' => 'queued', 'copy_of' => 'shop', 'test' => true, 'refresh' => true]])->save();
    $transport = testCopyTransport()->respondTo("-d 'shop_test' -Atq", '');

    app()->call([new RefreshTestCopy($copy->fresh(), 'newest', TEST_COPY_STAMP, [$app->id], (string) $owner->id), 'handle']);

    $copy->refresh();
    $inputs = $transport->inputs();
    $emptied = collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, 'DROP DATABASE'))->keys()->last();
    expect($copy->restore)->toMatchArray(['state' => 'failed', 'error' => "users.gone isn't in shop's data any more, so Coresmith emptied shop_test. Change the hidden columns, then refresh it."])
        ->and(array_keys($copy->restore['steps']))->toContain('starting')
        ->and(collect($inputs)->filter(fn(string $input): bool => str_contains($input, "WITH PASSWORD 'C0pyPassw0rd'"))->keys()->last())->toBeGreaterThan($emptied)
        ->and($app->refresh()->power_state)->toBe(PowerState::Active)
        ->and(Activity::query()->where('description', 'database_test_refreshed')->exists())->toBeFalse();
});

test('the source page lists its test copies and where to make one, and only for those who may', function () {
    $source = testCopySource(testCopyServer());
    $copy = testCopyOf($source, hides: [['schema' => null, 'table' => 'users', 'column' => 'email', 'as' => 'email']]);
    $elsewhere = testCopyOf($source, 'shop_test_2');
    $elsewhere->forceFill(['server_id' => testCopyServer($source->team, 'forge-02')->id])->save();
    testCopyTransport();
    $page = fn(User $user) => $this->actingAs($user)->get(route('servers.databases.show', [$source->server, $source]));

    $page(testCopyOwner($source->team))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('test_copies.role', 'source')
        ->where('test_copies.refusal', null)
        ->where('test_copies.store_href', route('servers.databases.test-copies.store', [$source->server, $source]))
        ->where('test_copies.copies', [
            ['id' => (string) $copy->id, 'name' => 'shop_test', 'href' => route('servers.databases.show', [$source->server, $copy]), 'server' => null, 'hides' => 1, 'when' => 'Made now', 'state' => 'done'],
            ['id' => (string) $elsewhere->id, 'name' => 'shop_test_2', 'href' => route('servers.databases.show', [$elsewhere->fresh()->server, $elsewhere]), 'server' => 'forge-02', 'hides' => 0, 'when' => 'Made now', 'state' => 'done'],
        ]));

    $member = User::factory()->create(['current_team_id' => $source->team_id]);
    $source->team->members()->attach($member, ['role' => TeamRole::Member->value]);
    $page($member->fresh())->assertInertia(fn(AssertableInertia $page) => $page->where('test_copies', null));
});

test('a copy\'s page says what it is a copy of and what it hides, and offers Refresh until the source is gone', function () {
    $source = testCopySource(testCopyServer());
    $copy = testCopyOf($source, hides: [['schema' => null, 'table' => 'users', 'column' => 'email', 'as' => 'email'], ['schema' => 'crm', 'table' => 'leads', 'column' => 'name', 'as' => 'text']]);
    $owner = testCopyOwner($source->team);
    testCopyTransport();
    $page = fn() => $this->actingAs($owner)->get(route('servers.databases.show', [$source->server, $copy]));

    $page()->assertInertia(fn(AssertableInertia $page) => $page
        ->where('test_copies.role', 'copy')
        ->where('test_copies.source', ['name' => 'shop', 'href' => route('servers.databases.show', [$source->server, $source])])
        ->where('test_copies.hides.0.label', 'users.email')
        ->where('test_copies.hides.1.label', 'crm.leads.name')
        ->where('test_copies.refresh_href', route('servers.databases.test-copies.refresh', [$source->server, $copy]))
        ->where('test_copies.columns_href', route('servers.databases.test-copies.columns', [$source->server, $source])));

    $source->delete();
    $page()->assertInertia(fn(AssertableInertia $page) => $page->where('test_copies.source', null)->where('test_copies.source_name', 'shop')->where('test_copies.refresh_href', null));
});

test('the apps of the source never move to a test copy', function () {
    $source = testCopySource(testCopyServer());
    $copy = testCopyOf($source);
    $copy->forceFill(['restore' => ['state' => 'done', 'copy_of' => 'shop', 'of' => (string) $source->id, 'stamp' => TEST_COPY_STAMP, 'test' => true, 'finished_at' => now()->toIso8601String()]])->save();
    $app = Application::factory()->for($source->server)->for($source->team)->create(['name' => 'shop']);
    $source->applications()->attach($app);
    testCopyTransport();

    $this->actingAs(testCopyOwner($source->team))->post(route('servers.databases.take-over', [$source->server, $copy]))->assertSessionHas('error', "shop_test is a test copy, so apps don't switch to it.");

    expect($source->applications()->first()?->pivot->switching_to)->toBeNull();
    $this->get(route('servers.databases.show', [$source->server, $copy]))->assertInertia(fn(AssertableInertia $page) => $page->where('restore.apps', []));
});
