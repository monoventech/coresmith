<?php

declare(strict_types=1);

use App\Enums\PowerState;
use App\Enums\TeamRole;
use App\Jobs\DeployApplication;
use App\Jobs\IdleAppSleeper;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use App\Notifications\WeeklyDigestNotification;
use App\Rules\AppAddressName;
use App\Rules\DomainAvailable;
use App\Services\Address\DefaultAddress;
use App\Services\AutoDeploy\AutoDeploy;
use App\Services\Deployment\DeployGuard;
use App\Services\Moves\TeamExporter;
use App\Services\Panel\CommandPalette;
use App\Services\Process\ProcessManager;
use App\Services\SSH\SSHConnectionManager;
use App\Services\Teams\TeamAccess;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use Tests\Support\FakeSSHTransport;

function detachedOwner(Team $team): User
{
    $owner = User::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $owner->forceFill(['current_team_id' => $team->id])->save();

    return $owner->fresh();
}

function detachedServer(Team $team, string $name = 'forge-01'): Server
{
    return Server::factory()->for($team)->active()->create(['name' => $name]);
}

test('what runs on a detached server leaves every list, and a server that stays keeps its own', function () {
    $team = Team::factory()->create();
    $owner = detachedOwner($team);
    $project = Project::factory()->for($team)->create(['name' => 'Store']);

    foreach (['forge-01' => 'gone', 'forge-02' => 'kept'] as $server => $prefix) {
        $on = detachedServer($team, $server);
        Application::factory()->for($team)->for($on)->create(['name' => "{$prefix}-shop"]);
        Application::factory()->for($team)->for($on)->create(['name' => "{$prefix}-filed", 'project_id' => $project->id]);
        ManagedDatabase::factory()->for($team)->for($on)->create(['name' => "{$prefix}_db", 'project_id' => $project->id]);
        Service::factory()->for($team)->for($on)->create(['name' => "{$prefix}-runner"]);
    }

    Server::query()->where('name', 'forge-01')->sole()->delete();
    $access = app(TeamAccess::class);

    expect($access->applications($owner, $team)->orderBy('name')->pluck('name')->all())->toBe(['kept-filed', 'kept-shop'])
        ->and($access->databases($owner, $team)->pluck('name')->all())->toBe(['kept_db'])
        ->and($access->services($owner, $team)->pluck('name')->all())->toBe(['kept-runner'])
        ->and($project->applications()->pluck('name')->all())->toBe(['kept-filed'])
        ->and($project->databases()->pluck('name')->all())->toBe(['kept_db'])
        ->and(json_encode((new CommandPalette($owner, $team))->items()))->not->toContain('gone')->toContain('kept-shop');

    foreach ([route('dashboard'), route('deployments.index'), route('projects.index'), route('projects.show', $project), route('teams.index'), route('releases.index')] as $address) {
        expect($this->actingAs($owner)->get($address)->assertOk()->getContent())->not->toContain('gone-')->not->toContain('gone_db');
    }
});

test('a team moving to another Coresmith leaves out what was on a server it detached', function () {
    $team = Team::factory()->create();
    $owner = detachedOwner($team);
    $server = detachedServer($team);
    Application::factory()->for($team)->for($server)->create();
    ManagedDatabase::factory()->for($team)->for($server)->create();
    Service::factory()->for($team)->for($server)->create();
    $server->delete();

    $payload = app(TeamExporter::class)->payload($team, $owner);

    expect($payload['servers'])->toBe([])
        ->and($payload['applications'])->toBe([])
        ->and($payload['databases'])->toBe([])
        ->and($payload['services'])->toBe([]);
});

test('a domain on a detached server is free for another app', function () {
    $team = Team::factory()->create();
    $gone = detachedServer($team);
    Application::factory()->for($team)->for($gone)->create(['domain' => 'shop.example.com', 'additional_domains' => ['www.shop.example.com']]);
    $application = Application::factory()->for($team)->for(detachedServer($team, 'forge-02'))->create(['domain' => null]);
    $free = fn(string $domain): bool => Validator::make(['domain' => $domain], ['domain' => new DomainAvailable($application)])->passes();

    expect($free('shop.example.com'))->toBeFalse();

    $gone->delete();

    expect($free('shop.example.com'))->toBeTrue()
        ->and($free('www.shop.example.com'))->toBeTrue();
});

