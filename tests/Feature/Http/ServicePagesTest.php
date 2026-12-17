<?php

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Enums\ServiceAction;
use App\Enums\ServiceStatus;
use App\Enums\TeamRole;
use App\Jobs\ChangeService;
use App\Jobs\InstallService;
use App\Jobs\ReadServiceLogs;
use App\Jobs\RemoveService;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use App\Services\Logs\LogQuery;
use App\Services\Panel\ServicePresenter;
use App\Services\Teams\TeamAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;

/**
 * @return array{server: Server, owner: User, developer: User}
 */
function servicePagesSetup(): array
{
    $server = Server::factory()->create(['name' => 'beelink', 'status' => ServerStatus::Active, 'meta' => ['systemd' => 255, 'memory_mb' => 16000], 'installed_runtimes' => ['nodejs' => ['22.21.0', '24.11.1'], 'python' => ['3.14.2']]]);
    $owner = User::factory()->create();
    $developer = User::factory()->create(['name' => 'Yomi']);
    $server->team->members()->attach($owner, ['role' => TeamRole::Owner->value, 'sees_everything' => true]);
    $server->team->members()->attach($developer, ['role' => TeamRole::Developer->value, 'sees_everything' => false]);
    $server->forceFill(['created_by' => $owner->id])->save();
    app(TeamAccess::class)->grant($server->team, $developer, $server);

    return ['server' => $server, 'owner' => $owner->fresh(), 'developer' => $developer->fresh()];
}

function servicePagesForm(array $values = []): array
{
    return ['name' => 'Price bot', 'kind' => 'command', 'command' => './bot', 'folder' => '', 'memory_mb' => 512, 'variables' => '', ...$values];
}

beforeEach(fn() => Queue::fake());

test("the Services tab lists a server's services, each with its state", function () {
    ['server' => $server, 'owner' => $owner] = servicePagesSetup();
    Service::factory()->for($server)->create(['team_id' => $server->team_id, 'name' => 'alerts', 'active_state' => 'active', 'memory_bytes' => 52428800, 'started_at' => now()->subHour()]);
    Service::factory()->for($server)->amp()->create(['team_id' => $server->team_id, 'name' => 'amp']);

    $this->actingAs($owner)->get(route('servers.services.index', $server))->assertInertia(fn(AssertableInertia $page) => $page
        ->component('servers/Services')
        ->where('services.0.name', 'alerts')
        ->where('services.0.state.label', 'Running')
        ->where('services.0.memory', "50\u{00A0}MB")
        ->where('services.1.kind', 'Amp runner')
        ->where('services.1.state.label', 'Needs sign-in')
        ->where('can.create', true));
});

test("a server's header offers Add a service to people who can add one there", function (TeamRole $role, bool $offered) {
    ['server' => $server] = servicePagesSetup();
    $person = User::factory()->create();
    $server->team->members()->attach($person, ['role' => $role->value, 'sees_everything' => false]);
    app(TeamAccess::class)->grant($server->team, $person, $server);

    $this->actingAs($person->fresh())->get(route('servers.show', $server))->assertInertia(fn(AssertableInertia $page) => $page
        ->component('servers/Show')
        ->where('server.can.createService', $offered));
    $this->get(route('servers.services.create', $server))->assertStatus($offered ? 200 : 403);
})->with([
    'an Owner' => [TeamRole::Owner, true],
    'an Admin' => [TeamRole::Admin, true],
    'a Developer' => [TeamRole::Developer, true],
    'a Deployer' => [TeamRole::Member, false],
]);

