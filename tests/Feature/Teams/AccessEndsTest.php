<?php

declare(strict_types=1);

use App\Enums\SourceProviderType;
use App\Enums\TeamRole;
use App\Models\GitHubApp;
use App\Models\SourceProvider;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Services\Teams\TeamInvitations;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\InvitationLinks;

/**
 * @return array{Team, User, User, Team}
 */
function accessEndsTeam(): array
{
    $team = Team::factory()->owned()->onTrial()->create(['name' => 'Acme Labs', 'slug' => 'acme']);
    $admin = User::factory()->create(['name' => 'Ade Bello', 'email' => 'ade@example.com']);
    $team->members()->attach($admin, ['role' => TeamRole::Admin->value, 'sees_everything' => true]);
    $elsewhere = Team::factory()->owned()->create(['name' => 'Beta Works', 'slug' => 'beta']);
    $elsewhere->members()->attach($admin, ['role' => TeamRole::Admin->value, 'sees_everything' => true]);

    return [$team, $team->owner, $admin->fresh(), $elsewhere];
}

function accessEndsConnection(Team $team, ?User $by, SourceProviderType $type = SourceProviderType::GitLab): SourceProvider
{
    return SourceProvider::factory()->create([
        'team_id' => $team->id,
        'type' => $type->value,
        'name' => "ade-{$type->value}",
        'access_token' => "{$type->value}-token-{$team->slug}",
        'refresh_token' => "{$type->value}-refresh-{$team->slug}",
        'installation_id' => null,
        'scopes' => $type->scopes(),
        'token_expires_at' => now()->addHour(),
        'connected_by' => $by?->id,
    ]);
}

function accessEndsGone(SourceProvider $connection): bool
{
    $stored = SourceProvider::withTrashed()->findOrFail($connection->id);

    return $stored->trashed() && [$stored->getRawOriginal('access_token'), $stored->getRawOriginal('refresh_token'), $stored->token_expires_at] === [null, null, null];
}

beforeEach(function () {
    Queue::fake();
    config(['services.gitlab.client_id' => 'gl-client', 'services.gitlab.client_secret' => 'gl-secret']);
});

test("removing someone disconnects the GitLab and Bitbucket they connected for that team, revokes GitLab's token, and keeps everyone else's", function () {
    Http::fake(['gitlab.com/oauth/revoke' => Http::response([], 200)]);
    [$team, $owner, $admin, $elsewhere] = accessEndsTeam();
    $gitlab = accessEndsConnection($team, $admin);
    $bitbucket = accessEndsConnection($team, $admin, SourceProviderType::Bitbucket);
    $github = SourceProvider::factory()->githubApp(GitHubApp::factory()->create(['team_id' => $team->id]))->create(['team_id' => $team->id, 'name' => 'acme-labs']);
    $theirs = accessEndsConnection($elsewhere, $admin);
    $owners = accessEndsConnection(Team::factory()->owned()->create(['slug' => 'gamma']), $owner, SourceProviderType::Bitbucket);

    $this->actingAs($owner)->from(route('teams.index'))->delete(route('teams.members.destroy', [$team, $admin]))
        ->assertSessionHas('success', 'Member removed. Bitbucket and GitLab are disconnected.');

    expect(accessEndsGone($gitlab))->toBeTrue()
        ->and(accessEndsGone($bitbucket))->toBeTrue()
        ->and($github->fresh()->access_token)->not->toBeNull()
        ->and($theirs->fresh()->access_token)->toBe('gitlab-token-beta')
        ->and($owners->fresh()->access_token)->toBe('bitbucket-token-gamma')
        ->and(Activity::query()->where('description', 'source_provider_disconnected')->orderBy('id')->get()
            ->map(fn(Activity $entry): array => [$entry->subject_id, $entry->causer_id, $entry->properties['connected_by']])->all())
        ->toEqualCanonicalizing([[$gitlab->id, $owner->id, 'ade@example.com'], [$bitbucket->id, $owner->id, 'ade@example.com']]);
    Http::assertSentCount(1);
    Http::assertSent(fn(Request $request): bool => $request->url() === 'https://gitlab.com/oauth/revoke'
        && $request['token'] === 'gitlab-refresh-acme'
        && $request['token_type_hint'] === 'refresh_token'
        && $request['client_id'] === 'gl-client');
});

