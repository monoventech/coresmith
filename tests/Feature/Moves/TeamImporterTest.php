<?php

declare(strict_types=1);

use App\Enums\DatabaseAccess;
use App\Enums\DatabaseType;
use App\Enums\PoolMode;
use App\Enums\RedisRole;
use App\Enums\ServerStatus;
use App\Enums\SourceProviderType;
use App\Enums\TeamRole;
use App\Jobs\TakeOverServer;
use App\Models\Application;
use App\Models\ApplicationBucket;
use App\Models\DatabaseEngine;
use App\Models\DatabaseReplica;
use App\Models\EncoreBroker;
use App\Models\GitHubApp;
use App\Models\ManagedDatabase;
use App\Models\MoveCode;
use App\Models\PackageCredential;
use App\Models\Server;
use App\Models\ServerLink;
use App\Models\SourceProvider;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Services\Deployment\AppSettings;
use App\Services\Git\GitHub\ApplicationRelinker;
use App\Services\Links\ServerLinks;
use App\Services\Moves\MoveCodes;
use App\Services\Moves\TeamImporter;
use App\Services\SSH\KeyPairGenerator;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

function teamImporterPayload(array $overrides = []): array
{
    $web = (new KeyPairGenerator)->generate('cloud-web');
    $db = (new KeyPairGenerator)->generate('cloud-db');

    return array_replace([
        'id' => 'b2b0c0de-0000-4000-8000-000000000001',
        'made_at' => '2026-11-08T12:00:00+00:00',
        'from' => 'https://app.coresmith.io',
        'team' => ['name' => 'Acme', 'slug' => 'acme'],
        'members' => [['email' => 'ada@acme.test', 'role' => 'admin'], ['email' => 'lin@acme.test', 'role' => 'member']],
        'cloud_providers' => [['ref' => 'cp1', 'type' => 'hetzner', 'name' => 'Hetzner', 'account_label' => 'acme', 'api_token' => 'hetzner-token-moves', 'verified_at' => '2026-11-01T10:00:00+00:00']],
        'servers' => [
            ['ref' => 's1', 'cloud_provider' => 'cp1', 'name' => 'web-01', 'ip_address' => '203.0.113.10', 'ssh_port' => 22, 'ssh_user' => 'root', 'ssh_private_key' => $web->privateKey, 'ssh_public_key' => $web->publicKey, 'host_key_fingerprint' => 'SHA256:WebWebWebWebWebWebWebWebWebWebWebWebWebWebW', 'os_name' => 'ubuntu', 'os_version' => '24.04', 'provisioning_phase' => 8, 'installed_runtimes' => ['php' => ['8.5.5']], 'meta' => ['cpu_cores' => 2], 'audit_logging_enabled' => true, 'environment' => 'Production', 'region' => 'fsn1', 'booted_at' => null, 'provider_server_id' => '4711', 'provider_size' => 'cx22', 'provider_image' => 'ubuntu-24.04', 'provider_monthly_cost' => '4.35', 'provider_currency' => 'EUR'],
            ['ref' => 's2', 'cloud_provider' => null, 'name' => 'db-01', 'ip_address' => '203.0.113.11', 'ssh_port' => 2222, 'ssh_user' => 'root', 'ssh_private_key' => $db->privateKey, 'ssh_public_key' => $db->publicKey, 'host_key_fingerprint' => 'SHA256:DbkDbkDbkDbkDbkDbkDbkDbkDbkDbkDbkDbkDbkDbkD', 'os_name' => 'ubuntu', 'os_version' => '24.04', 'provisioning_phase' => 8, 'installed_runtimes' => [], 'meta' => null, 'audit_logging_enabled' => false, 'environment' => null, 'region' => null, 'booted_at' => null, 'provider_server_id' => null, 'provider_size' => null, 'provider_image' => null, 'provider_monthly_cost' => null, 'provider_currency' => null],
        ],
        'source_providers' => [
            ['ref' => 'gh', 'type' => 'github_app', 'name' => 'Acme on GitHub', 'custom_host' => null],
            ['ref' => 'gl', 'type' => 'gitlab', 'name' => 'Acme on GitLab', 'custom_host' => null],
            ['ref' => 'cu', 'type' => 'custom', 'name' => 'Our Gitea', 'custom_host' => null],
        ],
        'applications' => [
            ['ref' => 'a1', 'server' => 's1', 'source_provider' => 'gh', 'name' => 'site', 'slug' => 'acme-site', 'type' => 'php', 'framework' => 'laravel', 'repository_url' => 'https://github.com/acme/site', 'repository_id' => '123456', 'env_variables' => "APP_KEY=base64:secret-site\nDB_PASSWORD=site-db-password", 'system_user' => 'coresmith-app-site', 'base_port' => 8100, 'php_version' => '8.5.5', 'processes' => [['name' => 'queue', 'command' => 'php artisan queue:work']], 'cron_jobs' => [['command' => 'php artisan schedule:run', 'schedule' => '* * * * *']], 'additional_domains' => ['www.acme.test'], 'current_release' => '20261108-1200', 'status' => 'active', 'deploy_key_private' => null, 'deploy_key_public' => null, 'running_env' => "APP_KEY=base64:secret-site\nDB_PASSWORD=site-db-password\n", 'dead_settings' => null, 'settings_at' => '2026-11-08T11:00:00+00:00'],
            ['ref' => 'a2', 'server' => 's1', 'source_provider' => 'gl', 'name' => 'api', 'slug' => 'acme-api', 'type' => 'php', 'framework' => 'laravel', 'repository_url' => 'https://gitlab.com/acme/api', 'repository_id' => '42', 'env_variables' => null, 'system_user' => 'coresmith-app-api', 'base_port' => 8120, 'php_version' => '8.5.5', 'status' => 'active'],
            ['ref' => 'a3', 'server' => 's1', 'source_provider' => 'cu', 'name' => 'docs', 'slug' => 'acme-docs', 'type' => 'php', 'framework' => 'laravel', 'repository_url' => 'git@git.example.org:acme/docs.git', 'system_user' => 'coresmith-app-docs', 'base_port' => 8140, 'php_version' => '8.5.5', 'status' => 'active', 'deploy_key_private' => "-----BEGIN OPENSSH PRIVATE KEY-----\ndocs-deploy-key\n-----END OPENSSH PRIVATE KEY-----", 'deploy_key_public' => 'ssh-ed25519 AAAAdocs'],
        ],
        'webhook_endpoints' => [['application' => 'a1', 'secret' => 'hook-secret-moves', 'provider' => 'github', 'active' => true]],
        'databases' => [['server' => 's2', 'type' => 'mysql', 'name' => 'acme', 'db_user' => 'acme', 'db_password' => 'database-password-moves', 'credentials_shown_at' => '2026-10-01 09:30:00', 'host' => '127.0.0.1', 'port' => 3306, 'status' => 'active', 'privilege_level' => 'full', 'extensions' => [], 'is_external' => false, 'last_offsite_at' => null, 'last_offsite_key' => null, 'last_offsite_error' => null]],
        'backup_destination' => ['endpoint' => 'https://s3.eu-central-1.amazonaws.com', 'region' => 'eu-central-1', 'bucket' => 'acme-backups', 'prefix' => 'nightly', 'access_key_id' => 'AKIAMOVES', 'secret_access_key' => 's3-secret-moves', 'path_style' => false, 'last_run_at' => null],
    ], $overrides);
}

