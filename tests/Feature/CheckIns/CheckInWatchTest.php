<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Events\FleetChanged;
use App\Models\CheckIn;
use App\Models\Team;
use App\Models\User;
use App\Notifications\CheckInCallingAgainNotification;
use App\Notifications\CheckInQuietNotification;
use App\Services\CheckIns\CheckInWatch;
use App\Services\Panel\FleetSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

/**
 * @return array{team: Team, owner: User, developer: User}
 */
function checkInTeam(): array
{
    $team = Team::factory()->create();
    $owner = User::factory()->create();
    $developer = User::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value, 'sees_everything' => true]);
    $team->members()->attach($developer, ['role' => TeamRole::Developer->value, 'sees_everything' => false]);

    return ['team' => $team, 'owner' => $owner->fresh(), 'developer' => $developer->fresh()];
}

function checkInLook(int $minutes = 1): void
{
    for ($minute = 0; $minute < $minutes; $minute++) {
        test()->travel(1)->minutes();
        checkInAsRedisKeepsIt();
        test()->artisan('coresmith:watch-check-ins')->assertSuccessful();
    }
}

function checkInAsRedisKeepsIt(): void
{
    foreach (['check-ins:looked-at', 'check-ins:watching-since'] as $key) {
        Cache::forever($key, (string) Cache::get($key));
    }
}

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00:00'));
    $this->artisan('coresmith:watch-check-ins');
});

test('a call is answered without a session, and an unknown link says what to do', function (string $method) {
    ['team' => $team] = checkInTeam();
    $checkIn = CheckIn::factory()->for($team)->create();

    $this->call($method, '/api/check-in/' . $checkIn->token)->assertOk()->assertCookieMissing(config('session.cookie'));
    expect($checkIn->fresh()->last_at?->toIso8601String())->toBe('2026-12-16T10:00:00+00:00');

    $this->get('/api/check-in/' . str_repeat('a', 40))->assertNotFound()->assertSee('No check-in uses this link.');
})->with(['GET', 'HEAD', 'POST']);

test('calls that stop send one email, and the next call sends one more', function () {
    ['team' => $team, 'owner' => $owner, 'developer' => $developer] = checkInTeam();
    $checkIn = CheckIn::factory()->for($team)->create(['name' => 'pi', 'created_by' => $developer->id, 'last_at' => now(), 'quiet_after_minutes' => 5]);

    checkInLook(4);
    Notification::assertNothingSent();

    checkInLook(3);
    Notification::assertSentTimes(CheckInQuietNotification::class, 2);
    Notification::assertSentTo([$owner, $developer], CheckInQuietNotification::class);
    expect($checkIn->fresh()->quiet_since)->not->toBeNull();

    $this->get('/api/check-in/' . $checkIn->token)->assertOk();
    $this->get('/api/check-in/' . $checkIn->token)->assertOk();

    Notification::assertSentTimes(CheckInCallingAgainNotification::class, 2);
    expect($checkIn->fresh()->quiet_since)->toBeNull();
});

test('one that went quiet needs attention for the people who can see it, until it calls again', function () {
    ['team' => $team, 'owner' => $owner, 'developer' => $developer] = checkInTeam();
    $checkIn = CheckIn::factory()->for($team)->create(['name' => 'pi', 'created_by' => $owner->id, 'last_at' => now(), 'quiet_after_minutes' => 5]);
    $attention = fn(?User $viewer = null): array => (new FleetSnapshot($team, $viewer))->attention();
    Event::fake([FleetChanged::class]);

    expect($attention())->toBe([]);
    checkInLook(6);

    expect($attention($owner))->toBe([['severity' => 'critical', 'subject' => 'pi', 'summary' => 'gone quiet', 'href' => route('settings.notifications') . '#check-ins']])
        ->and($attention())->toHaveCount(1)
        ->and($attention($developer))->toBe([]);
    Event::assertDispatchedTimes(FleetChanged::class, 1);

    $this->get('/api/check-in/' . $checkIn->token)->assertOk();

    expect($attention($owner))->toBe([]);
    Event::assertDispatchedTimes(FleetChanged::class, 2);

    $checkIn->fresh()->forceFill(['paused' => true, 'quiet_since' => now()])->save();
    expect($attention($owner))->toBe([]);
});

test('a daily job may run a little late without a word, and a missed one is told', function (int $waits, int $silent, int $told) {
    ['team' => $team] = checkInTeam();
    CheckIn::factory()->for($team)->create(['last_at' => now(), 'quiet_after_minutes' => $waits]);
    $look = function (int $minutes): void {
        $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00:00')->addMinutes($minutes));
        Cache::forever('check-ins:looked-at', (string) now()->subMinute()->getTimestamp());
        $this->artisan('coresmith:watch-check-ins');
    };

    $look($silent);
    Notification::assertNothingSent();

    $look($told);
    Notification::assertSentTimes(CheckInQuietNotification::class, 1);
})->with([
    'an hour' => [60, 69, 70],
    'a day' => [1440, 1559, 1560],
    'a week' => [10080, 10319, 10320],
    'five minutes' => [5, 4, 5],
]);

test('a call that lands while the watch marks its link still ends the quiet', function () {
    ['team' => $team] = checkInTeam();
    $checkIn = CheckIn::factory()->for($team)->create(['last_at' => now()->subMinutes(6)]);
    CheckIn::query()->whereKey($checkIn->id)->update(['quiet_since' => now()]);

    app(CheckInWatch::class)->heard($checkIn);

    expect($checkIn->fresh()->quiet_since)->toBeNull();
    Notification::assertSentTimes(CheckInCallingAgainNotification::class, 1);
});

test('only the person who added it is emailed when they chose that', function () {
    ['team' => $team, 'owner' => $owner, 'developer' => $developer] = checkInTeam();
    CheckIn::factory()->for($team)->create(['created_by' => $developer->id, 'only_creator' => true, 'last_at' => now()]);

    checkInLook(6);

    Notification::assertSentTo($developer, CheckInQuietNotification::class);
    Notification::assertNotSentTo($owner, CheckInQuietNotification::class);
});

test('when that person has left the team, the people who can see it are told instead', function () {
    ['team' => $team, 'owner' => $owner, 'developer' => $developer] = checkInTeam();
    CheckIn::factory()->for($team)->create(['created_by' => $developer->id, 'only_creator' => true, 'last_at' => now()]);
    $team->members()->detach($developer);

    checkInLook(6);

    Notification::assertSentTo($owner, CheckInQuietNotification::class);
    Notification::assertNotSentTo($developer, CheckInQuietNotification::class);
});

test('one that was never called, or is paused, sends nothing', function () {
    ['team' => $team] = checkInTeam();
    CheckIn::factory()->for($team)->create();
    CheckIn::factory()->for($team)->create(['paused' => true, 'last_at' => now()]);

    checkInLook(10);

    Notification::assertNothingSent();
});

test('after Coresmith itself was down, the wait starts again instead of sending false alarms', function () {
    ['team' => $team] = checkInTeam();
    $checkIn = CheckIn::factory()->for($team)->create(['last_at' => now(), 'quiet_after_minutes' => 5]);

    $this->travel(30)->minutes();
    checkInLook(4);
    Notification::assertNothingSent();

    checkInLook(3);
    Notification::assertSentTimes(CheckInQuietNotification::class, 1);
});
