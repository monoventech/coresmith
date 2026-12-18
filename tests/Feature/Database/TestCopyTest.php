<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\Plan;
use App\Enums\PlanFeature;
use App\Enums\TeamRole;
use App\Jobs\FillNewDatabase;
use App\Jobs\MakeTestCopy;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Notifications\DatabaseRestoreNotification;
use App\Services\Billing\PlanChangeGuard;
use App\Services\Database\DataColumn;
use App\Services\Database\DataTable;
use App\Services\Database\TestCopies\TestCopies;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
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

    $store($other)->assertSessionHasErrors(['from' => 'A backup made now reaches another server through your bucket, and this team has none. Make the copy on forge-01, or connect a bucket in Settings first.']);
    $store(null)->assertSessionHas('success');

    Queue::assertPushed(MakeTestCopy::class, fn(MakeTestCopy $job): bool => $job->source->is($source) && $job->copy->name === 'shop_test' && strlen($job->stamp) === 14);
});

test('a source with no backup, a Starter team, or one with no tables to copy is refused before anything is made', function () {
    Queue::fake();
    $source = testCopySource(testCopyServer());
    $owner = testCopyOwner($source->team);
    $store = fn(ManagedDatabase $database, ?User $as = null) => $this->actingAs($as ?? $owner)->post(route('servers.databases.test-copies.store', [$database->server, $database]), ['from' => 'newest', 'hides' => []]);

    testCopyTransport('');
    $store($source)->assertSessionHasErrors(['from' => 'shop has no finished backup yet. Choose A backup made now.']);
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
    Notification::assertSentTo($source->team->members()->first(), DatabaseRestoreNotification::class, fn(DatabaseRestoreNotification $notification): bool => $notification->succeeded && array_keys($notification->steps) === ['copying', 'restoring', 'hiding']);
});

test('when hiding fails, the copy is emptied before anyone gets in, and the page says what to change', function (string $facts, array $done, string $error) {
    $source = testCopySource(testCopyServer());
    $copy = testCopyOf($source, hides: [['schema' => null, 'table' => 'users', 'column' => 'email', 'as' => 'empty']]);
    $copy->forceFill(['status' => ManagedDatabase::CREATING, 'restore' => ['state' => 'running', 'copy_of' => 'shop', 'stamp' => TEST_COPY_STAMP, 'step' => 'queued', 'test' => true]])->save();
    $transport = testCopyTransport()->respondToSequence("-d 'shop_test' -Atq", [[$facts], $done]);

    app()->call([new FillNewDatabase($copy->fresh(), $source, TEST_COPY_STAMP, null, 2048, (string) testCopyOwner($source->team)->id), 'handle']);

    $copy->refresh();
    $commands = $transport->commands();
    $emptied = collect($commands)->keys()->filter(fn(int $at): bool => str_contains($commands[$at], 'DROP DATABASE'))->last();
    $opened = collect($transport->inputs())->filter(fn(string $input): bool => str_contains($input, "WITH PASSWORD '{$copy->db_password}'"))->keys()->last();

    expect($copy->restore)->toMatchArray(['state' => 'failed', 'error' => $error])
        ->and($emptied)->toBeInt()->and($opened)->toBeGreaterThan($emptied);
})->with([
    'a column that is gone' => ['', [''], "users.email isn't in the data any more, so Coresmith emptied shop_test. Change the hidden columns, then refresh it."],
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

    $source = testCopySource(testCopyServer());
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->refuseConnections());
    $this->actingAs(testCopyOwner($source->team))->getJson(route('servers.databases.test-copies.columns', [$source->server, $source]))
        ->assertOk()->assertJson(['error' => "Coresmith couldn't read shop's columns, because forge-01 didn't answer. Try again once it does, or use Restore as a new database for a plain copy."]);
});