test("GitLab's revoke uses the refresh token, so a connection whose access token expired hours ago is still revoked, and one without falls back to the access token", function (?string $refresh, array $sent) {
    Http::fake(['gitlab.com/oauth/revoke' => Http::response([], 200)]);
    [$team, $owner, $admin] = accessEndsTeam();
    accessEndsConnection($team, $admin)->forceFill(['refresh_token' => $refresh, 'token_expires_at' => now()->subHours(3)])->save();

    $this->actingAs($owner)->from(route('teams.index'))->delete(route('teams.members.destroy', [$team, $admin]))->assertSessionHas('success');

    Http::assertSent(fn(Request $request): bool => Arr::except($request->data(), ['client_id', 'client_secret']) === $sent);
})->with([
    'with a refresh token' => ['gitlab-refresh-acme', ['token' => 'gitlab-refresh-acme', 'token_type_hint' => 'refresh_token']],
    'without one' => [null, ['token' => 'gitlab-token-acme']],
]);

test('a removal still disconnects when GitLab cannot be reached to revoke the token', function () {
    Http::fake(['gitlab.com/*' => Http::failedConnection()]);
    [$team, $owner, $admin] = accessEndsTeam();
    $gitlab = accessEndsConnection($team, $admin);

    $this->actingAs($owner)->from(route('teams.index'))->delete(route('teams.members.destroy', [$team, $admin]))
        ->assertSessionHas('success', 'Member removed. GitLab is disconnected.');

    expect(accessEndsGone($gitlab))->toBeTrue();
});

test('an account deleted any way at all takes the GitLab and Bitbucket it connected out of every team', function () {
    [$team, $owner, $admin, $elsewhere] = accessEndsTeam();
    $here = accessEndsConnection($team, $admin);
    $there = accessEndsConnection($elsewhere, $admin, SourceProviderType::Bitbucket);
    $kept = accessEndsConnection($team, $owner, SourceProviderType::Bitbucket);

    $admin->delete();

    expect(accessEndsGone($here))->toBeTrue()
        ->and(accessEndsGone($there))->toBeTrue()
        ->and($kept->fresh()->access_token)->toBe('bitbucket-token-acme');
});

test('removing someone cancels the invitations they sent to that team, and only those', function () {
    [$team, $owner, $admin, $elsewhere] = accessEndsTeam();
    $sent = TeamInvitation::factory()->for($team)->count(2)->create(['invited_by' => $admin->id]);
    $owners = TeamInvitation::factory()->for($team)->create(['invited_by' => $owner->id]);
    $there = TeamInvitation::factory()->for($elsewhere)->create(['invited_by' => $admin->id]);

    $this->actingAs($owner)->from(route('teams.index'))->delete(route('teams.members.destroy', [$team, $admin]))
        ->assertSessionHas('success', 'Member removed. The 2 invitations they sent are cancelled.');

    expect(TeamInvitation::query()->whereKey($sent->modelKeys())->exists())->toBeFalse()
        ->and($owners->fresh())->not->toBeNull()
        ->and($there->fresh())->not->toBeNull()
        ->and(Activity::query()->where('description', 'invitation_cancelled')->orderBy('id')->get()
            ->map(fn(Activity $entry): array => [$entry->subject_id, $entry->causer_id, $entry->properties['email'], $entry->properties['sent_by']])->all())
        ->toEqualCanonicalizing($sent->map(fn(TeamInvitation $invitation): array => [$team->id, $owner->id, $invitation->email, 'ade@example.com'])->all());
});

test('a deleted account takes the invitations it sent to every team', function () {
    [$team, $owner, $admin, $elsewhere] = accessEndsTeam();
    TeamInvitation::factory()->for($team)->create(['invited_by' => $admin->id]);
    TeamInvitation::factory()->for($elsewhere)->create(['invited_by' => $admin->id]);
    $owners = TeamInvitation::factory()->for($team)->create(['invited_by' => $owner->id]);

    $admin->delete();

    expect(TeamInvitation::query()->pluck('id')->all())->toBe([$owners->id]);
});

