<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Jobs\CheckDefaultDomain;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Address\DefaultDomainCheck;
use App\Services\Network\AddressResolver;
use App\Services\Network\ServerAddresses;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

beforeEach(fn() => config(['app.url' => 'https://coresmith.example.net']));

function defaultDomainSettingsMember(Team $team, TeamRole $role): User
{
    $user = User::factory()->create(['current_team_id' => $team->id]);
    $team->members()->attach($user, ['role' => $role->value]);

    return $user->fresh();
}

function defaultDomainSettingsWildcard(array $answers): void
{
    app()->instance(AddressResolver::class, new class($answers) implements AddressResolver
    {
        public function __construct(private readonly array $answers) {}

        public function addresses(string $host): array
        {
            return str_ends_with($host, '.apps.example.com') ? $this->answers : [];
        }
    });
}

test('an owner or admin sets the default domain, it is recorded, and each server gets checked', function (TeamRole $role) {
    Queue::fake();
    $team = Team::factory()->create();

    $this->actingAs(defaultDomainSettingsMember($team, $role))
        ->put(route('settings.default-domain.update'), ['domain' => ' Apps.Example.com. '])
        ->assertSessionHas('success', 'Saved. Checking each server now.');

    expect($team->fresh()->app_domain)->toBe('apps.example.com')
        ->and(Activity::query()->where('description', 'default_domain_changed')->sole()->properties->toArray())->toEqual(['from' => null, 'to' => 'apps.example.com'])
        ->and(Cache::has(CheckDefaultDomain::checkingKey($team)))->toBeTrue();
    Queue::assertPushed(CheckDefaultDomain::class);
})->with([TeamRole::Owner, TeamRole::Admin]);

test('a deployer or developer cannot change it', function (TeamRole $role) {
    $team = Team::factory()->create();

    $this->actingAs(defaultDomainSettingsMember($team, $role))->put(route('settings.default-domain.update'), ['domain' => 'apps.example.com'])->assertForbidden();

    expect($team->fresh()->app_domain)->toBeNull();
})->with([TeamRole::Member, TeamRole::Developer]);

test('a domain that is not a domain, a bare ending, a wildcard or Coresmith\'s own address is refused with what to do', function (string $domain, string $error) {
    $team = Team::factory()->create();

    $this->actingAs(defaultDomainSettingsMember($team, TeamRole::Owner))
        ->put(route('settings.default-domain.update'), ['domain' => $domain])
        ->assertSessionHasErrors(['domain' => $error]);

    expect($team->fresh()->app_domain)->toBeNull();
})->with([
    'not a domain' => ['not a domain', "That doesn't look like a domain. Try apps.example.com."],
    'a public suffix' => ['co.uk', 'co.uk is a domain ending anyone can register under, like com or co.uk. Use a domain you own, like apps.example.com.'],
    'a wildcard' => ['*.example.com', "Leave out the *. at the start. Coresmith puts each app's name in front of the domain."],
    "coresmith's address" => ['coresmith.example.net', "Coresmith answers at coresmith.example.net itself. Use a domain apart from Coresmith's own address."],
    "under coresmith's address" => ['apps.coresmith.example.net', "apps.coresmith.example.net is under Coresmith's own address, coresmith.example.net. Use a domain apart from it."],
]);

test('turning it off clears the domain and the last check', function () {
    $team = Team::factory()->create(['app_domain' => 'apps.example.com']);
    Cache::put(CheckDefaultDomain::cacheKey($team), ['domain' => 'apps.example.com', 'servers' => []]);

    $this->actingAs(defaultDomainSettingsMember($team, TeamRole::Owner))
        ->put(route('settings.default-domain.update'), ['domain' => ''])
        ->assertSessionHas('success', 'Saved.');

    expect($team->fresh()->app_domain)->toBeNull()
        ->and(Cache::has(CheckDefaultDomain::cacheKey($team)))->toBeFalse();
});

test('Coresmith Cloud has no default domain setting, since its apps always get coresmith.app', function () {
    config(['coresmith.edition' => 'cloud']);
    $team = Team::factory()->create(['trial_ends_at' => now()->addDays(10)]);

    $owner = defaultDomainSettingsMember($team, TeamRole::Owner);
    $update = $this->actingAs($owner)->put(route('settings.default-domain.update'), ['domain' => 'apps.example.com']);
    $check = $this->actingAs($owner)->post(route('settings.default-domain.check'));

    expect($update->status())->toBe(404, (string) $update->headers->get('Location'))
        ->and($check->status())->toBe(404, (string) $check->headers->get('Location'))
        ->and($team->fresh()->app_domain)->toBeNull();
});

