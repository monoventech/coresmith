<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Services\Mail\MailServer;
use App\Services\Mail\SavedMailServer;
use App\Services\Teams\AuditLog;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\CloudBilling;

function passwordLinksPerson(Team $team, TeamRole $role, ?string $email = null): User
{
    $user = User::factory()->create(['email' => $email ?? Str::lower(Str::random(8)) . '@example.com']);
    $team->members()->attach($user, ['role' => $role->value]);

    return $user->fresh();
}

function passwordLinksAsk(User $by, Team $team, User $for): TestResponse
{
    return test()->actingAs($by)->from(route('teams.index'))->post(route('teams.members.password-link', [$team, $for]));
}

function passwordLinksToken(string $link): string
{
    return Str::between($link, '/reset-password/', '?');
}

function passwordLinksEmailOn(): void
{
    SavedMailServer::save(new MailServer('smtp.example.com', 587, 'coresmith', 'secret', 'coresmith@example.com'));
}

beforeEach(function () {
    config(['mail.default' => 'log', 'app.url' => 'https://deploy.example.com']);
});

test('an owner gets a link that lets someone in their team choose a new password', function () {
    $team = Team::factory()->create();
    $owner = passwordLinksPerson($team, TeamRole::Owner);
    $yomi = passwordLinksPerson($team, TeamRole::Developer, 'yomi+amp@example.com');

    $link = passwordLinksAsk($owner, $team, $yomi)->assertRedirect(route('teams.index'))->assertSessionHasNoErrors()->getSession()->get('passwordLink');

    expect($link)->toStartWith('https://deploy.example.com/reset-password/')
        ->toEndWith('?email=yomi%2Bamp%40example.com')
        ->and(Hash::check('password', (string) $yomi->fresh()->password))->toBeTrue();

    auth()->logout();

    $this->get(Str::after((string) $link, 'https://deploy.example.com'))->assertOk();
    $choose = fn(string $password): TestResponse => $this->post(route('password.update'), [
        'token' => passwordLinksToken((string) $link),
        'email' => 'yomi+amp@example.com',
        'password' => $password,
        'password_confirmation' => $password,
    ]);

    $choose('a-brand-new-password')->assertSessionHasNoErrors()->assertRedirect(route('login'));
    $choose('a-second-password-now')->assertSessionHasErrors('email');

    expect(Hash::check('a-brand-new-password', (string) $yomi->fresh()->password))->toBeTrue();
});

test('the page shows the link once and never again', function () {
    $team = Team::factory()->create();
    $owner = passwordLinksPerson($team, TeamRole::Owner);
    $member = passwordLinksPerson($team, TeamRole::Member);

    passwordLinksAsk($owner, $team, $member);

    $this->get(route('teams.index'))->assertInertia(fn(AssertableInertia $page) => $page->hasFlash('passwordLink'));
    $this->get(route('teams.index'))->assertInertia(fn(AssertableInertia $page) => $page->missingFlash('passwordLink'));
});

test('a newer link replaces the one before it', function () {
    $team = Team::factory()->create();
    $owner = passwordLinksPerson($team, TeamRole::Owner);
    $member = passwordLinksPerson($team, TeamRole::Member, 'member@example.com');

    $first = (string) passwordLinksAsk($owner, $team, $member)->getSession()->get('passwordLink');
    passwordLinksAsk($owner, $team, $member);
    auth()->logout();

    $this->post(route('password.update'), [
        'token' => passwordLinksToken($first),
        'email' => 'member@example.com',
        'password' => 'a-brand-new-password',
        'password_confirmation' => 'a-brand-new-password',
    ])->assertSessionHasErrors('email');
});

test('the audit log says who made the link and for whom, without the link', function () {
    $team = Team::factory()->create();
    $owner = passwordLinksPerson($team, TeamRole::Owner);
    $member = passwordLinksPerson($team, TeamRole::Member, 'member@example.com');

    $link = (string) passwordLinksAsk($owner, $team, $member)->getSession()->get('passwordLink');
    $event = app(AuditLog::class)->page($team, AuditLog::DEFAULTS, 1, $owner)['events'][0];

    expect($event['event'])->toBe('Password reset link created')
        ->and($event['actor']['name'])->toBe($owner->name)
        ->and($event['details'])->toBe([['key' => 'email', 'value' => 'member@example.com']])
        ->and(Activity::query()->get()->toJson())->not->toContain(passwordLinksToken($link));
});