function teamImporterCode(User $owner): MoveCode
{
    return app(MoveCodes::class)->create($owner);
}

function teamImporterRefusal(array $payload, MoveCode $code, User $owner): string
{
    try {
        app(TeamImporter::class)->import($payload, $code, $owner);
    } catch (ValidationException $e) {
        return (string) collect($e->errors())->flatten()->first();
    }

    throw new RuntimeException('Expected the import to be refused.');
}

beforeEach(function () {
    Queue::fake([TakeOverServer::class]);
    Notification::fake();
});

test('importing recreates the team with its servers waiting to be taken over', function () {
    $owner = User::factory()->create(['email' => 'owner@acme.test']);
    $code = teamImporterCode($owner);
    $payload = teamImporterPayload();

    $team = app(TeamImporter::class)->import($payload, $code, $owner);
    $web = $team->servers()->where('name', 'web-01')->first();
    $site = $team->applications()->where('slug', 'acme-site')->first();

    expect($team->name)->toBe('Acme')
        ->and($team->slug)->toBe('acme')
        ->and($team->owner_id)->toBe($owner->id)
        ->and($team->members()->whereKey($owner->id)->first()?->pivot->role)->toBe(TeamRole::Owner->value)
        ->and($owner->fresh()->current_team_id)->toBe($team->id)
        ->and($team->servers()->count())->toBe(2)
        ->and($web->status)->toBe(ServerStatus::Moving)
        ->and($web->takeover)->toMatchArray(['state' => 'waiting', 'cloud_key' => $payload['servers'][0]['ssh_public_key'], 'attempts' => 0])
        ->and($web->ssh_private_key)->toBe($payload['servers'][0]['ssh_private_key'])
        ->and($web->getRawOriginal('ssh_private_key'))->not->toContain('PRIVATE KEY')
        ->and($web->cloudProvider?->name)->toBe('Hetzner')
        ->and($web->cloudProvider?->api_token)->toBe('hetzner-token-moves')
        ->and($web->provider_server_id)->toBe('4711')
        ->and($web->host_key_fingerprint)->toBe('SHA256:WebWebWebWebWebWebWebWebWebWebWebWebWebWebW')
        ->and($team->servers()->where('name', 'db-01')->first()->ssh_port)->toBe(2222)
        ->and($site->server_id)->toBe($web->id)
        ->and($site->env_variables)->toContain('DB_PASSWORD=site-db-password')
        ->and($site->getRawOriginal('running_env'))->not->toContain('site-db-password')
        ->and(app(AppSettings::class)->outdated($site))->toBeFalse()
        ->and($site->processes)->toBe([['name' => 'queue', 'command' => 'php artisan queue:work']])
        ->and($site->current_release)->toBe('20261108-1200')
        ->and($site->system_user)->toBe('coresmith-app-site')
        ->and($site->webhookEndpoints()->first()?->secret)->toBe('hook-secret-moves')
        ->and($team->applications()->where('slug', 'acme-docs')->first()->deploy_key_private)->toContain('docs-deploy-key')
        ->and(ManagedDatabase::query()->where('team_id', $team->id)->first()?->db_password)->toBe('database-password-moves')
        ->and(ManagedDatabase::query()->where('team_id', $team->id)->first()?->credentials_shown_at?->toDateTimeString())->toBe('2026-10-01 09:30:00')
        ->and(ManagedDatabase::query()->where('team_id', $team->id)->first()?->server_id)->toBe($team->servers()->where('name', 'db-01')->first()->id)
        ->and($team->backupDestination?->secret_access_key)->toBe('s3-secret-moves')
        ->and($code->fresh()->imported_at)->not->toBeNull()
        ->and($code->fresh()->team_id)->toBe($team->id)
        ->and($code->fresh()->secret_key)->toBeNull()
        ->and($code->fresh()->file)->toBeNull();

    Queue::assertPushed(TakeOverServer::class, 2);
});

