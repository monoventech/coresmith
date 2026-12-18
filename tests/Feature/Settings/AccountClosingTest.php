<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Jobs\SyncAuthorizedKeys;
use App\Jobs\SyncStripeCustomerEmail;
use App\Models\GitHubApp;
use App\Models\Server;
use App\Models\SourceProvider;
use App\Models\Team;
use App\Models\User;
use App\Services\Git\GitHub\GitHubApps;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

function accountClosingTeam(User $owner, array $attributes = []): Team
{
    $team = Team::factory()->create(['name' => 'Monoven', 'owner_id' => $owner->id, ...$attributes]);
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value, 'created_at' => now()->subYears(2)]);

    return $team;
}

function accountClosingJoin(Team $team, TeamRole $role, string $joined): User
{
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value, 'created_at' => now()->modify($joined), 'updated_at' => now()]);

    return $user;
}

function accountClosingAsk(User $user): TestResponse
{
    return test()->actingAs($user)
        ->from(route('settings.general'))
        ->delete(route('profile.destroy'), ['password' => 'password']);
}

test('the last owner of a team with other members is told what to do first', function (string $edition, string $refusal) {
    config(['coresmith.edition' => $edition]);
    $owner = User::factory()->create();
    $team = accountClosingTeam($owner);
    accountClosingJoin($team, TeamRole::Admin, '-1 year');

    accountClosingAsk($owner)
        ->assertRedirect(route('settings.general'))
        ->assertSessionHasErrors(['password' => $refusal]);

    expect(User::find($owner->id))->not->toBeNull();
    $this->assertAuthenticatedAs($owner);
})->with([
    'on cloud' => ['cloud', 'Make someone else an owner of Monoven first, remove the other members, or delete the team.'],
    'on a self-hosted panel' => ['self-hosted', 'Make someone else an owner of Monoven first.'],
]);

test('a cloud owner alone on their team is told to delete it first', function () {
    config(['coresmith.edition' => 'cloud']);
    $owner = User::factory()->create();
    accountClosingTeam($owner);

    accountClosingAsk($owner)->assertSessionHasErrors(['password' => 'Delete Monoven from Settings, General first, then close your account.']);

    expect(User::find($owner->id))->not->toBeNull();
});

test('the only person on a self-hosted panel keeps their account, so the panel is never left with nobody to manage it', function () {
    config(['coresmith.edition' => 'self-hosted']);
    $owner = User::factory()->create();
    accountClosingTeam($owner);

    accountClosingAsk($owner)->assertSessionHasErrors(['password' => 'Make someone else an owner of Monoven first.']);

    expect(User::find($owner->id))->not->toBeNull();
});

test('an owner closes their account while another owner remains, and the team passes to the longest-standing one', function (string $edition) {
    config(['coresmith.edition' => $edition]);
    Queue::fake();
    $owner = User::factory()->create();
    $team = accountClosingTeam($owner);
    accountClosingJoin($team, TeamRole::Owner, '-1 month');
    $first = accountClosingJoin($team, TeamRole::Owner, '-1 year');
    accountClosingJoin($team, TeamRole::Admin, '-18 months');

    accountClosingAsk($owner)->assertRedirect('/');

    expect(User::find($owner->id))->toBeNull()
        ->and($team->fresh()->owner_id)->toBe($first->id)
        ->and($team->fresh()->owners()->pluck('users.id')->all())->not->toContain($owner->id);
    $this->assertGuest();
})->with(['cloud', 'self-hosted']);

test('on cloud the stripe customer follows the new owner', function () {
    config(['coresmith.edition' => 'cloud']);
    Queue::fake();
    $owner = User::factory()->create();
    $team = accountClosingTeam($owner, ['stripe_id' => 'cus_monoven']);
    $next = accountClosingJoin($team, TeamRole::Owner, '-1 year');

    accountClosingAsk($owner)->assertRedirect('/');

    Queue::assertPushed(SyncStripeCustomerEmail::class, fn(SyncStripeCustomerEmail $job): bool => $job->team->is($team) && $job->team->owner_id === $next->id);
});

test('a team with no stripe customer, or a self-hosted panel, has nobody to tell', function (string $edition, ?string $customer) {
    config(['coresmith.edition' => $edition]);
    Queue::fake();
    $owner = User::factory()->create();
    $team = accountClosingTeam($owner, ['stripe_id' => $customer]);
    accountClosingJoin($team, TeamRole::Owner, '-1 year');

    accountClosingAsk($owner)->assertRedirect('/');

    Queue::assertNotPushed(SyncStripeCustomerEmail::class);
})->with([
    'no customer on cloud' => ['cloud', null],
    'a self-hosted panel' => ['self-hosted', 'cus_leftover'],
]);

