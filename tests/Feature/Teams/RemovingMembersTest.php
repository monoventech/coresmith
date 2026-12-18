<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Enums\TerminalMode;
use App\Enums\TerminalStatus;
use App\Jobs\SyncAuthorizedKeys;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\GitHubApp;
use App\Models\ManagedDatabase;
use App\Models\Project;
use App\Models\Server;
use App\Models\SourceProvider;
use App\Models\SshKey;
use App\Models\Team;
use App\Models\TerminalSession;
use App\Models\User;
use App\Services\Teams\TeamInvitations;
use App\Services\Terminal\TerminalInbox;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\InvitationLinks;

function removingMembersTeam(): Team
{
    $team = Team::factory()->owned()->onTrial()->create(['name' => 'Acme Labs', 'slug' => 'acme']);
    $team->owner->forceFill(['name' => 'Maya Owner'])->save();

    return $team;
}

function removingMembersJoin(Team $team, TeamRole $role, array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    $team->members()->attach($user, ['role' => $role->value]);

    return $user->fresh();
}

function removingMembersRemove(User $remover, Team $team, User $member): TestResponse
{
    return test()->actingAs($remover)->from(route('teams.index'))->delete(route('teams.members.destroy', [$team, $member]));
}

function removingMembersLogged(): array
{
    return Activity::query()->where('description', 'member_removed')->sole()->properties->all();
}

function removingMembersFlags(User $viewer): array
{
    $members = test()->actingAs($viewer)->get(route('teams.index'))->assertInertia(fn(AssertableInertia $page) => $page->component('settings/Team'))->inertiaProps('members');

    return collect($members)->pluck('deletes_account', 'name')->all();
}

beforeEach(function () {
    Queue::fake();
    config(['coresmith.edition' => 'self-hosted', 'mail.default' => 'array']);
});

test('on a self-hosted installation, removing someone from their only team deletes their account and keeps what they made', function () {
    $team = removingMembersTeam();
    $leaver = removingMembersJoin($team, TeamRole::Developer);
    $server = Server::factory()->for($team)->active()->create(['created_by' => $leaver->id]);
    $project = Project::factory()->for($team)->create(['created_by' => $leaver->id]);
    $application = Application::factory()->for($team)->for($server)->create(['project_id' => $project->id, 'created_by' => $leaver->id]);
    $database = ManagedDatabase::factory()->for($team)->for($server)->create(['created_by' => $leaver->id]);
    $deployment = Deployment::factory()->for($application)->create(['triggered_by' => $leaver->id]);
    SshKey::factory()->create(['user_id' => $leaver->id]);
    $leaver->createToken('laptop');
    $terminal = TerminalSession::query()->create(['team_id' => $team->id, 'server_id' => $server->id, 'user_id' => $leaver->id, 'mode' => TerminalMode::Root, 'status' => TerminalStatus::Open, 'started_at' => now()]);

    removingMembersRemove($team->owner, $team, $leaver)
        ->assertRedirect(route('teams.index'))
        ->assertSessionHas('success', 'Member removed and account deleted.');

    expect(User::query()->whereKey($leaver->id)->exists())->toBeFalse()
        ->and($team->servers()->pluck('id')->all())->toBe([$server->id])
        ->and($team->projects()->pluck('id')->all())->toBe([$project->id])
        ->and($team->applications()->pluck('id')->all())->toBe([$application->id])
        ->and($team->databases()->pluck('id')->all())->toBe([$database->id])
        ->and([$server->fresh()->created_by, $project->fresh()->created_by, $application->fresh()->created_by, $database->fresh()->created_by])->toBe([null, null, null, null])
        ->and($deployment->fresh()->triggered_by)->toBeNull()
        ->and(SshKey::query()->where('user_id', $leaver->id)->exists())->toBeFalse()
        ->and(PersonalAccessToken::query()->where('tokenable_id', $leaver->id)->exists())->toBeFalse()
        ->and(app(TerminalInbox::class)->drain($terminal))->toBe([['type' => 'close', 'reason' => 'left_team']])
        ->and(Activity::query()->where('description', 'terminal_ended')->sole()->properties['reason'])->toBe('left_team')
        ->and(removingMembersLogged())->toEqual(['email' => $leaver->email, 'account_deleted' => true]);

    Queue::assertPushed(SyncAuthorizedKeys::class);
});