test('a service is added, set up in the background and opened', function () {
    ['server' => $server, 'developer' => $developer] = servicePagesSetup();

    $this->actingAs($developer)->post(route('servers.services.store', $server), servicePagesForm(['variables' => 'API_KEY=abc']))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('servers.services.show', [$server, 'price-bot']));

    $service = Service::query()->sole();

    expect($service)->slug->toBe('price-bot')
        ->system_user->toBe('coresmith-svc-price-bot')
        ->status->toBe(ServiceStatus::Installing)
        ->wanted->toBeTrue()
        ->awaits_sign_in->toBeFalse()
        ->created_by->toBe($developer->id)
        ->team_id->toBe($server->team_id);
    Queue::assertPushed(InstallService::class, 1);
    expect(Activity::query()->where('description', 'service_added')->count())->toBe(1);
});

test('an Amp runner gets its command from its name and waits for a sign-in, unless it has a token', function () {
    ['server' => $server, 'developer' => $developer] = servicePagesSetup();

    $this->actingAs($developer)->post(route('servers.services.store', $server), servicePagesForm(['name' => 'Yomi runner', 'kind' => 'amp', 'command' => '', 'memory_mb' => 4096]));
    $this->actingAs($developer)->post(route('servers.services.store', $server), servicePagesForm(['name' => 'Yomi runner', 'kind' => 'amp', 'command' => '', 'memory_mb' => 4096, 'token' => 'sgamp_user_01ABC']));

    [$first, $second] = Service::query()->orderBy('id')->get()->all();

    expect($first)->command->toBe('amp --no-tui --runner-id yomi-runner --discover-dirs --remote-control-terminal --remote-control-portals')
        ->folder->toBe('code')
        ->wanted->toBeFalse()
        ->awaits_sign_in->toBeTrue()
        ->and($second)->slug->toBe('yomi-runner-2')
        ->variables->toBe("AMP_API_KEY=\"sgamp_user_01ABC\"\n")
        ->wanted->toBeTrue()
        ->awaits_sign_in->toBeFalse();
});

test('what the form refuses, and how it says so', function (array $values, string $field, string $message) {
    ['server' => $server, 'owner' => $owner] = servicePagesSetup();

    $this->actingAs($owner)->post(route('servers.services.store', $server), servicePagesForm($values))->assertSessionHasErrors([$field => $message]);

    Queue::assertNothingPushed();
})->with([
    'no name' => [['name' => ''], 'name', 'Give the service a name.'],
    'a name with nothing to make an address from' => [['name' => '!!!'], 'name', 'Use at least one letter or number in the name.'],
    'no command' => [['command' => ''], 'command', 'Enter the command to keep running.'],
    'a folder outside its home' => [['folder' => '../etc'], 'folder', "Use a folder inside the service's home, such as code or projects/bot."],
    'more memory than the server has' => [['memory_mb' => 32768], 'memory_mb', 'Pick one of the memory limits listed. This server has no room for more.'],
    'variables that are not KEY=value' => [['variables' => 'nope'], 'variables', 'Line 1 is not KEY=value. Fix it or remove it.'],
    'a token with a space' => [['kind' => 'amp', 'token' => 'two words'], 'token', "That doesn't look like an access token. Copy it again without spaces or line breaks."],
]);

test('only someone who can change the server lets a service reach its local network', function () {
    ['server' => $server, 'owner' => $owner, 'developer' => $developer] = servicePagesSetup();

    $this->actingAs($developer)->post(route('servers.services.store', $server), servicePagesForm(['name' => 'one', 'local_network' => true]));
    $this->actingAs($owner)->post(route('servers.services.store', $server), servicePagesForm(['name' => 'two', 'local_network' => true]));

    expect(Service::query()->where('slug', 'one')->sole()->local_network)->toBeFalse()
        ->and(Service::query()->where('slug', 'two')->sole()->local_network)->toBeTrue();

    $one = Service::query()->where('slug', 'one')->sole();
    $one->forceFill(['status' => ServiceStatus::Ready])->save();
    $this->actingAs($developer)->put(route('servers.services.update', [$server, $one]), ['command' => './bot', 'memory_mb' => 512, 'local_network' => true]);

    expect($one->fresh()->local_network)->toBeFalse();
});

