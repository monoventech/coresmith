<?php

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Jobs\AuditServer;
use App\Jobs\ProvisionServer;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\EncoreBroker;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\ServerLink;
use App\Models\ServerMetric;
use App\Models\ServerTunnel;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use App\Notifications\ServerProvisionedNotification;
use App\Services\Panel\ActivityFeed;
use App\Services\Server\Audit\PreProvisioningAudit;
use App\Services\Server\Audit\ServerAudit;
use App\Services\Server\OsDetector;
use App\Services\Server\ReturningServer;
use App\Services\SSH\HostKeyFingerprint;
use App\Services\SSH\SSHConnectionManager;
use App\Services\Teams\TeamAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakeSSHTransport;

function returningMachine(Team $team, array $attributes = []): Server
{
    return Server::factory()->for($team)->active()->create(['name' => 'forge-01', 'ip_address' => '203.0.113.40', 'ssh_port' => 22, 'host_key_fingerprint' => 'SHA256:the-same-machine', ...$attributes]);
}

function returningAgain(Team $team, array $attributes = []): Server
{
    return Server::factory()->for($team)->create(['name' => 'forge-01', 'ip_address' => '203.0.113.40', 'ssh_port' => 22, 'status' => ServerStatus::Pending, 'host_key_fingerprint' => 'SHA256:the-same-machine', ...$attributes]);
}

function returningProbe(array $users = ['coresmith', 'coresmith-app-shop']): string
{
    return implode("\n", [
        '== ports', 'LISTEN 0 4096 0.0.0.0:22 0.0.0.0:* users:(("sshd",pid=701,fd=3))',
        '== services', 'ssh.service',
        '== users', ...$users,
        '== disk', '41943040',
        '== memory', '4028000',
        '== selinux', '== apparmor', 'Y', '== runtimes', '== managers', '== docker', '== panel', '',
    ]);
}

function returningCheck(Server $server, ?string $probe = null): array
{
    $report = app(PreProvisioningAudit::class)->report($probe ?? returningProbe(), $server);
    ServerAudit::finish($server, $report);

    return collect($report->toArray())->keyBy('key')->all();
}

test('a server the team detached comes back with its apps, databases and services', function () {
    $team = Team::factory()->create();
    $old = returningMachine($team, ['tags' => ['production'], 'region' => 'Falkenstein', 'installed_runtimes' => ['php' => ['8.5.1']], 'meta' => ['installed_databases' => ['postgresql'], 'cpu_cores' => 2]]);
    $shop = Application::factory()->for($team)->for($old)->create(['name' => 'shop', 'slug' => 'shop']);
    Application::factory()->for($team)->for($old)->create(['name' => 'blog', 'slug' => 'blog']);
    $removed = Application::factory()->for($team)->for($old)->create(['name' => 'old', 'slug' => 'old']);
    $removed->delete();
    $database = ManagedDatabase::factory()->for($team)->for($old)->create(['name' => 'shop_db']);
    $service = Service::factory()->for($team)->for($old)->create();
    $deployment = Deployment::factory()->for($shop)->create(['server_id' => $old->id]);
    $metric = ServerMetric::factory()->for($old)->create();
    $member = User::factory()->create();
    $team->members()->attach($member, ['role' => TeamRole::Member->value, 'sees_everything' => false]);
    app(TeamAccess::class)->grant($team, $member, $old);
    $old->delete();

    $new = returningAgain($team);
    $findings = returningCheck($new);

    expect(collect($findings)->where('severity', 'info')->keys()->first())->toBe('returning')
        ->and($findings['returning'])->toMatchArray([
            'severity' => 'info',
            'title' => 'This is forge-01, which your team detached',
            'detail' => "Provisioning keeps what's on it. Its 2 apps, 1 database and 1 service come back here when it finishes.",
        ])
        ->and($new->applications()->count())->toBe(0);

    expect(app(ReturningServer::class)->bringBack($new))->toBe(['applications' => 2, 'databases' => 1, 'services' => 1]);

    $new->refresh();

    expect($new->applications()->orderBy('name')->pluck('name')->all())->toBe(['blog', 'shop'])
        ->and($removed->fresh()->server_id)->toBe($new->id)
        ->and($database->fresh()->server_id)->toBe($new->id)
        ->and($service->fresh()->server_id)->toBe($new->id)
        ->and($deployment->fresh()->server_id)->toBe($new->id)
        ->and($metric->fresh()->server_id)->toBe($new->id)
        ->and($new->tags)->toBe(['production'])
        ->and($new->region)->toBe('Falkenstein')
        ->and($new->installed_runtimes)->toBe(['php' => ['8.5.1']])
        ->and($new->meta)->toMatchArray(['installed_databases' => ['postgresql']])->not->toHaveKey('cpu_cores')
        ->and($member->fresh()->can('view', $new))->toBeTrue()
        ->and(Server::onlyTrashed()->whereKey($old->id)->exists())->toBeTrue();

    $row = app(ActivityFeed::class)->forServer($new)[0];

    expect(implode('', array_column($row['parts'], 'text')))->toBe('forge-01 is back with 2 apps, 1 database and 1 service');
});