test('nobody can remove someone who is not on the team, so an account outside it is never deleted', function () {
    $team = removingMembersTeam();
    $nowhere = User::factory()->create();
    $elsewhere = User::factory()->create();
    Team::factory()->owned()->create()->members()->attach($elsewhere, ['role' => TeamRole::Member->value]);

    removingMembersRemove($team->owner, $team, $nowhere)->assertNotFound();
    removingMembersRemove($team->owner, $team, $elsewhere)->assertNotFound();

    expect(User::query()->whereKey([$nowhere->id, $elsewhere->id])->count())->toBe(2)
        ->and(Activity::query()->where('description', 'member_removed')->exists())->toBeFalse();
});

test('a removal whose account delete fails leaves them on the team with their account', function () {
    $team = removingMembersTeam();
    $leaver = removingMembersJoin($team, TeamRole::Member);
    Team::factory()->create(['owner_id' => $leaver->id]);

    removingMembersRemove($team->owner, $team, $leaver)->assertServerError();

    expect(User::query()->whereKey($leaver->id)->exists())->toBeTrue()
        ->and($leaver->fresh()->belongsToTeam($team))->toBeTrue()
        ->and(Activity::query()->where('description', 'member_removed')->exists())->toBeFalse();
});

test("a deleted account's own GitHub goes with it from every team, each token revoked once, and none of it becomes a team's", function () {
    Http::fake(['api.github.com/installation/token' => Http::response(null, 204)]);
    $team = removingMembersTeam();
    $developer = removingMembersJoin($team, TeamRole::Developer);
    $before = Team::factory()->create();
    $own = collect(['ghs_lena_here' => $team, 'ghs_lena_before' => $before])->map(fn(Team $each, string $token): SourceProvider => SourceProvider::factory()
        ->githubApp(GitHubApp::factory()->create(['team_id' => $each->id, 'user_id' => $developer->id]))
        ->create(['team_id' => $each->id, 'user_id' => $developer->id, 'access_token' => $token, 'token_expires_at' => now()->addHour()]));
    $application = Application::factory()->for($team)->create(['source_provider_id' => $own['ghs_lena_here']->id, 'repository_id' => '881', 'created_by' => $developer->id]);

    removingMembersRemove($team->owner, $team, $developer)->assertSessionHas('success', 'Member removed and account deleted.');

    expect(SourceProvider::query()->whereIn('team_id', [$team->id, $before->id])->exists())->toBeFalse()
        ->and(SourceProvider::onlyTrashed()->whereKey($own->pluck('id'))->get()->map(fn(SourceProvider $gone): ?string => $gone->getRawOriginal('access_token'))->all())->toBe([null, null])
        ->and(GitHubApp::query()->whereIn('team_id', [$team->id, $before->id])->exists())->toBeFalse()
        ->and($application->fresh()->githubProblem())->toBe('removed');
    Http::assertSentCount(2);
    Http::assertSent(fn(Request $request): bool => $request->header('Authorization') === ['Bearer ghs_lena_here']);
    Http::assertSent(fn(Request $request): bool => $request->header('Authorization') === ['Bearer ghs_lena_before']);
});

test('a removal that fails part way revokes nothing and leaves their own GitHub as it was', function () {
    Http::fake();
    $team = removingMembersTeam();
    $leaver = removingMembersJoin($team, TeamRole::Developer);
    Team::factory()->create(['owner_id' => $leaver->id]);
    $github = GitHubApp::factory()->create(['team_id' => $team->id, 'user_id' => $leaver->id]);
    $own = SourceProvider::factory()->githubApp($github)->create(['team_id' => $team->id, 'user_id' => $leaver->id, 'access_token' => 'ghs_kept', 'token_expires_at' => now()->addHour()]);

    removingMembersRemove($team->owner, $team, $leaver)->assertServerError();

    expect($own->fresh())->not->toBeNull()
        ->and($own->fresh()->trashed())->toBeFalse()
        ->and($own->fresh()->access_token)->toBe('ghs_kept')
        ->and($github->fresh())->not->toBeNull();
    Http::assertNothingSent();
});