test('moving a sender to a role that cannot invite cancels their invitations, and one that still can keeps them', function (TeamRole $to, string $confirmed, bool $kept) {
    [$team, $owner, $admin] = accessEndsTeam();
    $invitation = TeamInvitation::factory()->for($team)->create(['invited_by' => $admin->id]);

    $this->actingAs($owner)->from(route('teams.index'))->put(route('teams.members.update', [$team, $admin]), ['role' => $to->value])
        ->assertSessionHas('success', $confirmed);

    expect(TeamInvitation::query()->whereKey($invitation->id)->exists())->toBe($kept);
})->with([
    'developer' => [TeamRole::Developer, 'Role updated. The invitation they sent is cancelled.', false],
    'deployer' => [TeamRole::Member, 'Role updated. The invitation they sent is cancelled.', false],
    'owner' => [TeamRole::Owner, 'Role updated.', true],
]);

test('an invitation works only while the person who sent it can still invite people to its team', function (Closure $change) {
    [$team, , $admin] = accessEndsTeam();
    $token = 'an-invitation-for-noor-0000000000000';
    TeamInvitation::factory()->for($team)->withToken($token)->create(['email' => 'noor@example.com', 'role' => TeamRole::Admin, 'invited_by' => $admin->id]);
    $noor = User::factory()->create(['email' => 'noor@example.com']);

    expect(TeamInvitation::usable($token))->not->toBeNull();

    $change($team, $admin);

    expect(TeamInvitation::usable($token))->toBeNull();
    $this->get(InvitationLinks::route('invitations.show', $token))->assertInertia(fn(AssertableInertia $page) => $page
        ->component('auth/AcceptInvitation')
        ->where('state', 'expired'));
    $this->actingAs($noor)->post(InvitationLinks::route('invitations.accept', $token))->assertRedirect();

    expect($noor->fresh()->belongsToTeam($team))->toBeFalse();
})->with([
    'they left the team' => [fn(Team $team, User $admin) => $team->members()->detach($admin->id)],
    'they can no longer invite' => [fn(Team $team, User $admin) => $team->members()->updateExistingPivot($admin->id, ['role' => TeamRole::Developer->value])],
    'their account went before invitations were cancelled with it' => [fn() => DB::table('team_invitations')->update(['invited_by' => null])],
]);

test('accepting checks the sender again under the lock, after the link was opened', function () {
    [$team, , $admin] = accessEndsTeam();
    $token = 'an-invitation-for-noor-1111111111111';
    TeamInvitation::factory()->for($team)->withToken($token)->create(['email' => 'noor@example.com', 'invited_by' => $admin->id]);
    $opened = TeamInvitation::usable($token);
    $team->members()->updateExistingPivot($admin->id, ['role' => TeamRole::Member->value]);
    $noor = User::factory()->create(['email' => 'noor@example.com']);

    expect(app(TeamInvitations::class)->join($opened, $noor))->toBeFalse()
        ->and($noor->fresh()->belongsToTeam($team))->toBeFalse();
});

test('the remove dialog learns what goes with each member: the Git they connected and the invitations they sent', function () {
    [$team, $owner, $admin] = accessEndsTeam();
    accessEndsConnection($team, $admin);
    accessEndsConnection($team, $admin, SourceProviderType::Bitbucket);
    TeamInvitation::factory()->for($team)->count(2)->create(['invited_by' => $admin->id]);
    TeamInvitation::factory()->for($team)->expired()->create(['invited_by' => $admin->id]);

    $members = $this->actingAs($owner)->get(route('teams.index'))->assertOk()->inertiaProps('members');

    expect(collect($members)->mapWithKeys(fn(array $member): array => [$member['email'] => $member['goes_with']])->sortKeys()->all())->toBe(collect([
        'ade@example.com' => ['git' => ['Bitbucket', 'GitLab'], 'invitations' => 2],
        $owner->email => ['git' => [], 'invitations' => 0],
    ])->sortKeys()->all());
});

test('the Git page says who connected a GitLab or Bitbucket connection', function () {
    [$team, $owner, $admin] = accessEndsTeam();
    accessEndsConnection($team, $admin);

    $this->actingAs($owner)->get(route('source-providers.index'))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->where('providers.0.label', 'GitLab')
        ->where('providers.0.connected_by', 'Ade Bello'));
});

