<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Http\Controllers\Settings\CheckInController;
use App\Models\CheckIn;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;

/**
 * @return array{team: Team, owner: User, developer: User, deployer: User}
 */
function checkInSettingsTeam(): array
{
    $team = Team::factory()->create();
    $people = collect(['owner' => TeamRole::Owner, 'developer' => TeamRole::Developer, 'deployer' => TeamRole::Member])->map(function (TeamRole $role) use ($team): User {
        $user = User::factory()->create();
        $team->members()->attach($user, ['role' => $role->value, 'sees_everything' => $role === TeamRole::Owner]);

        return $user->fresh();
    });

    return ['team' => $team, ...$people->all()];
}

function checkInForm(array $values = []): array
{
    return ['name' => 'raspberry-pi', 'quiet_after_minutes' => 5, 'only_creator' => true, ...$values];
}

test('adding one opens its link, which works on the address Coresmith is reached at', function () {
    ['developer' => $developer] = checkInSettingsTeam();

    $this->actingAs($developer)->followingRedirects()->from(route('settings.notifications'))->post(route('settings.check-ins.store'), checkInForm())
        ->assertInertia(function (AssertableInertia $page): void {
            $checkIn = CheckIn::query()->sole();

            $page->where('check_ins.opened', $checkIn->id)
                ->where('check_ins.rows.0.link', rtrim((string) config('app.url'), '/') . '/api/check-in/' . $checkIn->token)
                ->where('check_ins.rows.0.state.label', 'Waiting for the first call');
        });

    expect(CheckIn::query()->sole())->created_by->toBe($developer->id)->only_creator->toBeTrue()
        ->and(Activity::query()->where('description', 'check_in_added')->sole()->properties['check_in'])->toBe('raspberry-pi');
});

test('each person sees their own, and an owner sees every one', function () {
    ['team' => $team, 'owner' => $owner, 'developer' => $developer, 'deployer' => $deployer] = checkInSettingsTeam();
    CheckIn::factory()->for($team)->create(['name' => 'nas', 'created_by' => $owner->id]);
    $pi = CheckIn::factory()->for($team)->create(['name' => 'pi', 'created_by' => $developer->id]);
    $names = fn(User $user): array => $this->actingAs($user)->get(route('settings.notifications'))->viewData('page')['props']['check_ins']['rows'];

    expect(array_column($names($owner), 'name'))->toBe(['nas', 'pi'])
        ->and(array_column($names($developer), 'name'))->toBe(['pi'])
        ->and($names($deployer))->toBe([]);

    $this->actingAs($deployer)->post(route('settings.check-ins.store'), checkInForm())->assertForbidden();
    $this->actingAs($deployer)->delete(route('settings.check-ins.destroy', $pi))->assertNotFound();
});

test("another team's check-in is not found", function () {
    ['owner' => $owner] = checkInSettingsTeam();
    $other = CheckIn::factory()->create();

    $this->actingAs($owner)->delete(route('settings.check-ins.destroy', $other))->assertNotFound();
    expect($other->fresh())->not->toBeNull();
});

test('changing, pausing, replacing the link and deleting', function () {
    ['team' => $team, 'owner' => $owner] = checkInSettingsTeam();
    $checkIn = CheckIn::factory()->for($team)->create(['created_by' => $owner->id, 'last_at' => now()]);
    $old = $checkIn->token;
    $this->actingAs($owner);

    $this->put(route('settings.check-ins.update', $checkIn), checkInForm(['name' => 'nas', 'quiet_after_minutes' => 60, 'only_creator' => false]))->assertSessionHas('success', 'Saved.');
    expect($checkIn->fresh())->name->toBe('nas')->quiet_after_minutes->toBe(60)->only_creator->toBeFalse();

    $this->put(route('settings.check-ins.pause', $checkIn), ['paused' => true])->assertSessionHas('success', 'Paused. No emails about nas until you resume it.');
    $this->put(route('settings.check-ins.pause', $checkIn), ['paused' => false])->assertSessionHas('success', 'Resumed. It counts from the next call.');
    expect($checkIn->fresh())->paused->toBeFalse()->last_at->toBeNull();

    $this->post(route('settings.check-ins.renew', $checkIn))->assertSessionHas('checkIn', $checkIn->id);
    $this->get('/api/check-in/' . $old)->assertNotFound();
    $this->get('/api/check-in/' . $checkIn->fresh()->token)->assertOk();

    $this->delete(route('settings.check-ins.destroy', $checkIn))->assertSessionHas('success', 'Deleted nas. Its link no longer works.');
    expect(CheckIn::query()->count())->toBe(0);
});

test('a team can have fifty', function () {
    ['team' => $team, 'owner' => $owner] = checkInSettingsTeam();
    CheckIn::factory()->for($team)->count(CheckInController::MOST)->create();

    $this->actingAs($owner)->post(route('settings.check-ins.store'), checkInForm())->assertSessionHasErrors(['name' => 'This team has 50 check-in links, the most it can have. Delete one first.']);
});

test('Fleet lists the quiet ones first', function () {
    ['team' => $team, 'owner' => $owner] = checkInSettingsTeam();
    CheckIn::factory()->for($team)->create(['name' => 'alpha', 'last_at' => now()]);
    CheckIn::factory()->for($team)->create(['name' => 'zulu', 'last_at' => now()->subHour(), 'quiet_since' => now()]);

    $this->actingAs($owner)->get(route('dashboard'))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('check_ins.rows.0.name', 'zulu')
        ->where('check_ins.rows.0.state.label', 'Gone quiet')
        ->where('check_ins.rows.1.state.label', 'Calling')
        ->where('check_ins.more', 0));
});

test('a page past the last shows the last one, and a new link opens on the page it lands on', function () {
    ['team' => $team, 'owner' => $owner] = checkInSettingsTeam();

    foreach (range(1, 10) as $number) {
        CheckIn::factory()->for($team)->create(['name' => sprintf('pi-%02d', $number), 'created_by' => $owner->id]);
    }

    $card = fn(array $query = []): array => $this->actingAs($owner)->get(route('settings.notifications', $query))->viewData('page')['props']['check_ins'];

    expect($card(['check_ins_page' => 9])['rows'])->toHaveCount(10);

    $this->actingAs($owner)->followingRedirects()->from(route('settings.notifications'))->post(route('settings.check-ins.store'), checkInForm(['name' => 'zz-nas']))
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->where('check_ins.rows', fn($rows) => collect($rows)->pluck('name')->all() === ['zz-nas'])
            ->where('check_ins.opened', CheckIn::query()->where('name', 'zz-nas')->value('id')));
});

test('the check-ins list loads the team once for one check-in or five', function () {
    $lookups = function (int $checkIns): int {
        ['team' => $team, 'owner' => $owner] = checkInSettingsTeam();
        CheckIn::factory()->for($team)->count($checkIns)->create(['created_by' => $owner->id]);

        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($owner)->get(route('settings.notifications'))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page->has('check_ins.rows', $checkIns));
        DB::disableQueryLog();

        return collect(DB::getQueryLog())->filter(fn(array $query): bool => preg_match('/from ["`]teams["`] where ["`]teams["`]\.["`]id["`] = /', $query['query']) === 1)->count();
    };
    $lookups(1);

    expect($lookups(5))->toBe($lookups(1));
});