test("a returning server brings back the Pub/Sub ports its Encore apps' brokers still listen on, unless the new server holds that port", function () {
    $team = Team::factory()->create();
    $old = returningMachine($team);
    EncoreBroker::query()->create(['server_id' => $old->id, 'repository' => 'github.com/acme/shop', 'branch' => 'main', 'port' => 14150]);
    EncoreBroker::query()->create(['server_id' => $old->id, 'repository' => 'github.com/acme/blog', 'branch' => 'main', 'port' => 14152]);
    $old->delete();

    $new = returningAgain($team);
    EncoreBroker::query()->create(['server_id' => $new->id, 'repository' => 'github.com/acme/docs', 'branch' => 'main', 'port' => 14152]);
    returningCheck($new);
    app(ReturningServer::class)->bringBack($new);

    expect(EncoreBroker::query()->where('server_id', $new->id)->orderBy('port')->get(['repository', 'port'])->toArray())->toBe([['repository' => 'github.com/acme/shop', 'port' => 14150], ['repository' => 'github.com/acme/docs', 'port' => 14152]]);
});

test('a returning server leaves behind a Pub/Sub port for an app the new server already has a broker for', function () {
    $team = Team::factory()->create();
    $old = returningMachine($team);
    EncoreBroker::query()->create(['server_id' => $old->id, 'repository' => 'github.com/acme/shop', 'branch' => 'main', 'port' => 14150]);
    $old->delete();

    $new = returningAgain($team);
    EncoreBroker::query()->create(['server_id' => $new->id, 'repository' => 'github.com/acme/shop', 'branch' => 'main', 'port' => 14154]);
    returningCheck($new);
    app(ReturningServer::class)->bringBack($new);

    expect(EncoreBroker::query()->where('server_id', $new->id)->pluck('port')->all())->toBe([14154])
        ->and(EncoreBroker::query()->where('server_id', $old->id)->pluck('port')->all())->toBe([14150]);
});

test('what the new server was given wins over what the old one had', function () {
    $team = Team::factory()->create();
    $owner = User::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $old = returningMachine($team, ['tags' => ['old'], 'region' => 'Old']);
    Application::factory()->for($team)->for($old)->create(['slug' => 'shop']);
    app(TeamAccess::class)->grant($team, $owner, $old);
    $old->delete();

    $new = returningAgain($team, ['tags' => ['new'], 'region' => 'New']);
    $kept = Application::factory()->for($team)->for($new)->create(['slug' => 'shop']);
    app(TeamAccess::class)->grant($team, $owner, $new);
    returningCheck($new);

    expect(app(ReturningServer::class)->bringBack($new))->toBe(['applications' => 0, 'databases' => 0, 'services' => 0])
        ->and($new->fresh()->tags)->toBe(['new'])
        ->and($new->fresh()->region)->toBe('New')
        ->and($new->applications()->pluck('id')->all())->toBe([$kept->id]);
});

test('a machine detached twice brings back what each time left behind', function () {
    $team = Team::factory()->create();
    $first = returningMachine($team);
    Application::factory()->for($team)->for($first)->create(['name' => 'first shop', 'slug' => 'shop']);
    Application::factory()->for($team)->for($first)->create(['name' => 'blog', 'slug' => 'blog']);
    $first->delete();
    $this->travel(5)->minutes();
    $second = returningMachine($team);
    Application::factory()->for($team)->for($second)->create(['name' => 'second shop', 'slug' => 'shop']);
    $second->delete();

    $new = returningAgain($team);

    expect(returningCheck($new)['returning']['detail'])->toContain('Its 2 apps come back')
        ->and(app(ReturningServer::class)->bringBack($new)['applications'])->toBe(2)
        ->and($new->applications()->orderBy('name')->pluck('name')->all())->toBe(['blog', 'second shop']);
});