test('an app picked from GitLab arrives asking for GitLab to be connected again, since its webhook still points at the old address', function () {
    $owner = User::factory()->create(['email' => 'owner@acme.test']);

    $team = app(TeamImporter::class)->import(teamImporterPayload(), teamImporterCode($owner), $owner);

    expect($team->applications()->where('slug', 'acme-api')->first()->repository_link_error)
        ->toBe('This app moved here from another Coresmith, so GitLab still sends its pushes there. Connect GitLab again in Settings, Git, then select Try again.')
        ->and($team->applications()->where('slug', 'acme-site')->first()->repository_link_error)->toBeNull();
});

test('a Redis of its own keeps its memory limit and what it holds, and one from an older file takes the defaults', function () {
    $owner = User::factory()->create(['email' => 'owner@acme.test']);
    $redis = ['server' => 's2', 'type' => 'redis', 'name' => 'acme_cache', 'db_user' => null, 'db_password' => 'redis-password-moves', 'credentials_shown_at' => null, 'host' => '127.0.0.1', 'port' => 6380, 'status' => 'active', 'privilege_level' => 'standard', 'extensions' => [], 'is_external' => false, 'last_offsite_at' => null, 'last_offsite_key' => null, 'last_offsite_error' => null];
    $older = [...$redis, 'name' => 'acme_jobs', 'port' => 6381];

    $team = app(TeamImporter::class)->import(teamImporterPayload(['databases' => [[...$redis, 'redis_role' => 'cache', 'max_memory_mb' => 300], $older]]), teamImporterCode($owner), $owner);
    $cache = ManagedDatabase::query()->where('team_id', $team->id)->where('name', 'acme_cache')->sole();
    $jobs = ManagedDatabase::query()->where('team_id', $team->id)->where('name', 'acme_jobs')->sole();

    expect($cache->redisRole())->toBe(RedisRole::Cache)
        ->and($cache->max_memory_mb)->toBe(300)
        ->and($jobs->redisRole())->toBe(RedisRole::Mixed)
        ->and($jobs->max_memory_mb)->toBeNull();
});

test('apps stay connected to their databases, across servers too, and an older file connects none', function () {
    $owner = User::factory()->create(['email' => 'owner@acme.test']);
    $payload = teamImporterPayload();
    $payload['servers'][1] += ['link_address' => '10.206.0.7', 'link_key' => 'LINKKEY='];
    $payload['databases'][] = [...$payload['databases'][0], 'name' => 'shop', 'db_user' => 'shop', 'applications' => ['a1', 'gone']];

    $team = app(TeamImporter::class)->import($payload, teamImporterCode($owner), $owner);
    $shop = $team->databases()->where('name', 'shop')->sole();

    expect($shop->applications->pluck('name')->all())->toBe(['site'])
        ->and($shop->server->only(['link_address', 'link_key']))->toBe(['link_address' => '10.206.0.7', 'link_key' => 'LINKKEY='])
        ->and($team->databases()->where('name', 'acme')->sole()->applications)->toBeEmpty();

    app(ServerLinks::class)->sweep();
    expect(ServerLink::query()->count())->toBe(0);

    $team->servers()->update(['status' => ServerStatus::Active]);
    app(ServerLinks::class)->sweep();
    expect(ServerLink::query()->sole()->databaseServer->name)->toBe('db-01');
});