test('a push to an app on a detached server deploys nothing', function () {
    Queue::fake([DeployApplication::class]);
    $application = Application::factory()->for(detachedServer(Team::factory()->create()))->create(['quick_deploy' => true, 'current_release' => '20261201-100000', 'repository_check' => null]);
    $application->server->delete();

    expect(app(AutoDeploy::class)->observe($application->fresh(), str_repeat('a', 40), 'push'))->toBeNull()
        ->and(app(DeployGuard::class)->refusal($application->fresh()))->toBe("This app's server was detached, so nothing was deployed. Add the server again to bring the app back.")
        ->and(Deployment::query()->count())->toBe(0);

    Queue::assertNotPushed(DeployApplication::class);
});

test('putting idle apps to sleep carries on past one on a detached server', function () {
    $team = Team::factory()->create();
    $idle = ['power_state' => PowerState::Active, 'idle_timeout_minutes' => 30, 'last_request_at' => now()->subMinutes(45), 'current_release' => '20261228120000'];
    $gone = Application::factory()->for($team)->for(detachedServer($team))->create([...$idle, 'domain' => 'gone.example.com']);
    $kept = Application::factory()->for($team)->for(detachedServer($team, 'forge-02'))->create([...$idle, 'domain' => 'kept.example.com']);
    $gone->server->delete();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => new FakeSSHTransport);

    try {
        (new IdleAppSleeper)->handle(app(SSHConnectionManager::class), app(ProcessManager::class));
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    expect($kept->fresh()->power_state)->toBe(PowerState::Sleeping)
        ->and($gone->fresh()->power_state)->toBe(PowerState::Active);
});

test('the weekly digest counts only apps on servers that are still here', function () {
    Notification::fake();
    $team = Team::factory()->create();
    $owner = detachedOwner($team);
    $owner->forceFill(['notification_preferences' => ['weekly_digest' => true]])->save();
    $gone = detachedServer($team);
    Application::factory()->for($team)->for($gone)->create();
    Application::factory()->for($team)->for(detachedServer($team, 'forge-02'))->create();
    $gone->delete();

    $this->artisan('coresmith:weekly-digest')->assertSuccessful();

    Notification::assertSentTo($owner, WeeklyDigestNotification::class, fn(WeeklyDigestNotification $notification): bool => $notification->summary['apps'] === 1);
});

test('a name used on a detached server is free for a new address', function () {
    $team = Team::factory()->create(['app_domain' => 'acme.example']);
    $gone = detachedServer($team);
    Application::factory()->for($team)->for($gone)->create(['name' => 'shop']);
    $free = fn(): bool => Validator::make(['address' => 'shop'], ['address' => new AppAddressName($team)])->passes();

    expect($free())->toBeFalse();

    $gone->delete();

    expect($free())->toBeTrue();
});

test('a backup that failed on a detached server is not counted against the team', function () {
    $team = Team::factory()->create();
    $owner = detachedOwner($team);
    $team->backupDestination()->create(['region' => 'eu-central-1', 'bucket' => 'acme', 'access_key_id' => 'AKIA', 'secret_access_key' => 'secret']);
    $gone = detachedServer($team);
    ManagedDatabase::factory()->for($team)->for($gone)->create(['last_offsite_error' => 'S3 said no']);
    $failing = fn(): int => $this->actingAs($owner)->get(route('teams.index'))->viewData('page')['props']['offsite']['failing'];

    expect($failing())->toBe(1);

    $gone->delete();

    expect($failing())->toBe(0);
});

test('the same team can take the default address an app on a detached server held, and another team cannot', function () {
    $team = Team::factory()->create();
    $gone = detachedServer($team);
    $holder = Application::factory()->for($team)->for($gone)->create(['domain' => 'shop.acme.example', 'additional_domains' => ['shop.example.com'], 'default_domain' => 'shop.acme.example']);
    $address = app(DefaultAddress::class);

    expect($address->holds('shop.acme.example', $team->id))->toBeTrue();

    $gone->delete();

    expect($address->holds('shop.acme.example', $team->id))->toBeFalse()
        ->and($address->holds('shop.acme.example', Team::factory()->create()->id))->toBeTrue()
        ->and($holder->fresh()->default_domain)->toBe('shop.acme.example');
});