test('the same machine is recognised at a new address by its host key, and at the same address with a new key', function (array $now) {
    $team = Team::factory()->create();
    $old = returningMachine($team);
    Application::factory()->for($team)->for($old)->create();
    $old->delete();

    expect(returningCheck(returningAgain($team, $now)))->toHaveKey('returning');
})->with([
    'a new address and port' => [['ip_address' => '198.51.100.7', 'ssh_port' => 2222]],
    'a new host key' => [['host_key_fingerprint' => 'SHA256:regenerated']],
]);

test('nothing comes back to a different machine, another team or a server that was wiped', function () {
    $team = Team::factory()->create();
    $old = returningMachine($team);
    $application = Application::factory()->for($team)->for($old)->create();
    $old->delete();
    $other = returningAgain($team, ['ip_address' => '198.51.100.7', 'host_key_fingerprint' => 'SHA256:other']);
    $elsewhere = returningAgain(Team::factory()->create());
    $wiped = returningAgain($team, ['host_key_fingerprint' => 'SHA256:rebuilt']);

    expect(returningCheck($other))->not->toHaveKey('returning')
        ->and(returningCheck($other)['user_coresmith']['severity'])->toBe('blocker')
        ->and(returningCheck($elsewhere))->not->toHaveKey('returning')
        ->and(returningCheck($wiped, returningProbe([])))->not->toHaveKey('returning');

    foreach ([$other, $elsewhere, $wiped] as $server) {
        expect(app(ReturningServer::class)->bringBack($server))->toBe([]);
    }

    expect($application->fresh()->server_id)->toBe($old->id);
});

test('the check never asks to stop what Coresmith itself left running there', function () {
    $team = Team::factory()->create();
    $old = returningMachine($team);
    $old->delete();
    $running = str_replace(
        ['== services', 'ssh.service'],
        ['LISTEN 0 4096 *:80 *:* users:(("caddy",pid=900,fd=7))' . "\n" . 'LISTEN 0 4096 *:443 *:* users:(("caddy",pid=900,fd=8))' . "\n" . 'LISTEN 0 511 127.0.0.1:8001 0.0.0.0:* users:(("node",pid=950,fd=9))' . "\n== services", "ssh.service\ncaddy.service\nphp8.5-fpm.service"],
        returningProbe(),
    );
    $findings = returningCheck(returningAgain($team), $running);

    expect(collect($findings)->whereIn('severity', ['blocker', 'warning'])->keys()->all())->toBe(['app_users'])
        ->and($findings['ports_coresmith'])->toMatchArray([
            'title' => 'Coresmith holds ports 80 and 443',
            'detail' => 'It has served the apps here since your team set this server up. Provisioning restarts it once, then it goes on serving them.',
        ])
        ->and(returningCheck(returningAgain($team, ['ip_address' => '198.51.100.7', 'host_key_fingerprint' => 'SHA256:other']), $running)['port_80']['severity'])->toBe('blocker');
});

test('a machine that only runs apps and one that also runs Coresmith are never mixed up', function () {
    $team = Team::factory()->create();
    $old = returningMachine($team);
    Application::factory()->for($team)->for($old)->create();
    $old->delete();

    expect(returningCheck(returningAgain($team, ['runs_coresmith' => true])))->not->toHaveKey('returning');

    $machine = returningMachine($team, ['runs_coresmith' => true, 'host_key_fingerprint' => 'SHA256:coresmiths']);
    Application::factory()->for($team)->for($machine)->create();
    $tunnel = ServerTunnel::query()->create(['server_id' => $machine->id, 'state' => ServerTunnel::OPEN]);
    $machine->delete();
    $again = returningAgain($team, ['runs_coresmith' => true, 'host_key_fingerprint' => 'SHA256:coresmiths']);

    expect(returningCheck($again)['returning']['detail'])->toContain('Its 1 app comes back here')
        ->and(app(ReturningServer::class)->bringBack($again)['applications'])->toBe(1)
        ->and($tunnel->fresh()->server_id)->toBe($again->id);
});