test('a test copy still knows its source after a move, and one whose source stayed behind says it is gone', function () {
    $owner = User::factory()->create(['email' => 'owner@acme.test']);
    $payload = teamImporterPayload();
    $hides = [['schema' => null, 'table' => 'users', 'column' => 'email', 'as' => 'email']];
    $branch = fn(string $of): array => ['of' => $of, 'of_name' => 'acme', 'from' => 'newest', 'hides' => $hides, 'made_at' => '2026-12-18T10:00:00+00:00', 'refreshed_at' => null];
    $payload['databases'][0]['ref'] = '01kold0000000000000000acme';
    $payload['databases'][] = [...$payload['databases'][0], 'ref' => '01kold000000000000000copy1', 'name' => 'acme_test', 'db_user' => 'acme_test', 'branch' => $branch('01kold0000000000000000acme')];
    $payload['databases'][] = [...$payload['databases'][0], 'ref' => '01kold000000000000000copy2', 'name' => 'old_test', 'db_user' => 'old_test', 'branch' => $branch('01kold00000000000000000gone')];

    $team = app(TeamImporter::class)->import($payload, teamImporterCode($owner), $owner);
    $source = $team->databases()->where('name', 'acme')->sole();
    $copy = $team->databases()->where('name', 'acme_test')->sole();
    $orphan = $team->databases()->where('name', 'old_test')->sole();

    expect($copy->testCopySource()?->is($source))->toBeTrue()->and($copy->branch['hides'])->toEqual($hides)->and($copy->branch['of_name'])->toBe('acme')
        ->and($source->testCopies()->pluck('name')->all())->toBe(['acme_test'])
        ->and($orphan->isTestCopy())->toBeTrue()->and($orphan->testCopySource())->toBeNull()
        ->and($source->isTestCopy())->toBeFalse();
});

test('a test copy whose branch in the file is not valid stops the import, and one moved while shut stays shut', function (array $branch, ?string $refused) {
    $owner = User::factory()->create(['email' => 'owner@acme.test']);
    $payload = teamImporterPayload();
    $payload['databases'][0]['ref'] = '01kold0000000000000000acme';
    $payload['databases'][] = [...$payload['databases'][0], 'ref' => '01kold000000000000000copy1', 'name' => 'acme_test', 'db_user' => 'acme_test', 'branch' => ['of' => '01kold0000000000000000acme', 'of_name' => 'acme', 'from' => 'newest', 'hides' => [], 'made_at' => '2026-12-18T10:00:00+00:00', 'refreshed_at' => null, ...$branch]];

    if ($refused !== null) {
        expect(teamImporterRefusal($payload, teamImporterCode($owner), $owner))->toBe($refused);

        return;
    }

    $copy = app(TeamImporter::class)->import($payload, teamImporterCode($owner), $owner)->databases()->where('name', 'acme_test')->sole();
    expect($copy->restoring())->toBeTrue()->and($copy->testCopySource()?->name)->toBe('acme');
})->with([
    'a name that is not a name' => [['of_name' => ['acme']], "The acme_test database's settings in the file aren't valid. Download the move file again."],
    'a time that is not a time' => [['made_at' => 'yesterday-ish'], "The acme_test database's settings in the file aren't valid. Download the move file again."],
    'a way of hiding that does not exist' => [['hides' => [['table' => 'users', 'column' => 'email', 'as' => 'blur']]], "The acme_test database's settings in the file aren't valid. Download the move file again."],
    'shut while it filled' => [['filling' => true], null],
]);

test('a replica goes on following for the moved team', function () {
    $owner = User::factory()->create(['email' => 'owner@acme.test']);
    $team = app(TeamImporter::class)->import(teamImporterPayload(['replicas' => [['server' => 's2', 'replica_server' => 's1', 'type' => 'postgresql', 'state' => 'following', 'password' => 'ReplicaPasswordThatMoves1', 'major' => 18, 'bytes' => 1024, 'copied_at' => '2026-12-16T10:00:00Z', 'switched_at' => null]]]), teamImporterCode($owner), $owner);

    $replica = DatabaseReplica::query()->sole();
    expect($replica->server->name)->toBe('db-01')
        ->and($replica->replicaServer->name)->toBe('web-01')
        ->and($replica->server->team_id)->toBe($team->id)
        ->and($replica->only(['state', 'password', 'major']))->toBe(['state' => 'following', 'password' => 'ReplicaPasswordThatMoves1', 'major' => 18]);
});

test('connection pooling comes with its database, so apps keep the port they use', function () {
    $owner = User::factory()->create(['email' => 'owner@acme.test']);
    $database = ['server' => 's2', 'type' => 'postgresql', 'name' => 'shop', 'db_user' => 'shop', 'db_password' => 'database-password-moves', 'credentials_shown_at' => null, 'host' => '127.0.0.1', 'port' => 5432, 'status' => 'active', 'privilege_level' => 'standard', 'extensions' => [], 'is_external' => false, 'last_offsite_at' => null, 'last_offsite_key' => null, 'last_offsite_error' => null];

    $team = app(TeamImporter::class)->import(teamImporterPayload(['databases' => [[...$database, 'pool' => ['mode' => 'transaction', 'size' => 12, 'state' => 'on', 'switched_at' => '2026-12-16T10:00:00Z']]]]), teamImporterCode($owner), $owner);

    $moved = $team->databases()->sole();
    expect($moved->pool->only(['mode', 'size', 'state', 'changing', 'error']))->toBe(['mode' => PoolMode::Transaction, 'size' => 12, 'state' => 'on', 'changing' => false, 'error' => null])
        ->and($moved->pool->switched_at)->toBeNull()
        ->and($moved->portForApps())->toBe(6432);
});