test('only an owner of the team can make a link', function (TeamRole $role) {
    $team = Team::factory()->create();
    passwordLinksPerson($team, TeamRole::Owner);
    $person = passwordLinksPerson($team, $role);
    $member = passwordLinksPerson($team, TeamRole::Member);

    passwordLinksAsk($person, $team, $member)->assertForbidden();

    $this->get(route('teams.index'))->assertInertia(fn(AssertableInertia $page) => $page->where('can.createPasswordLinks', false));
    $this->assertDatabaseCount('password_reset_tokens', 0);
})->with([TeamRole::Admin, TeamRole::Developer, TeamRole::Member]);

test('an owner cannot make a link for someone outside the team', function () {
    $team = Team::factory()->create();
    $owner = passwordLinksPerson($team, TeamRole::Owner);
    $stranger = passwordLinksPerson(Team::factory()->create(), TeamRole::Member);

    passwordLinksAsk($owner, $team, $stranger)->assertNotFound();
    passwordLinksAsk($owner, $stranger->teams()->sole(), $stranger)->assertForbidden();

    $this->assertDatabaseCount('password_reset_tokens', 0);
});

test('an owner cannot make a link for themselves', function () {
    $team = Team::factory()->create();
    $owner = passwordLinksPerson($team, TeamRole::Owner);

    passwordLinksAsk($owner, $team, $owner)->assertForbidden();

    $this->assertDatabaseCount('password_reset_tokens', 0);
});

test('with email on, people get their own link by email', function () {
    $team = Team::factory()->create();
    $owner = passwordLinksPerson($team, TeamRole::Owner);
    $member = passwordLinksPerson($team, TeamRole::Member);
    $offered = fn(): bool => $this->actingAs($owner)->get(route('teams.index'))->viewData('page')['props']['can']['createPasswordLinks'];

    expect($offered())->toBeTrue();

    passwordLinksEmailOn();

    expect($offered())->toBeFalse();

    passwordLinksAsk($owner, $team, $member)->assertSessionHas('error', 'Coresmith can send email now. Ask them to choose "Forgot it?" on the sign-in page.')->assertSessionMissing('passwordLink');

    $this->assertDatabaseCount('password_reset_tokens', 0);
});

test('Coresmith Cloud never offers links', function () {
    CloudBilling::enable();
    $team = Team::factory()->onTrial()->create();
    $owner = passwordLinksPerson($team, TeamRole::Owner);
    $member = passwordLinksPerson($team, TeamRole::Member, 'member@example.com');

    passwordLinksAsk($owner, $team, $member)->assertNotFound();

    $this->artisan('coresmith:password-link', ['email' => 'member@example.com'])
        ->expectsOutputToContain('Coresmith Cloud emails these links.')
        ->assertFailed();

    $this->assertDatabaseCount('password_reset_tokens', 0);
});

test('the command on the server prints a link that works, with email on or off', function (bool $email) {
    if ($email) {
        passwordLinksEmailOn();
    }

    $team = Team::factory()->create();
    $owner = passwordLinksPerson($team, TeamRole::Owner, 'owner@example.com');

    expect(Artisan::call('coresmith:password-link', ['email' => ' Owner@Example.com ']))->toBe(0);

    $output = Artisan::output();

    expect($output)->toContain('Open this link to choose a new password for owner@example.com. It works once, for 60 minutes:');

    $this->post(route('password.update'), [
        'token' => passwordLinksToken($output),
        'email' => 'owner@example.com',
        'password' => 'a-brand-new-password',
        'password_confirmation' => 'a-brand-new-password',
    ])->assertSessionHasNoErrors();

    $event = app(AuditLog::class)->page($team, AuditLog::DEFAULTS, 1, $owner)['events'][0];

    expect(Hash::check('a-brand-new-password', (string) $owner->fresh()->password))->toBeTrue()
        ->and($event['event'])->toBe('Password reset link created')
        ->and($event['actor']['name'])->toBe('Coresmith');
})->with(['email off' => false, 'email on' => true]);

test('the command says when nobody uses that address', function () {
    $this->artisan('coresmith:password-link', ['email' => 'nobody@example.com'])
        ->expectsOutputToContain('No account here uses nobody@example.com. Check the address and run this again.')
        ->assertFailed();
});