test("a service's page shows where it runs and what it can use", function () {
    ['server' => $server, 'developer' => $developer] = servicePagesSetup();
    $service = Service::factory()->for($server)->amp()->create(['team_id' => $server->team_id, 'name' => 'Amp', 'slug' => 'amp', 'system_user' => 'coresmith-svc-amp', 'created_by' => $developer->id, 'variables' => 'A=1']);

    $this->actingAs($developer)->get(route('servers.services.show', [$server, $service]))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->component('services/Show')
        ->where('service.agent', ['name' => 'Amp', 'awaits_sign_in' => true])
        ->where('service.home', '/home/coresmith-svc-amp')
        ->where('service.runtimes', fn($runtimes) => collect($runtimes)->contains(fn(string $runtime): bool => str_ends_with($runtime, '24.11.1')) && collect($runtimes)->doesntContain(fn(string $runtime): bool => str_ends_with($runtime, '22.21.0')))
        ->where('service.local_network', ['allowed' => false, 'holds' => null, 'names' => [], 'can_change' => false])
        ->where('variables', 'A=1')
        ->where('can', ['update' => true, 'delete' => true, 'logs' => true, 'terminal' => true]));
});

test('someone who can only look never gets the command, since it can hold a token', function () {
    ['server' => $server, 'owner' => $owner] = servicePagesSetup();
    $deployer = User::factory()->create(['current_team_id' => $server->team_id]);
    $server->team->members()->attach($deployer, ['role' => TeamRole::Member->value]);
    $service = Service::factory()->for($server)->create(['team_id' => $server->team_id, 'slug' => 'alerts', 'created_by' => $owner->id, 'command' => './bot --token=hunter2']);

    $this->actingAs($deployer)->get(route('servers.services.show', [$server, $service]))->assertOk()->assertDontSee('hunter2')
        ->assertInertia(fn(AssertableInertia $page) => $page->where('service.command', null)->where('service.folder', null)->where('variables', null));
    $this->actingAs($owner)->get(route('servers.services.show', [$server, $service]))->assertInertia(fn(AssertableInertia $page) => $page->where('service.command', './bot --token=hunter2'));
});

test("a service called Create gets an address of its own, not the form's", function () {
    ['server' => $server, 'owner' => $owner] = servicePagesSetup();

    $this->actingAs($owner)->post(route('servers.services.store', $server), servicePagesForm(['name' => 'Create']))->assertSessionHasNoErrors();

    expect(Service::query()->sole()->slug)->toBe('create-2');
});

test('a refused form keeps its token and variables out of the session', function () {
    ['server' => $server, 'owner' => $owner] = servicePagesSetup();

    $this->actingAs($owner)->post(route('servers.services.store', $server), servicePagesForm(['name' => '', 'token' => 'sgamp_secret', 'variables' => 'A=secret']))->assertSessionHasErrors('name');

    expect(session('_old_input'))->not->toHaveKey('token')->not->toHaveKey('variables');
});

test('a setup or a delete that never finished can be tried again after a while', function (ServiceStatus $status, string $label) {
    ['server' => $server, 'owner' => $owner] = servicePagesSetup();
    $service = Service::factory()->for($server)->create(['team_id' => $server->team_id, 'slug' => 'alerts', 'status' => $status]);

    $this->actingAs($owner)->delete(route('servers.services.destroy', [$server, $service]))->assertStatus(409);

    $this->travel(Service::STUCK_MINUTES + 1)->minutes();

    expect(ServicePresenter::state($service->fresh()))->toBe(['key' => 'failed', 'label' => $label, 'tone' => 'destructive']);
    $this->actingAs($owner)->delete(route('servers.services.destroy', [$server, $service]))->assertRedirect();
    Queue::assertPushed(RemoveService::class, 1);
})->with([
    'a setup' => [ServiceStatus::Installing, 'Not set up'],
    'a delete' => [ServiceStatus::Removing, 'Not deleted'],
]);