test("a database's other users and saved queries come with it, and an older file has none", function () {
    $owner = User::factory()->create(['email' => 'owner@acme.test']);
    $older = ['server' => 's2', 'type' => 'postgresql', 'name' => 'acme', 'db_user' => 'acme', 'db_password' => 'database-password-moves', 'credentials_shown_at' => null, 'host' => '127.0.0.1', 'port' => 5432, 'status' => 'active', 'privilege_level' => 'standard', 'extensions' => [], 'is_external' => false, 'last_offsite_at' => null, 'last_offsite_key' => null, 'last_offsite_error' => null];

    $team = app(TeamImporter::class)->import(teamImporterPayload(['databases' => [[...$older, 'name' => 'shop', 'db_user' => 'shop', 'users' => [['name' => 'analytics', 'access' => 'read', 'password' => 'analytics-moves']], 'queries' => [['name' => 'Orders', 'sql' => 'SELECT * FROM orders;']]], $older]]), teamImporterCode($owner), $owner);

    expect($team->databases()->where('name', 'shop')->sole()->extraUsers->map->only(['name', 'access', 'password'])->all())->toBe([['name' => 'analytics', 'access' => DatabaseAccess::Read, 'password' => 'analytics-moves']])
        ->and($team->databases()->where('name', 'shop')->sole()->savedQueries->map->only(['name', 'sql'])->all())->toBe([['name' => 'Orders', 'sql' => 'SELECT * FROM orders;']])
        ->and($team->databases()->where('name', 'acme')->sole()->extraUsers)->toBeEmpty()
        ->and($team->databases()->where('name', 'acme')->sole()->savedQueries)->toBeEmpty();
});

test('what is known about a database engine comes along, so an old version it keeps can still go', function () {
    $owner = User::factory()->create(['email' => 'owner@acme.test']);
    $payload = teamImporterPayload();
    $payload['servers'][1]['engines'] = [['type' => 'postgresql', 'memory_mb' => 2048, 'max_connections' => 200, 'suggested' => false, 'version' => '18.1', 'starts_on' => null, 'restarts_itself' => true, 'isolated' => true, 'upgrade' => ['state' => 'done', 'from' => 17, 'to' => 18, 'kept' => 17, 'kept_until' => '2026-12-24T10:00:00+00:00', 'error' => 'made up', 'by' => 'someone'], 'trouble' => 'down']];

    $team = app(TeamImporter::class)->import($payload, teamImporterCode($owner), $owner);

    $engine = DatabaseEngine::query()->sole();
    expect($engine->server->name)->toBe('db-01')
        ->and($engine->server->team_id)->toBe($team->id)
        ->and($engine->only(['type', 'memory_mb', 'max_connections', 'suggested', 'version', 'restarts_itself', 'isolated', 'trouble']))->toBe(['type' => DatabaseType::Postgresql, 'memory_mb' => 2048, 'max_connections' => 200, 'suggested' => false, 'version' => '18.1', 'restarts_itself' => true, 'isolated' => true, 'trouble' => null])
        ->and($engine->upgrade)->toEqual(['state' => 'done', 'from' => 17, 'to' => 18, 'kept' => 17, 'kept_until' => '2026-12-24T10:00:00+00:00']);
});

test("a server's Pub/Sub ports come back with it, and any Coresmith wouldn't give out are left behind", function () {
    $owner = User::factory()->create(['email' => 'owner@acme.test']);
    $payload = teamImporterPayload();
    $payload['servers'][1]['encore_brokers'] = [
        ['repository' => 'github.com/acme/shop', 'branch' => 'main', 'port' => 14152],
        ['repository' => 'github.com/acme/shop', 'branch' => 'staging', 'port' => 14153],
        ['repository' => 'github.com/acme/blog', 'branch' => 'main', 'port' => 22],
        ['repository' => ['github.com/acme/x'], 'branch' => 'main', 'port' => 14154],
    ];

    app(TeamImporter::class)->import($payload, teamImporterCode($owner), $owner);

    expect(EncoreBroker::query()->with('server')->get()->map(fn(EncoreBroker $broker): array => [$broker->server->name, $broker->repository, $broker->branch, $broker->port])->all())->toBe([['db-01', 'github.com/acme/shop', 'main', 14152]]);
});

test('teammates are invited with their roles and the importer is not', function () {
    $owner = User::factory()->create(['email' => 'ada@acme.test']);

    $team = app(TeamImporter::class)->import(teamImporterPayload(), teamImporterCode($owner), $owner);

    expect(TeamInvitation::query()->where('team_id', $team->id)->orderBy('email')->get(['email', 'role'])->map(fn(TeamInvitation $invitation): array => [$invitation->email, $invitation->role->value])->all())
        ->toBe([['lin@acme.test', 'member']]);
});