test('a co-owner closes their account and the recorded owner stays', function () {
    $founder = User::factory()->create();
    $team = accountClosingTeam($founder);
    $partner = accountClosingJoin($team, TeamRole::Owner, '-1 year');

    accountClosingAsk($partner)->assertRedirect('/');

    expect(User::find($partner->id))->toBeNull()
        ->and($team->fresh()->owner_id)->toBe($founder->id);
});

test('a founder who was made an admin passes the recorded ownership to an owner', function () {
    $founder = User::factory()->create();
    $team = accountClosingTeam($founder);
    $owner = accountClosingJoin($team, TeamRole::Owner, '-1 year');
    $team->members()->updateExistingPivot($founder->id, ['role' => TeamRole::Admin->value]);

    accountClosingAsk($founder)->assertRedirect('/');

    expect($team->fresh()->owner_id)->toBe($owner->id);
});

test('the last owner of a team whose founder is now an admin is told what to do first', function () {
    config(['coresmith.edition' => 'cloud']);
    $founder = User::factory()->create();
    $team = accountClosingTeam($founder);
    $owner = accountClosingJoin($team, TeamRole::Owner, '-1 year');
    $team->members()->updateExistingPivot($founder->id, ['role' => TeamRole::Admin->value]);

    accountClosingAsk($owner)->assertSessionHasErrors(['password' => 'Make someone else an owner of Monoven first, remove the other members, or delete the team.']);
});

test('settings say what has to happen before the account can close', function (string $edition, bool $alone, ?string $refusal, bool $hidden) {
    config(['coresmith.edition' => $edition]);
    $owner = User::factory()->create();
    $team = accountClosingTeam($owner);
    $owner->forceFill(['current_team_id' => $team->id])->save();

    if (!$alone) {
        accountClosingJoin($team, TeamRole::Owner, '-1 year');
    }

    $this->actingAs($owner)
        ->get(route('settings.general'))
        ->assertInertia(fn($page) => $page->where('account', ['refusal' => $refusal, 'hidden' => $hidden]));
})->with([
    'alone on cloud' => ['cloud', true, 'Delete Monoven from Settings, General first, then close your account.', false],
    'another owner on cloud' => ['cloud', false, null, false],
    'alone on a self-hosted panel' => ['self-hosted', true, 'Make someone else an owner of Monoven first.', true],
    'another owner on a self-hosted panel' => ['self-hosted', false, null, false],
]);

test('on a self-hosted panel, closing stays in sight with its reason while someone in the team could take over', function () {
    config(['coresmith.edition' => 'self-hosted']);
    $owner = User::factory()->create();
    $team = accountClosingTeam($owner);
    $owner->forceFill(['current_team_id' => $team->id])->save();
    accountClosingJoin($team, TeamRole::Member, '-1 year');

    $this->actingAs($owner)
        ->get(route('settings.general'))
        ->assertInertia(fn($page) => $page->where('account', ['refusal' => 'Make someone else an owner of Monoven first.', 'hidden' => false]));
});

test('closing your account takes your own GitHub out of every team, so no team inherits it', function () {
    Http::fake(['api.github.com/installation/token' => Http::response(null, 204)]);
    Queue::fake();
    $owner = User::factory()->create();
    $team = accountClosingTeam($owner);
    $elsewhere = Team::factory()->create(['name' => 'Elsewhere']);
    $member = accountClosingJoin($team, TeamRole::Developer, '-1 year');
    $elsewhere->members()->attach($member, ['role' => TeamRole::Developer->value]);
    $teamApp = GitHubApp::factory()->create(['team_id' => $team->id]);
    $teamConnection = SourceProvider::factory()->githubApp($teamApp)->create(['team_id' => $team->id, 'access_token' => 'ghs_monoven']);
    $own = collect(['ghs_lena_monoven' => $team, 'ghs_lena_elsewhere' => $elsewhere])->map(fn(Team $each, string $token): SourceProvider => SourceProvider::factory()
        ->githubApp(GitHubApp::factory()->create(['team_id' => $each->id, 'user_id' => $member->id]))
        ->create(['team_id' => $each->id, 'user_id' => $member->id, 'access_token' => $token, 'token_expires_at' => now()->addHour()]));

    accountClosingAsk($member)->assertRedirect('/');

    expect(SourceProvider::query()->pluck('id')->all())->toBe([$teamConnection->id])
        ->and(SourceProvider::onlyTrashed()->whereKey($own->pluck('id'))->get()->map(fn(SourceProvider $gone): array => [$gone->getRawOriginal('access_token'), $gone->token_expires_at])->all())->toBe([[null, null], [null, null]])
        ->and(GitHubApp::query()->pluck('id')->all())->toBe([$teamApp->id])
        ->and(collect(app(GitHubApps::class)->available($team))->pluck('key')->all())->toBe([$teamApp->id])
        ->and($teamConnection->fresh()->access_token)->toBe('ghs_monoven');
    Http::assertSentCount(2);
    Http::assertSent(fn(Request $request): bool => $request->method() === 'DELETE' && $request->header('Authorization') === ['Bearer ghs_lena_monoven']);
    Http::assertSent(fn(Request $request): bool => $request->method() === 'DELETE' && $request->header('Authorization') === ['Bearer ghs_lena_elsewhere']);
});

