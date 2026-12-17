<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Jobs\ImportDatabase;
use App\Jobs\RestoreDatabase;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Notifications\DatabaseRestoreNotification;
use App\Services\Panel\ActivityFeed;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

const IMPORT_ADDRESS = 'postgres://shop:S3cret@db.example.com/live';

function importFixture(array $attributes = [], TeamRole $role = TeamRole::Owner): array
{
    $team = Team::factory()->create();
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);
    $server = Server::factory()->for($team)->active()->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'name' => 'forge-01', 'ip_address' => '203.0.113.7']);
    $database = ManagedDatabase::factory()->for($team)->for($server)->create(['type' => DatabaseType::Postgresql, 'name' => 'shop', 'db_user' => 'shop_user', 'db_password' => 'S3cretPassw0rd', 'port' => 5432, 'status' => ManagedDatabase::READY, ...$attributes]);

    return [$user->fresh(), $database];
}

function importJobRun(ManagedDatabase $database, User $user, FakeSSHTransport $transport, string $address = IMPORT_ADDRESS): void
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    $database->forceFill(['restore' => ['state' => 'running', 'stamp' => '20261216080000', 'step' => 'queued', 'import' => 'db.example.com']])->save();

    app()->call([new ImportDatabase($database, $address, '20261216080000', ['app-1'], (string) $user->getKey()), 'handle']);
}

afterEach(function () {
    SSHConnectionManager::createTransportUsing(null);
});

test('an import is queued with its address encrypted, and the page says where the data comes from', function () {
    Queue::fake();
    [$user, $database] = importFixture();
    $app = Application::factory()->for($database->team)->for($database->server)->create();

    $this->actingAs($user)->post(route('servers.databases.import', [$database->server, $database]), ['data_from' => ' ' . IMPORT_ADDRESS, 'name' => 'shop', 'stop' => [$app->id]])
        ->assertSessionHas('success', 'Copying the data from db.example.com.');

    Queue::assertPushed(ImportDatabase::class, fn(ImportDatabase $job): bool => $job->database->is($database) && $job->stop === [$app->id] && $job->queue === 'provisioning');

    expect(new ImportDatabase($database, IMPORT_ADDRESS, '20261216080000', [], 'x'))->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and((string) json_encode($database->fresh()->restore))->not->toContain('S3cret');

    $this->actingAs($user)->get(route('servers.databases.show', [$database->server, $database]))
        ->assertInertia(fn($page) => $page->where('restore.state', 'running')->where('restore.import', 'db.example.com')->where('can.import', true));
});

test('an import that cannot work is refused before anything starts', function (array $input, string $field, string $message) {
    Queue::fake();
    [$user, $database] = importFixture();

    $this->actingAs($user)->post(route('servers.databases.import', [$database->server, $database]), ['data_from' => IMPORT_ADDRESS, 'name' => 'shop', ...$input])
        ->assertSessionHasErrors([$field => $message]);

    expect(session()->getOldInput('data_from'))->toBeNull();
    Queue::assertNothingPushed();
})->with([
    'nothing entered' => [['data_from' => ''], 'data_from', 'Enter the address of the other database, or a link to a dump.'],
    'another engine' => [['data_from' => 'mysql://shop:S3cret@db.example.com/live'], 'data_from', 'Start the address with postgres://, or the link to a dump with https://.'],
    'itself' => [['data_from' => 'postgres://shop:S3cret@203.0.113.7/shop'], 'data_from', "That's shop itself. Enter the address of the database to copy from."],
    'not confirmed' => [['name' => 'sho'], 'name', 'Type shop to confirm.'],
]);

test('only someone who may restore a database can import into it, and only where data can go', function (TeamRole $role, array $attributes, int $status) {
    Queue::fake();
    [$user, $database] = importFixture($attributes, $role);

    $this->actingAs($user)->post(route('servers.databases.import', [$database->server, $database]), ['data_from' => IMPORT_ADDRESS, 'name' => 'shop'])->assertStatus($status);

    Queue::assertNothingPushed();
})->with([
    'a deployer' => [TeamRole::Member, [], 403],
    'a database still being made' => [TeamRole::Owner, ['status' => ManagedDatabase::CREATING], 404],
]);

