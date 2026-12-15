<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Models\BackupDestination;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Notifications\BackupsFailedNotification;
use App\Notifications\BackupsWorkingNotification;
use App\Services\Panel\FleetSnapshot;
use App\Services\Teams\TeamAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 03:10:00'));
    Notification::fake();
    backupWatchLooking();
});

function backupWatchLooking(int $hours = 72): void
{
    Cache::forever('backups:looked-at', now()->getTimestamp());
    Cache::forever('backups:watching-since', now()->subHours($hours)->getTimestamp());
}

function backupWatchOwner(Team $team, TeamRole $role = TeamRole::Owner, array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    $team->members()->attach($user, ['role' => $role->value]);

    return $user->fresh();
}

function backupWatchDatabase(Team $team, Server $server, string $name, array $attributes = []): ManagedDatabase
{
    return ManagedDatabase::factory()->for($team)->for($server)->create(['name' => $name, 'type' => 'postgresql', 'status' => ManagedDatabase::READY, 'created_at' => now()->subMonth(), 'last_backup_at' => now()->subMinutes(39), ...$attributes]);
}

function backupWatchLook(): void
{
    test()->artisan('coresmith:watch-backups')->assertSuccessful();
}

test('databases that failed tonight come in one email, and another says when they work again', function () {
    $team = Team::factory()->create(['name' => 'Northwind']);
    $owner = backupWatchOwner($team);
    $server = Server::factory()->for($team)->active()->create(['name' => 'web-1']);
    $shop = backupWatchDatabase($team, $server, 'shop', ['last_backup_error' => 'The last backup of shop failed: disk quota exceeded', 'last_backup_at' => CarbonImmutable::parse('2026-12-15 02:31:00')]);
    $blog = backupWatchDatabase($team, $server, 'blog', ['last_backup_error' => 'The last backup of blog failed: disk quota exceeded', 'last_backup_at' => null]);
    backupWatchDatabase($team, $server, 'fine');

    backupWatchLook();
    backupWatchLook();

    Notification::assertSentToTimes($owner, BackupsFailedNotification::class, 1);
    Notification::assertSentTo($owner, BackupsFailedNotification::class, function (BackupsFailedNotification $notification) use ($owner): bool {
        $mail = $notification->toMail($owner);

        expect($mail->subject)->toBe("2 databases weren't backed up")
            ->and(array_column($mail->viewData['facts'], 'value', 'label'))->toBe(['blog on web-1' => 'No backup yet', 'shop on web-1' => 'Last good backup Dec 15, 02:31 UTC']);

        return true;
    });

    $blog->forceFill(['last_backup_error' => null, 'last_backup_at' => now()])->save();
    backupWatchLook();

    Notification::assertSentTo($owner, BackupsWorkingNotification::class, fn(BackupsWorkingNotification $notification): bool => $notification->toMail($owner)->subject === 'blog is backed up again');
    expect($blog->fresh()->backup_trouble_since)->toBeNull()
        ->and($shop->fresh()->backup_trouble_since)->not->toBeNull();
});

test('one database gets its own subject, its reason and a link to its page', function () {
    $team = Team::factory()->create(['name' => 'Northwind']);
    $owner = backupWatchOwner($team);
    $server = Server::factory()->for($team)->active()->create(['name' => 'web-1']);
    $database = backupWatchDatabase($team, $server, 'shop', ['last_backup_error' => 'The last backup of shop failed: disk quota exceeded', 'last_backup_at' => CarbonImmutable::parse('2026-12-15 02:31:00')]);

    backupWatchLook();

    Notification::assertSentTo($owner, BackupsFailedNotification::class, function (BackupsFailedNotification $notification) use ($owner, $database): bool {
        $mail = $notification->toMail($owner);

        expect($mail->subject)->toBe("shop wasn't backed up")
            ->and($mail->introLines[0])->toBe('The last backup of shop failed: disk quota exceeded')
            ->and($mail->viewData['facts'][0]['value'])->toBe('Dec 15, 02:31 UTC')
            ->and($mail->actionText)->toBe('Open shop')
            ->and($mail->actionUrl)->toEndWith("/servers/{$database->server->handle}/databases/shop");

        return true;
    });
});

test('a copy that never reached S3 counts while the team sends backups there', function () {
    $team = Team::factory()->create();
    $owner = backupWatchOwner($team);
    $database = backupWatchDatabase($team, Server::factory()->for($team)->active()->create(), 'shop', ['last_offsite_error' => 'The bucket refused the upload: 403.']);

    backupWatchLook();
    Notification::assertNothingSent();

    BackupDestination::factory()->for($team)->create();
    backupWatchLook();

    Notification::assertSentTo($owner, BackupsFailedNotification::class, fn(BackupsFailedNotification $notification): bool => $notification->databases[0]['problem'] === 'The bucket refused the upload: 403.');
    expect($database->fresh()->backupsInTrouble())->toBeTrue();
});