test('provisioning brings them back before it says the server is ready', function () {
    Notification::fake();
    $team = Team::factory()->create();
    $owner = User::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $key = HostKeyFingerprint::fromPublicKey(FakeSSHTransport::HOST_KEY);
    $old = returningMachine($team, ['host_key_fingerprint' => $key]);
    $application = Application::factory()->for($team)->for($old)->create();
    $old->delete();
    $new = returningAgain($team, ['host_key_fingerprint' => $key]);
    $transport = (new FakeSSHTransport)
        ->respondTo('echo reachable || echo blocked', "blocked\n", 0)
        ->respondTo('echo open || echo closed', "closed\n", 0)
        ->respondTo('sshd -T', "permitrootlogin without-password\npasswordauthentication no\nkbdinteractiveauthentication no\n", 0)
        ->respondTo('base64 -d', returningProbe(), 0);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        (new AuditServer($new))->handle(app(SSHConnectionManager::class), app(PreProvisioningAudit::class));
        $provisioning = (new FakeSSHTransport)
            ->respondTo('echo reachable || echo blocked', "blocked\n", 0)
            ->respondTo('echo open || echo closed', "closed\n", 0)
            ->respondTo('sshd -T', "permitrootlogin without-password\npasswordauthentication no\nkbdinteractiveauthentication no\n", 0)
            ->queueResult("ID=ubuntu\nVERSION_ID=\"24.04\"\n", 0);
        SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $provisioning);
        (new ProvisionServer($new->fresh()))->handle(app(SSHConnectionManager::class), new OsDetector);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    expect($new->fresh()->status)->toBe(ServerStatus::Active)
        ->and($application->fresh()->server_id)->toBe($new->id);

    Notification::assertSentTo($owner, ServerProvisionedNotification::class, function (ServerProvisionedNotification $notification) use ($owner): bool {
        expect($notification->toMail($owner)->introLines[0])->toEndWith('Back on it: 1 app.');

        return true;
    });
});

test('a server others reach over a link comes back at the same private address, with its links', function () {
    $team = Team::factory()->create();
    $old = returningMachine($team, ['link_address' => '10.206.0.1', 'link_key' => 'LINKKEY=']);
    $apps = Server::factory()->for($team)->create();
    $link = ServerLink::query()->create(['database_server_id' => $old->id, 'app_server_id' => $apps->id, 'state' => ServerLink::LINKED]);
    $old->delete();

    $new = returningAgain($team);
    returningCheck($new);
    app(ReturningServer::class)->bringBack($new);

    expect($new->fresh()->only(['link_address', 'link_key']))->toBe(['link_address' => '10.206.0.1', 'link_key' => 'LINKKEY='])
        ->and($link->fresh()->database_server_id)->toBe($new->id)
        ->and(Server::withTrashed()->find($old->id)->link_address)->toBeNull();
});

test('every table that names a server follows it back', function () {
    $named = [];

    foreach (Schema::getTables(DB::connection()->getDriverName() === 'mysql' ? DB::connection()->getDatabaseName() : null) as $table) {
        foreach (Schema::getColumnListing($table['name']) as $column) {
            if (preg_match('/(^|_)server_id$/', $column) === 1 && $column !== 'provider_server_id') {
                $named[$table['name']][] = $column;
            }
        }
    }

    $follows = array_map(array_keys(...), ReturningServer::FOLLOWS);
    ksort($named);
    ksort($follows);

    expect(array_map(fn(array $columns): array => collect($columns)->sort()->values()->all(), $named))->toBe(array_map(fn(array $columns): array => collect($columns)->sort()->values()->all(), $follows));
});

test('a server that came back can be detached and brought back again', function () {
    $team = Team::factory()->create();
    $old = returningMachine($team);
    $application = Application::factory()->for($team)->for($old)->create();
    $metric = ServerMetric::factory()->for($old)->create();
    $old->delete();

    foreach (range(1, 2) as $time) {
        $this->travel($time)->hours();
        $new = returningAgain($team);
        returningCheck($new);
        app(ReturningServer::class)->bringBack($new);

        expect($application->fresh()->server_id)->toBe($new->id)
            ->and($metric->fresh()->server_id)->toBe($new->id);

        $new->delete();
    }
});