test("a service never answers through another server's address or another person's eyes", function () {
    ['server' => $server, 'owner' => $owner, 'developer' => $developer] = servicePagesSetup();
    $service = Service::factory()->for($server)->create(['team_id' => $server->team_id, 'slug' => 'alerts', 'created_by' => $owner->id]);
    $other = Server::factory()->for($server->team)->create(['status' => ServerStatus::Active]);

    $this->actingAs($owner)->get(route('servers.services.show', [$other, 'alerts']))->assertNotFound();
    $this->actingAs($developer)->get(route('servers.services.show', [$server, $service]))->assertNotFound();
    $this->actingAs($developer)->delete(route('servers.services.destroy', [$server, $service]))->assertNotFound();
});

test('starting, stopping and restarting are recorded and run on the server', function () {
    ['server' => $server, 'owner' => $owner] = servicePagesSetup();
    $service = Service::factory()->for($server)->amp()->create(['team_id' => $server->team_id, 'name' => 'amp', 'slug' => 'amp']);

    $this->actingAs($owner)->post(route('servers.services.power', [$server, $service, 'start']))->assertRedirect()->assertSessionHas('success', 'Starting amp.');
    expect($service->fresh())->wanted->toBeTrue()->awaits_sign_in->toBeFalse();

    $this->actingAs($owner)->post(route('servers.services.power', [$server, $service, 'stop']))->assertSessionHas('success', 'Stopping amp. It stays off until you start it.');
    expect($service->fresh()->wanted)->toBeFalse();

    Queue::assertPushed(ChangeService::class, fn(ChangeService $job): bool => $job->action === ServiceAction::Start);
    Queue::assertPushed(ChangeService::class, fn(ChangeService $job): bool => $job->action === ServiceAction::Stop);
    expect(Activity::query()->whereIn('description', ['service_started', 'service_stopped'])->pluck('properties')->pluck('by')->unique()->all())->toBe([$owner->name]);

    $this->actingAs($owner)->post(route('servers.services.power', [$server, $service, 'apply']))->assertNotFound();
});

test('new settings are saved and applied, and a token added later ends the wait for a sign-in', function () {
    ['server' => $server, 'owner' => $owner] = servicePagesSetup();
    $service = Service::factory()->for($server)->amp()->create(['team_id' => $server->team_id, 'slug' => 'amp']);

    $this->actingAs($owner)->put(route('servers.services.update', [$server, $service]), ['command' => "amp --no-tui\n", 'folder' => '/code/', 'memory_mb' => 2048, 'variables' => 'AMP_API_KEY=abc', 'local_network' => true])
        ->assertSessionHas('success', 'Saved.');

    expect($service->fresh())->command->toBe('amp --no-tui')->folder->toBe('code')->memory_mb->toBe(2048)->local_network->toBeTrue()->awaits_sign_in->toBeFalse();
    Queue::assertPushed(ChangeService::class, fn(ChangeService $job): bool => $job->action === ServiceAction::Apply);
});

test('a limit from before the server got smaller can stay, and a new one has to fit', function () {
    ['server' => $server, 'owner' => $owner] = servicePagesSetup();
    $service = Service::factory()->for($server)->create(['team_id' => $server->team_id, 'slug' => 'alerts', 'memory_mb' => 8192]);
    $server->forceFill(['meta' => ['systemd' => 255, 'memory_mb' => 2048]])->save();
    $save = fn(int $memory) => $this->actingAs($owner)->put(route('servers.services.update', [$server, $service]), ['command' => './bot', 'memory_mb' => $memory]);

    $this->actingAs($owner)->get(route('servers.services.show', [$server, $service]))->assertInertia(fn(AssertableInertia $page) => $page->where('memory', fn($options) => collect($options)->pluck('value')->all() === ['256', '512', '1024', '8192']));
    $save(8192)->assertSessionHasNoErrors();
    $save(4096)->assertSessionHasErrors('memory_mb');
});