test('a teammate who saw only what was shared is invited the same way, and one from before this was recorded sees everything', function () {
    $owner = User::factory()->create(['email' => 'owner@acme.test']);
    $payload = teamImporterPayload(['members' => [['email' => 'ada@acme.test', 'role' => 'admin'], ['email' => 'lin@acme.test', 'role' => 'member', 'sees_everything' => false]]]);

    $team = app(TeamImporter::class)->import($payload, teamImporterCode($owner), $owner);

    expect(TeamInvitation::query()->where('team_id', $team->id)->orderBy('email')->pluck('sees_everything', 'email')->all())
        ->toBe(['ada@acme.test' => true, 'lin@acme.test' => false]);
});

test('apps on coresmith cloud\'s github app wait on a connection that never works until github is connected here', function () {
    $owner = User::factory()->create();

    $team = app(TeamImporter::class)->import(teamImporterPayload(), teamImporterCode($owner), $owner);
    $site = $team->applications()->where('slug', 'acme-site')->first();
    $placeholder = $site->sourceProvider;
    $connected = SourceProvider::factory()->githubApp(GitHubApp::factory()->create(['team_id' => $team->id]))->create(['team_id' => $team->id]);

    expect($placeholder->type)->toBe(SourceProviderType::GitHubApp)
        ->and($placeholder->name)->toBe('Coresmith Cloud')
        ->and($placeholder->connected())->toBeFalse()
        ->and($team->applications()->where('slug', 'acme-api')->first()->sourceProvider->connected())->toBeFalse()
        ->and($team->applications()->where('slug', 'acme-docs')->first()->sourceProvider->connected())->toBeTrue()
        ->and(app(ApplicationRelinker::class)->stranded($connected)->pluck('slug')->all())->toBe(['acme-site']);
});

test('the team keeps its address when it is free and gets a new one when it is taken', function () {
    $owner = User::factory()->create();
    Team::factory()->create(['slug' => 'acme']);

    $team = app(TeamImporter::class)->import(teamImporterPayload(), teamImporterCode($owner), $owner);

    expect($team->slug)->not->toBe('acme')->and($team->slug)->toStartWith('acme');
});

test('a server already on this panel stops the import and nothing is created', function () {
    $owner = User::factory()->create();
    Server::factory()->create(['ip_address' => '203.0.113.11']);
    $teams = Team::query()->count();

    expect(teamImporterRefusal(teamImporterPayload(), teamImporterCode($owner), $owner))
        ->toBe('203.0.113.11 is already a server here. Remove it first, then upload the file again.')
        ->and(Team::query()->count())->toBe($teams);
});

test('each app remembers the route it had where it came from, so the takeover can replace it, and a reference that is not an id is dropped', function () {
    $owner = User::factory()->create();
    $payload = teamImporterPayload();
    $payload['applications'][0]['ref'] = '01jbx4z3v8m2q7k6t5r9w0y1ce';
    $payload['webhook_endpoints'][0]['application'] = '01jbx4z3v8m2q7k6t5r9w0y1ce';

    $team = app(TeamImporter::class)->import($payload, teamImporterCode($owner), $owner);

    expect($team->applications()->where('slug', 'acme-site')->value('former_route_id'))->toBe('app-01jbx4z3v8m2q7k6t5r9w0y1ce')
        ->and($team->applications()->where('slug', 'acme-api')->value('former_route_id'))->toBeNull()
        ->and($team->applications()->where('slug', 'acme-docs')->value('former_route_id'))->toBeNull();
});

test('an app slug used on another server here still moves', function () {
    $owner = User::factory()->create();
    Application::factory()->create(['slug' => 'acme-docs']);

    $team = app(TeamImporter::class)->import(teamImporterPayload(), teamImporterCode($owner), $owner);

    expect(Application::query()->where('slug', 'acme-docs')->count())->toBe(2)
        ->and($team->applications()->where('slug', 'acme-docs')->exists())->toBeTrue();
});

test('the preview says what moves and what needs reconnecting', function () {
    expect(app(TeamImporter::class)->preview(teamImporterPayload()))->toBe([
        'team' => 'Acme',
        'from' => 'https://app.coresmith.io',
        'servers' => ['web-01', 'db-01'],
        'applications' => 3,
        'databases' => 1,
        'services' => 0,
        'members' => 2,
        'github' => 1,
        'reconnect' => ['GitLab' => 1],
        'webhooks' => 1,
        'problems' => [],
        'plan' => null,
    ]);
});