test('someone who is also on another team here keeps their account', function () {
    $team = removingMembersTeam();
    $member = removingMembersJoin($team, TeamRole::Member);
    Team::factory()->owned()->create()->members()->attach($member, ['role' => TeamRole::Member->value]);

    removingMembersRemove($team->owner, $team, $member)->assertSessionHas('success', 'Member removed.');

    expect(User::query()->whereKey($member->id)->exists())->toBeTrue()
        ->and($member->fresh()->belongsToTeam($team))->toBeFalse()
        ->and(removingMembersLogged())->toEqual(['email' => $member->email]);
});

test('on Coresmith Cloud, removing someone from their only team keeps their account', function () {
    config(['coresmith.edition' => 'cloud']);
    $team = removingMembersTeam();
    $member = removingMembersJoin($team, TeamRole::Member);

    removingMembersRemove($team->owner, $team, $member)->assertSessionHas('success', 'Member removed.');

    expect(User::query()->whereKey($member->id)->exists())->toBeTrue()
        ->and(removingMembersLogged())->toEqual(['email' => $member->email]);
});

test('an admin who removes themselves keeps their account', function () {
    $team = removingMembersTeam();
    $admin = removingMembersJoin($team, TeamRole::Admin);

    removingMembersRemove($admin, $team, $admin)->assertSessionHas('success', 'Member removed.');

    expect(User::query()->whereKey($admin->id)->exists())->toBeTrue()
        ->and($admin->fresh()->belongsToTeam($team))->toBeFalse();
});

test("the team passes to another owner when its founder's account goes", function () {
    $team = removingMembersTeam();
    $founder = $team->owner;
    $owner = removingMembersJoin($team, TeamRole::Owner);

    removingMembersRemove($owner, $team, $founder)->assertSessionHas('success', 'Member removed and account deleted.');

    expect(User::query()->whereKey($founder->id)->exists())->toBeFalse()
        ->and($team->fresh()->owner_id)->toBe($owner->id);
});

test('someone whose account went with their only team is invited back to create a new one', function () {
    $team = removingMembersTeam();
    $owner = $team->owner;
    $leaver = removingMembersJoin($team, TeamRole::Member, ['email' => 'leaver@example.com', 'email_verified_at' => null]);

    removingMembersRemove($owner, $team, $leaver)->assertSessionHas('success', 'Member removed and account deleted.');

    $this->actingAs($owner)->from(route('teams.index'))->post(route('teams.members.store', $team), ['email' => 'leaver@example.com', 'role' => TeamRole::Member->value])
        ->assertSessionHas('success', 'Invitation created. Coresmith cannot send email yet, so copy the link below and send it to leaver@example.com yourself.');
    $token = (string) session(TeamInvitations::ISSUED)['token'];

    $this->post(route('logout'));
    $this->get(InvitationLinks::route('invitations.show', $token))->assertInertia(fn(AssertableInertia $page) => $page->where('state', 'register'));
});

test('the team page says whose removal would delete their account', function () {
    $team = removingMembersTeam();
    removingMembersJoin($team, TeamRole::Member, ['name' => 'Only Here']);
    $elsewhere = removingMembersJoin($team, TeamRole::Member, ['name' => 'Also Elsewhere']);
    Team::factory()->owned()->create()->members()->attach($elsewhere, ['role' => TeamRole::Member->value]);
    $viewer = removingMembersJoin($team, TeamRole::Member, ['name' => 'Zed Viewer']);

    expect(removingMembersFlags($team->owner))->toBe(['Also Elsewhere' => false, 'Maya Owner' => false, 'Only Here' => true, 'Zed Viewer' => true])
        ->and(removingMembersFlags($viewer))->toBe(['Also Elsewhere' => false, 'Maya Owner' => false, 'Only Here' => false, 'Zed Viewer' => false]);

    config(['coresmith.edition' => 'cloud']);

    expect(removingMembersFlags($team->owner))->toBe(['Also Elsewhere' => false, 'Maya Owner' => false, 'Only Here' => false, 'Zed Viewer' => false]);
});