test("the check reads each of the team's servers and keeps what it found", function () {
    defaultDomainSettingsWildcard(['203.0.113.7']);
    $team = Team::factory()->create(['app_domain' => 'apps.example.com']);
    $addresses = ['ipv4_open' => true, 'ipv6' => [], 'private' => [], 'checked_at' => now()->toIso8601String()];
    Server::factory()->active()->for($team)->create(['name' => 'beelink', 'public_addresses' => ['ipv4' => '203.0.113.7', ...$addresses]]);
    Server::factory()->active()->for($team)->create(['name' => 'hetzner-1', 'public_addresses' => ['ipv4' => '198.51.100.4', ...$addresses]]);
    Cache::put(CheckDefaultDomain::checkingKey($team), true);

    app()->call([new CheckDefaultDomain($team), 'handle']);

    $stored = Cache::get(CheckDefaultDomain::cacheKey($team));

    expect($stored['domain'])->toBe('apps.example.com')
        ->and(array_column($stored['servers'], 'name'))->toBe(['beelink', 'hetzner-1'])
        ->and(array_column($stored['servers'], 'usable'))->toBe([true, false])
        ->and($stored['servers'][1]['lines'][0])->toBe("*.apps.example.com points at beelink, so apps on hetzner-1 can't use it. Give them a domain of their own, or connect Cloudflare in Settings so Coresmith adds each app's record.")
        ->and(Cache::has(CheckDefaultDomain::checkingKey($team)))->toBeFalse();
});

test('a server whose addresses are over an hour old is read again before the check', function () {
    defaultDomainSettingsWildcard([]);
    $team = Team::factory()->create(['app_domain' => 'apps.example.com']);
    $server = Server::factory()->active()->for($team)->create(['host_key_fingerprint' => null, 'public_addresses' => ['ipv4' => '203.0.113.7', 'ipv4_open' => true, 'ipv6' => [], 'private' => [], 'checked_at' => now()->subHours(2)->toIso8601String()]]);
    $transport = (new FakeSSHTransport)->respondTo("echo '== inet6'", "== inet6\n== addresses\n== private\n== direct\n" . json_encode(['address' => '203.0.113.8', 'ports' => ['80' => true, '443' => true]]) . "\n");
    SSHConnectionManager::createTransportUsing(fn() => $transport);

    try {
        app()->call([new CheckDefaultDomain($team), 'handle']);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    expect($server->fresh()->public_addresses['ipv4'])->toBe('203.0.113.8')
        ->and(Cache::get(CheckDefaultDomain::cacheKey($team))['servers'][0]['records'][0]['value'])->toBe('203.0.113.8');
});

test('the General page shows the setting with each server, and starts a check when there is none', function () {
    Queue::fake();
    $team = Team::factory()->create(['app_domain' => 'apps.example.com']);
    $server = Server::factory()->for($team)->create(['name' => 'beelink']);
    $owner = defaultDomainSettingsMember($team, TeamRole::Owner);

    $this->actingAs($owner)->get(route('settings.general'))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('default_domain.domain', 'apps.example.com')
        ->where('default_domain.example', 'blog.apps.example.com')
        ->where('default_domain.can_update', true)
        ->where('default_domain.checking', true)
        ->where('default_domain.servers', []));
    Queue::assertPushed(CheckDefaultDomain::class);

    Cache::put(CheckDefaultDomain::cacheKey($team), ['domain' => 'apps.example.com', 'checked_at' => now()->toIso8601String(), 'servers' => [['id' => (string) $server->id, 'name' => 'beelink', 'usable' => true, 'via' => 'wildcard', 'lines' => ['*.apps.example.com points here.'], 'records' => []]]]);
    Cache::forget(CheckDefaultDomain::checkingKey($team));

    $this->actingAs($owner)->get(route('settings.general'))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('default_domain.checking', false)
        ->where('default_domain.checked', 'now')
        ->where('default_domain.servers.0.name', 'beelink')
        ->where('default_domain.servers.0.usable', true)
        ->where('default_domain.servers.0.lines', ['*.apps.example.com points here.']));
});

test('the General page has no default domain card on Coresmith Cloud', function () {
    config(['coresmith.edition' => 'cloud']);
    $team = Team::factory()->create();

    $this->actingAs(defaultDomainSettingsMember($team, TeamRole::Owner))->get(route('settings.general'))->assertInertia(fn(AssertableInertia $page) => $page->where('default_domain', null));
});

test('the reading helpers keep a server that only has an address Coresmith can reach out of the records', function () {
    $server = Server::factory()->create(['public_addresses' => ['ipv4' => '203.0.113.7', 'ipv4_open' => false, 'ipv6' => ['2001:db8::7'], 'private' => [], 'checked_at' => now()->toIso8601String()]]);

    expect(array_column(DefaultDomainCheck::open($server), 'type'))->toBe(['AAAA'])
        ->and(ServerAddresses::targets($server->public_addresses))->toHaveCount(2);
});