test('a move carries projects, what is in them and each app\'s tags', function () {
    $owner = User::factory()->create();
    $payload = teamImporterPayload();
    $payload['projects'] = [['ref' => 'p1', 'name' => 'Storefront']];
    $payload['applications'][0]['project'] = 'p1';
    $payload['applications'][0]['tags'] = ['production'];
    $payload['applications'][1]['project'] = 'p1';
    $payload['applications'][1]['tags'] = ['staging', 'eu', '#bad', str_repeat('x', 25)];
    $payload['databases'][0]['project'] = 'p1';

    $team = app(TeamImporter::class)->import($payload, teamImporterCode($owner), $owner);
    $project = $team->projects()->sole();
    $site = $team->applications()->where('name', 'site')->sole();
    $api = $team->applications()->where('name', 'api')->sole();
    $docs = $team->applications()->where('name', 'docs')->sole();

    expect($project->name)->toBe('Storefront')
        ->and([$site->project_id, $site->tags])->toBe([$project->id, ['production']])
        ->and([$api->project_id, $api->tags])->toBe([$project->id, ['staging', 'eu']])
        ->and([$docs->project_id, $docs->tags])->toBe([null, []])
        ->and($team->databases()->sole()->project_id)->toBe($project->id);
});

test("a move carries each server's tags, and a file from before server tags names the server's old environment as one", function () {
    $owner = User::factory()->create();
    $payload = teamImporterPayload();
    $payload['servers'][1]['tags'] = ['db', 'eu', 'DB', '#odd'];

    $team = app(TeamImporter::class)->import($payload, teamImporterCode($owner), $owner);

    expect($team->servers()->where('name', 'web-01')->sole()->tags)->toBe(['Production'])
        ->and($team->servers()->where('name', 'db-01')->sole()->tags)->toBe(['db', 'eu']);
});

test('a move file from when projects held environments keeps the projects and names the environments as tags', function () {
    $owner = User::factory()->create();
    $payload = teamImporterPayload();
    $payload['projects'] = [['ref' => 'p1', 'name' => 'Storefront', 'environments' => [
        ['ref' => 'e1', 'name' => 'Production', 'position' => 0],
        ['ref' => 'e2', 'name' => 'Staging', 'position' => 1],
    ]]];
    $payload['applications'][0]['environment'] = 'e1';
    $payload['applications'][1]['environment'] = 'e2';
    $payload['databases'][0]['environment'] = 'e2';

    $team = app(TeamImporter::class)->import($payload, teamImporterCode($owner), $owner);
    $project = $team->projects()->sole();

    expect([$team->applications()->where('name', 'site')->sole()->project_id, $team->applications()->where('name', 'site')->sole()->tags])->toBe([$project->id, ['Production']])
        ->and([$team->applications()->where('name', 'api')->sole()->project_id, $team->applications()->where('name', 'api')->sole()->tags])->toBe([$project->id, ['Staging']])
        ->and($team->applications()->where('name', 'docs')->sole()->project_id)->toBeNull()
        ->and($team->databases()->sole()->project_id)->toBe($project->id);
});

test('an older move file whose project only had its first Production adds no tags', function () {
    $owner = User::factory()->create();
    $payload = teamImporterPayload();
    $payload['projects'] = [['ref' => 'p1', 'name' => 'Side quests', 'environments' => [['ref' => 'e1', 'name' => 'Production', 'position' => 0]]]];
    $payload['applications'][0]['environment'] = 'e1';

    $team = app(TeamImporter::class)->import($payload, teamImporterCode($owner), $owner);
    $site = $team->applications()->where('name', 'site')->sole();

    expect([$site->project_id, $site->tags])->toBe([$team->projects()->sole()->id, []]);
});

test('a move file from before projects still imports, with everything in no project', function () {
    $owner = User::factory()->create();

    $team = app(TeamImporter::class)->import(teamImporterPayload(), teamImporterCode($owner), $owner);

    expect($team->projects()->count())->toBe(0)
        ->and($team->applications()->whereNotNull('project_id')->count())->toBe(0);
});

test('an environment without a reference in an older move file never collects apps that had none', function () {
    $owner = User::factory()->create();
    $payload = teamImporterPayload();
    $payload['projects'] = [['ref' => 'p1', 'name' => 'Storefront', 'environments' => [['name' => 'Production', 'position' => 0]]]];

    $team = app(TeamImporter::class)->import($payload, teamImporterCode($owner), $owner);

    expect($team->projects()->sole()->name)->toBe('Storefront')
        ->and($team->applications()->whereNotNull('project_id')->count())->toBe(0)
        ->and($team->databases()->whereNotNull('project_id')->count())->toBe(0);
});