test('a backup that never came is noticed, but not when Coresmith itself was away', function () {
    $team = Team::factory()->create();
    $owner = backupWatchOwner($team);
    $database = backupWatchDatabase($team, Server::factory()->for($team)->active()->create(['name' => 'web-1']), 'shop', ['last_backup_at' => CarbonImmutable::parse('2026-12-14 02:31:00')]);
    Cache::forget('backups:looked-at');

    backupWatchLook();
    Notification::assertNothingSent();

    backupWatchLooking();
    backupWatchLook();

    Notification::assertSentTo($owner, BackupsFailedNotification::class, fn(BackupsFailedNotification $notification): bool => $notification->databases[0]['problem'] === 'The last backup of shop is from Dec 14, 02:31, and there should be a newer one. Check that web-1 is online, then back up now.');

    $page = $this->actingAs($owner)->get(route('servers.databases.show', [$database->server, $database]))->viewData('page')['props'];

    expect($page['schedule']['error'])->toStartWith('The last backup of shop is from Dec 14, 02:31')
        ->and($page['database']['backups_failing'])->toBeTrue();
});

test('an hourly team hears sooner than a nightly one', function (string $frequency, bool $hears) {
    $team = Team::factory()->create();
    backupWatchOwner($team);
    BackupDestination::factory()->for($team)->create(['frequency' => $frequency]);
    backupWatchDatabase($team, Server::factory()->for($team)->active()->create(), 'shop', ['last_backup_at' => now()->subHours(5)]);

    backupWatchLook();

    $hears ? Notification::assertSentTimes(BackupsFailedNotification::class, 1) : Notification::assertNothingSent();
})->with([
    'hourly' => [BackupDestination::HOURLY, true],
    'nightly' => [BackupDestination::DAILY, false],
]);

test('nobody hears about what is not backed up on a schedule', function () {
    $team = Team::factory()->create();
    backupWatchOwner($team);
    $server = Server::factory()->for($team)->active()->create();
    $failed = ['last_backup_error' => 'It stopped.'];
    backupWatchDatabase($team, $server, 'cache', ['type' => 'redis', ...$failed]);
    backupWatchDatabase($team, $server, 'half', ['status' => ManagedDatabase::FAILED, ...$failed]);
    backupWatchDatabase($team, $server, 'busy', ['restore' => ['state' => 'running'], ...$failed]);
    $gone = Server::factory()->for($team)->active()->create();
    backupWatchDatabase($team, $gone, 'detached', $failed);
    $gone->delete();

    backupWatchLook();

    Notification::assertNothingSent();
});

test('each person hears only about the databases they can see, and only if they want server problems', function () {
    $team = Team::factory()->create();
    $owner = backupWatchOwner($team);
    $quiet = backupWatchOwner($team, attributes: ['notification_preferences' => ['server_alerts' => false]]);
    $narrow = backupWatchOwner($team, TeamRole::Member);
    $team->members()->updateExistingPivot($narrow->id, ['sees_everything' => false]);
    $seen = Server::factory()->for($team)->active()->create();
    app(TeamAccess::class)->grant($team, $narrow, $seen);
    backupWatchDatabase($team, $seen, 'theirs', ['last_backup_error' => 'It stopped.']);
    backupWatchDatabase($team, Server::factory()->for($team)->active()->create(), 'hidden', ['last_backup_error' => 'It stopped.']);

    backupWatchLook();

    Notification::assertSentTo($owner, BackupsFailedNotification::class, fn(BackupsFailedNotification $notification): bool => count($notification->databases) === 2);
    Notification::assertSentTo($narrow, BackupsFailedNotification::class, fn(BackupsFailedNotification $notification): bool => array_column($notification->databases, 'name') === ['theirs']);
    Notification::assertNotSentTo($quiet, BackupsFailedNotification::class);
});

test('a long list is cut short and says how many more there are', function () {
    $owner = User::factory()->create();
    $team = Team::factory()->create();
    $databases = array_map(fn(int $n): array => ['id' => '', 'name' => "db_{$n}", 'server' => 'web-1', 'last' => null, 'problem' => 'It stopped.'], range(1, 13));

    $failed = (new BackupsFailedNotification($team, $databases))->toMail($owner);
    $working = (new BackupsWorkingNotification($team, array_map(fn(array $each): array => [...$each, 'last' => 'Dec 16, 02:31 UTC'], $databases)))->toMail($owner);

    expect($failed->viewData['facts'])->toHaveCount(10)
        ->and($failed->introLines)->toContain('And 3 more.')
        ->and($working->subject)->toBe('13 databases are backed up again')
        ->and($working->introLines)->toContain('And 3 more.')
        ->and($failed->actionText)->toBe('Open Coresmith');
});

test('it needs attention until a backup works again', function () {
    Queue::fake();
    $team = Team::factory()->create();
    $owner = backupWatchOwner($team);
    $server = Server::factory()->for($team)->active()->create();
    $database = backupWatchDatabase($team, $server, 'shop', ['last_backup_error' => 'It stopped.']);
    $attention = fn(): array => collect((new FleetSnapshot($team->fresh(), $owner))->attention())->where('subject', 'shop')->values()->all();
    $row = fn(): bool => $this->actingAs($owner)->get(route('servers.databases.index', $server))->viewData('page')['props']['databases'][0]['backups_failing'];

    expect($attention())->toBe([])
        ->and($row())->toBeFalse();

    backupWatchLook();

    expect($attention()[0])->toMatchArray(['severity' => 'warning', 'summary' => 'not backed up'])
        ->and($row())->toBeTrue();

    $this->travel(5)->minutes();
    $database->refresh()->forceFill(['last_backup_error' => null, 'last_backup_at' => now()])->save();

    expect($attention())->toBe([])
        ->and($row())->toBeFalse();
});