test('a deleted account is signed out on every device and keeps no password reset link', function (Closure $end) {
    Queue::fake();
    config(['session.driver' => 'database', 'mail.default' => 'array']);
    $owner = User::factory()->create();
    $team = accountClosingTeam($owner);
    $member = accountClosingJoin($team, TeamRole::Admin, '-1 year');

    foreach (['phone' => $member, 'laptop' => $member, 'desk' => $owner] as $device => $who) {
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $who->id, 'ip_address' => '203.0.113.9', 'user_agent' => $device, 'payload' => base64_encode(serialize([])), 'last_activity' => now()->getTimestamp()]);
    }

    DB::table('password_reset_tokens')->insert([
        ['email' => $member->email, 'token' => Hash::make('reset-member'), 'created_at' => now()],
        ['email' => $owner->email, 'token' => Hash::make('reset-owner'), 'created_at' => now()],
    ]);

    $end($member, $team, $owner);

    expect(User::find($member->id))->toBeNull()
        ->and(DB::table('sessions')->whereIn('user_agent', ['phone', 'laptop', 'desk'])->pluck('user_id', 'user_agent')->all())->toBe(['desk' => $owner->id])
        ->and(DB::table('password_reset_tokens')->pluck('email')->all())->toBe([$owner->email]);
})->with([
    'closing it' => [fn(User $member) => accountClosingAsk($member)->assertRedirect('/')],
    'removing it from its only team on a self-hosted panel' => [function (User $member, Team $team, User $owner) {
        config(['coresmith.edition' => 'self-hosted']);

        test()->actingAs($owner)->delete(route('teams.members.destroy', [$team, $member]))->assertSessionHas('success', 'Member removed and account deleted.');
    }],
]);

test('a connection of your own that an earlier removal left holding its token loses it when you close your account', function () {
    Http::fake();
    Queue::fake();
    $owner = User::factory()->create();
    $team = accountClosingTeam($owner);
    $member = accountClosingJoin($team, TeamRole::Developer, '-1 year');
    $earlier = Team::factory()->create();
    $left = SourceProvider::factory()->githubApp(GitHubApp::factory()->create(['team_id' => $earlier->id]))
        ->create(['team_id' => $earlier->id, 'user_id' => $member->id, 'access_token' => 'ghs_left_behind', 'token_expires_at' => now()->subDay()]);
    $left->delete();

    accountClosingAsk($member)->assertRedirect('/');

    expect(SourceProvider::onlyTrashed()->findOrFail($left->id)->getRawOriginal('access_token'))->toBeNull();
    Http::assertNothingSent();
});

test("a departing account's SSH key leaves the servers before GitHub is asked to revoke anything", function (Closure $end) {
    Queue::fake();
    $queuedFirst = null;
    Http::fake(function () use (&$queuedFirst) {
        $queuedFirst = Queue::pushed(SyncAuthorizedKeys::class)->isNotEmpty();

        return Http::response(null, 204);
    });
    $owner = User::factory()->create();
    $team = accountClosingTeam($owner);
    $member = accountClosingJoin($team, TeamRole::Developer, '-1 year');
    Server::factory()->for($team)->active()->create();
    SourceProvider::factory()->githubApp(GitHubApp::factory()->create(['team_id' => $team->id, 'user_id' => $member->id]))
        ->create(['team_id' => $team->id, 'user_id' => $member->id, 'access_token' => 'ghs_lena_last', 'token_expires_at' => now()->addHour()]);

    $end($member, $team, $owner);

    expect($queuedFirst)->toBeTrue();
})->with([
    'closing it' => [fn(User $member) => accountClosingAsk($member)->assertRedirect('/')],
    'removing it from its only team on a self-hosted panel' => [function (User $member, Team $team, User $owner) {
        config(['coresmith.edition' => 'self-hosted', 'mail.default' => 'array']);

        test()->actingAs($owner)->delete(route('teams.members.destroy', [$team, $member]))->assertSessionHas('success', 'Member removed and account deleted.');
    }],
]);