test('package credentials arrive sealed and keep their project', function () {
    $owner = User::factory()->create(['email' => 'owner@acme.test']);
    $payload = teamImporterPayload([
        'projects' => [['ref' => 'p1', 'name' => 'Storefront', 'environments' => []]],
        'package_credentials' => [
            ['project' => null, 'source' => 'composer', 'target' => 'nova.laravel.com', 'scope' => null, 'username' => 'ops@acme.test', 'secret' => 'nova-license-moves'],
            ['project' => 'p1', 'source' => 'npm', 'target' => 'https://npm.pkg.github.com/', 'scope' => '@acme', 'username' => null, 'secret' => 'ghp_moves_token'],
            ['project' => null, 'source' => 'cargo', 'target' => 'crates.acme.test', 'scope' => null, 'username' => null, 'secret' => 'ignored'],
        ],
    ]);

    $team = app(TeamImporter::class)->import($payload, teamImporterCode($owner), $owner);
    $credentials = PackageCredential::query()->where('team_id', $team->id)->orderBy('source')->get();

    expect($credentials->pluck('target')->all())->toBe(['nova.laravel.com', 'https://npm.pkg.github.com/'])
        ->and($credentials[0]->secret)->toBe('nova-license-moves')
        ->and($credentials[0]->hint)->toBe('oves')
        ->and($credentials[0]->getRawOriginal('secret'))->not->toContain('nova-license')
        ->and($credentials[1]->project?->name)->toBe('Storefront');
});

test('each moved server remembers which Coresmith it came from, and a file from before files said so came from Coresmith Cloud', function () {
    $owner = User::factory()->create();
    $legacy = app(TeamImporter::class)->import(teamImporterPayload(), teamImporterCode($owner), $owner);
    $payload = teamImporterPayload();
    $payload['edition'] = 'self-hosted';
    $payload['servers'] = array_map(fn(array $server): array => [...$server, 'ip_address' => str_replace('203.0.113.', '198.51.100.', (string) $server['ip_address'])], $payload['servers']);
    $sibling = app(TeamImporter::class)->import($payload, teamImporterCode($owner), $owner);

    expect($legacy->servers->pluck('takeover.from')->unique()->all())->toBe(['Coresmith Cloud'])
        ->and($sibling->servers->pluck('takeover.from')->unique()->all())->toBe(['self-hosted Coresmith']);
});

test('a move code brings a team in once, however the second file came about', function () {
    $owner = User::factory()->create();
    $code = teamImporterCode($owner);
    app(TeamImporter::class)->import(teamImporterPayload(), $code, $owner);
    $again = teamImporterPayload();
    $again['servers'] = array_map(fn(array $server): array => [...$server, 'ip_address' => str_replace('203.0.113.', '198.51.100.', (string) $server['ip_address'])], $again['servers']);
    $teams = Team::query()->count();

    expect(teamImporterRefusal($again, $code, $owner))
        ->toBe('This move code has already been used. Create a new one, then download the file again from the Coresmith the team is leaving.')
        ->and(Team::query()->count())->toBe($teams);
});

test('a moved app keeps sleeping when idle if the file says it did', function () {
    $owner = User::factory()->create(['email' => 'owner@acme.test']);
    $payload = teamImporterPayload();
    $payload['applications'][0] += ['idle_timeout_minutes' => 0, 'sleeps_when_idle' => true];

    $team = app(TeamImporter::class)->import($payload, teamImporterCode($owner), $owner);

    expect($team->applications()->where('name', 'site')->sole()->idle_timeout_minutes)->toBe(30)
        ->and($team->applications()->where('name', 'api')->sole()->idle_timeout_minutes)->toBe(0);
});

test('a moved app never sleeps on its own, even from a Coresmith that gave every app a 30 minute timeout', function () {
    $owner = User::factory()->create(['email' => 'owner@acme.test']);
    $payload = teamImporterPayload();
    $payload['applications'][0] += ['idle_timeout_minutes' => 30, 'power_state' => 'active'];

    $team = app(TeamImporter::class)->import($payload, teamImporterCode($owner), $owner);

    expect($team->applications()->where('name', 'site')->sole()->idle_timeout_minutes)->toBe(0);
});

test('an app keeps its object storage connection, keys included, and an older file brings none', function () {
    $owner = User::factory()->create(['email' => 'owner@acme.test']);
    $payload = teamImporterPayload(['application_buckets' => [
        ['application' => 'a1', 'endpoint' => 'https://s3.example.com', 'region' => 'eu-central-1', 'bucket' => 'acme-files', 'prefix' => 'site-x7k2mq', 'access_key_id' => 'AKIAFILES', 'secret_access_key' => 'files-secret-moves', 'public_base_url' => null],
        ['application' => 'gone', 'endpoint' => null, 'region' => 'us-east-1', 'bucket' => 'other', 'prefix' => 'x', 'access_key_id' => 'AKIAX', 'secret_access_key' => 'x', 'public_base_url' => null],
    ]]);

    $team = app(TeamImporter::class)->import($payload, teamImporterCode($owner), $owner);
    $site = $team->applications()->where('name', 'site')->sole();

    expect($site->bucket?->only(['endpoint', 'region', 'bucket', 'prefix', 'access_key_id', 'secret_access_key']))->toBe(['endpoint' => 'https://s3.example.com', 'region' => 'eu-central-1', 'bucket' => 'acme-files', 'prefix' => 'site-x7k2mq', 'access_key_id' => 'AKIAFILES', 'secret_access_key' => 'files-secret-moves'])
        ->and(ApplicationBucket::query()->count())->toBe(1);
});