test('deleting asks the server first and goes back to the list', function () {
    ['server' => $server, 'owner' => $owner] = servicePagesSetup();
    $service = Service::factory()->for($server)->create(['team_id' => $server->team_id, 'name' => 'alerts', 'slug' => 'alerts']);

    $this->actingAs($owner)->delete(route('servers.services.destroy', [$server, $service]))
        ->assertRedirect(route('servers.services.index', $server))
        ->assertSessionHas('success', 'Deleting alerts and everything in its home folder.');

    expect($service->fresh())->status->toBe(ServiceStatus::Removing)->trouble_since->toBeNull();
    Queue::assertPushed(RemoveService::class, fn(RemoveService $job): bool => $job->before === ServiceStatus::Ready);
});

test('a failed setup can be tried again, and a running one cannot', function () {
    ['server' => $server, 'owner' => $owner] = servicePagesSetup();
    $service = Service::factory()->for($server)->create(['team_id' => $server->team_id, 'slug' => 'alerts', 'status' => ServiceStatus::Failed, 'error' => 'No.']);

    $this->actingAs($owner)->post(route('servers.services.retry', [$server, $service]))->assertRedirect();
    expect($service->fresh())->status->toBe(ServiceStatus::Installing)->error->toBeNull();

    $this->actingAs($owner)->post(route('servers.services.retry', [$server, $service]))->assertStatus(409);
    Queue::assertPushed(InstallService::class, 1);
});

test('the log page reads the journal in the background and shows what it has', function () {
    ['server' => $server, 'owner' => $owner] = servicePagesSetup();
    $service = Service::factory()->for($server)->create(['team_id' => $server->team_id, 'slug' => 'alerts']);

    $this->actingAs($owner)->getJson(route('servers.services.logs.lines', [$server, $service]))->assertStatus(202)->assertJsonPath('pending', true);
    Queue::assertPushed(ReadServiceLogs::class, 1);

    Cache::put(ReadServiceLogs::cacheKey($service, new LogQuery), ['read_at' => now()->timestamp, 'error' => null, 'cut' => [], 'entries' => [
        ['id' => 'a', 'at' => 1797847200.0, 'sort' => 1797847200.0, 'source' => 'events', 'process' => null, 'level' => 'info', 'text' => 'Started', 'more' => [], 'request' => null],
        ['id' => 'b', 'at' => 1797847201.0, 'sort' => 1797847201.0, 'source' => 'output', 'process' => null, 'level' => 'error', 'text' => 'Error: no token', 'more' => [], 'request' => null],
    ]], 60);

    $this->actingAs($owner)->getJson(route('servers.services.logs.lines', [$server, $service]))
        ->assertOk()
        ->assertJsonPath('entries.1.text', 'Error: no token')
        ->assertJsonPath('sources', [['key' => 'output', 'label' => 'Output', 'count' => 1], ['key' => 'events', 'label' => 'Starts and stops', 'count' => 1]]);

    $this->actingAs($owner)->getJson(route('servers.services.logs.lines', [$server, $service, 'level' => 'errors']))->assertJsonCount(1, 'entries');
});

test('services are in search, the explorer and the breadcrumb for the people who can see them', function () {
    ['server' => $server, 'owner' => $owner, 'developer' => $developer] = servicePagesSetup();
    $service = Service::factory()->for($server)->create(['team_id' => $server->team_id, 'name' => 'Alerts', 'slug' => 'alerts', 'active_state' => 'active']);

    $this->actingAs($owner)->get(route('servers.services.show', [$server, $service]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('explorer.services.0.name', 'Alerts')
        ->where('explorer.services.0.state.key', 'up')
        ->where('crumbs', fn($crumbs) => collect($crumbs)->pluck('label')->slice(-2)->values()->all() === ['beelink', 'Alerts']));

    $this->actingAs($developer)->get(route('dashboard'))->assertInertia(fn(AssertableInertia $page) => $page->where('explorer.services', []));
});