test('the update records who connected each GitLab and Bitbucket connection, and disconnects those whose connector already left', function () {
    [$team, $owner, $admin] = accessEndsTeam();
    $left = User::factory()->create();
    $deleted = User::factory()->create();
    $stays = accessEndsConnection($team, null);
    $leftBehind = accessEndsConnection($team, null, SourceProviderType::Bitbucket);
    $orphaned = accessEndsConnection(Team::factory()->owned()->create(['slug' => 'delta']), null);
    $unknown = accessEndsConnection(Team::factory()->owned()->create(['slug' => 'epsilon']), null);
    activity()->performedOn($stays)->causedBy($owner)->log('source_provider_connected');
    activity()->performedOn($stays)->causedBy($admin)->log('source_provider_connected');
    activity()->performedOn($leftBehind)->causedBy($left)->log('source_provider_connected');
    activity()->performedOn($orphaned)->causedBy($deleted)->log('source_provider_connected');
    DB::table('users')->where('id', $deleted->id)->delete();

    (require database_path('migrations/2026_12_18_230000_record_who_connected_git.php'))->backfill();

    expect($stays->fresh()->connected_by)->toBe($admin->id)
        ->and($stays->fresh()->access_token)->toBe('gitlab-token-acme')
        ->and(accessEndsGone($leftBehind))->toBeTrue()
        ->and(accessEndsGone($orphaned))->toBeTrue()
        ->and($unknown->fresh()->connected_by)->toBeNull()
        ->and($unknown->fresh()->access_token)->toBe('gitlab-token-epsilon')
        ->and(Activity::query()->where('description', 'source_provider_disconnected')->orderBy('subject_id')->get()
            ->map(fn(Activity $entry): array => [$entry->subject_id, $entry->causer_id, $entry->properties->all()])->all())
        ->toEqualCanonicalizing([
            [$leftBehind->id, null, ['type' => 'Bitbucket', 'name' => 'ade-bitbucket', 'connected_by' => $left->email]],
            [$orphaned->id, null, ['type' => 'GitLab', 'name' => 'ade-gitlab']],
        ]);
});

test('an Owner invitation lasts only while its sender is an Owner, and moving them to Admin cancels just that one', function () {
    [$team, $owner] = accessEndsTeam();
    $second = User::factory()->create();
    $team->members()->attach($second, ['role' => TeamRole::Owner->value]);
    $makesOwner = TeamInvitation::factory()->for($team)->create(['invited_by' => $second->id, 'role' => TeamRole::Owner]);
    $makesAdmin = TeamInvitation::factory()->for($team)->create(['invited_by' => $second->id, 'role' => TeamRole::Admin]);

    $this->actingAs($owner)->from(route('teams.index'))->put(route('teams.members.update', [$team, $second]), ['role' => TeamRole::Admin->value])
        ->assertSessionHas('success', 'Role updated. The invitation they sent is cancelled.');

    expect(TeamInvitation::query()->whereKey($makesOwner->id)->exists())->toBeFalse()
        ->and(TeamInvitation::query()->open()->whereKey($makesAdmin->id)->exists())->toBeTrue();
});

test("an Admin's invitation to see everything lasts only while that Admin sees everything, and narrowing what they see cancels it", function () {
    [$team, $owner, $admin] = accessEndsTeam();
    $everything = TeamInvitation::factory()->for($team)->create(['invited_by' => $admin->id, 'sees_everything' => true]);
    $shared = TeamInvitation::factory()->for($team)->create(['invited_by' => $admin->id, 'sees_everything' => false]);

    $this->actingAs($owner)->from(route('teams.index'))->put(route('teams.members.access.update', [$team, $admin]), ['everything' => false])
        ->assertSessionHas('success', 'Saved. The invitation they sent is cancelled.');

    expect(TeamInvitation::query()->whereKey($everything->id)->exists())->toBeFalse()
        ->and(TeamInvitation::query()->open()->whereKey($shared->id)->exists())->toBeTrue();
});

test('an Owner invitation from someone who is not an Owner cannot be used, until they are one', function () {
    [$team, , $admin] = accessEndsTeam();
    $token = 'an-owner-invitation-0000000000000000';
    TeamInvitation::factory()->for($team)->withToken($token)->create(['role' => TeamRole::Owner, 'invited_by' => $admin->id]);

    expect(TeamInvitation::usable($token))->toBeNull();

    $team->members()->updateExistingPivot($admin->id, ['role' => TeamRole::Owner->value]);

    expect(TeamInvitation::usable($token))->not->toBeNull();
});