test('an import waits for the one before it', function () {
    Queue::fake();
    [$user, $database] = importFixture(['restore' => ['state' => 'running', 'stamp' => '20261216070000']]);

    $this->actingAs($user)->post(route('servers.databases.import', [$database->server, $database]), ['data_from' => IMPORT_ADDRESS, 'name' => 'shop'])
        ->assertSessionHas('error', "Coresmith is still working on shop. Wait until that's done, then import.");

    Queue::assertNothingPushed();
});

test('the copied data is restored like a backup, with the extensions it needs and a note of those it lost', function () {
    Queue::fake();
    [$user, $database] = importFixture(['extensions' => ['citext']]);

    importJobRun($database, $user, (new FakeSSHTransport)->respondTo('coresmith-import', "@@tables 12\n@@wanted pg_trgm vector\n@@left aws_commons\n@@size 2048\n")->respondTo('mktemp', "/tmp/tmp.ImPoRt1234\n"));

    Queue::assertPushed(RestoreDatabase::class, fn(RestoreDatabase $job): bool => $job->database->is($database) && $job->stamp === '20261216080000' && $job->key === null && $job->size === 2048 && $job->stop === ['app-1'] && $job->added === ['vector']);

    expect($database->fresh()->extensions)->toBe(['citext', 'vector'])
        ->and($database->fresh()->restore)->toMatchArray(['state' => 'running', 'step' => 'bringing', 'import' => 'db.example.com', 'left' => ['aws_commons']]);
});

test('an import that brings nothing leaves the database alone and says why', function (string $output, int $exit, string $reason) {
    Queue::fake();
    Notification::fake();
    [$user, $database] = importFixture();

    importJobRun($database, $user, (new FakeSSHTransport)->respondTo('coresmith-import', $output, $exit)->respondTo('mktemp', "/tmp/tmp.ImPoRt1234\n"));

    Queue::assertNotPushed(RestoreDatabase::class);
    Notification::assertSentTo($user, DatabaseRestoreNotification::class, fn(DatabaseRestoreNotification $mail): bool => $mail->toMail($user)->subject === 'Importing into shop failed');

    $entry = Activity::query()->where('description', 'database_import_failed')->sole();

    expect($database->fresh()->restore)->toMatchArray(['state' => 'failed', 'error' => "Coresmith couldn't copy the data from db.example.com, so nothing changed. {$reason}"])
        ->and($entry->properties['from'])->toBe('db.example.com')
        ->and(json_encode(app(ActivityFeed::class)->forServer($database->server, viewer: $user)))->toContain("Couldn't import data into");
})->with([
    'refused' => ['FATAL: password authentication failed for user "shop"', 1, 'db.example.com refused the user or password.'],
    'no tables' => ["@@tables 0\n@@wanted\n@@left\n@@size 20\n", 0, 'It has no tables.'],
]);

test('when the import is in, its email and its history say where the data came from', function () {
    Notification::fake();
    [$user, $database] = importFixture();
    $database->forceFill(['restore' => ['state' => 'running', 'stamp' => '20261216080000', 'step' => 'bringing', 'steps' => ['bringing' => 'running'], 'import' => 'db.example.com', 'left' => []]])->save();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo('mktemp', "/tmp/tmp.ReStOrE123\n")->respondTo('stat -c %s', "2048\n"));

    app()->call([new RestoreDatabase($database, '20261216080000', null, 2048, [], (string) $user->getKey()), 'handle']);

    expect($database->fresh()->restore['error'])->toBeNull();
    expect($database->fresh()->restore)->toMatchArray(['state' => 'done', 'import' => 'db.example.com', 'steps' => ['bringing' => 'done', 'backing_up' => 'done', 'copying' => 'done', 'restoring' => 'done']])
        ->and(Activity::query()->where('description', 'database_imported')->sole()->properties['from'])->toBe('db.example.com');

    Notification::assertSentTo($user, DatabaseRestoreNotification::class, function (DatabaseRestoreNotification $mail) use ($user): bool {
        $message = $mail->toMail($user);
        $html = html_entity_decode((string) $message->render(), ENT_QUOTES);

        return $message->subject === "Imported db.example.com's data into shop"
            && str_contains($html, 'shop on forge-01 now holds the data from db.example.com.')
            && str_contains($html, 'Copy the data')
            && !str_contains($html, 'Get the backup');
    });
});
