<?php

declare(strict_types=1);

use App\Enums\DatabaseAccess;
use App\Enums\DatabaseType;
use App\Enums\DeploymentStatus;
use App\Enums\PoolMode;
use App\Enums\RedisRole;
use App\Enums\ServerStatus;
use App\Enums\SourceProviderType;
use App\Enums\TeamRole;
use App\Models\Application;
use App\Models\BackupDestination;
use App\Models\CloudProvider;
use App\Models\DatabaseEngine;
use App\Models\DatabasePool;
use App\Models\DatabaseReplica;
use App\Models\DatabaseUser;
use App\Models\Deployment;
use App\Models\EncoreBroker;
use App\Models\ManagedDatabase;
use App\Models\PackageCredential;
use App\Models\Project;
use App\Models\SavedQuery;
use App\Models\Server;
use App\Models\SourceProvider;
use App\Models\Team;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Cloud\Tasks\CloudTask;
use App\Services\Deployment\AppSettings;
use App\Services\Moves\TeamExporter;
use Illuminate\Validation\ValidationException;
use Tests\Support\CloudBilling;

function teamExporterRefusal(Team $team): string
{
    try {
        app(TeamExporter::class)->payload($team, $team->owner);
    } catch (ValidationException $e) {
        return (string) collect($e->errors())->flatten()->first();
    }

    throw new RuntimeException('Expected the export to be refused.');
}

function teamExporterTeam(): Team
{
    $team = Team::factory()->create(['name' => 'Acme', 'slug' => 'acme', 'stripe_id' => 'cus_never_moves']);
    $team->members()->attach(User::factory()->create(['email' => 'ada@acme.test']), ['role' => TeamRole::Admin->value]);
    $team->members()->attach(User::factory()->create(['email' => 'lin@acme.test']), ['role' => TeamRole::Member->value, 'sees_everything' => false]);

    $hetzner = CloudProvider::factory()->for($team)->create(['name' => 'Hetzner', 'api_token' => 'hetzner-token-moves']);
    $server = Server::factory()->active()->fromProvider($hetzner)->create([
        'name' => 'web-01',
        'ip_address' => '203.0.113.10',
        'host_key_fingerprint' => 'SHA256:WebWebWebWebWebWebWebWebWebWebWebWebWebWebW',
        'provisioning_phase' => 8,
        'installed_runtimes' => ['php' => ['8.5.5']],
    ]);
    $github = SourceProvider::factory()->for($team)->create(['type' => SourceProviderType::GitHubApp->value, 'access_token' => 'ghs_never_moves']);
    $custom = SourceProvider::factory()->for($team)->create(['type' => SourceProviderType::Custom->value, 'name' => 'Our Gitea', 'access_token' => null, 'installation_id' => null]);

    $site = Application::factory()->for($team)->for($server)->create([
        'name' => 'site',
        'source_provider_id' => $github->id,
        'repository_id' => '123456',
        'env_variables' => "APP_KEY=base64:secret-site\nDB_PASSWORD=site-db-password",
        'processes' => [['name' => 'queue', 'command' => 'php artisan queue:work']],
        'cron_jobs' => [['command' => 'php artisan schedule:run', 'schedule' => '* * * * *']],
        'additional_domains' => ['www.acme.test'],
        'current_release' => '20261108-1200',
    ]);
    app(AppSettings::class)->change($site, "APP_KEY=base64:secret-site\nDB_PASSWORD=site-db-password\nLOG_LEVEL=debug");
    Application::factory()->for($team)->for($server)->create([
        'name' => 'docs',
        'source_provider_id' => $custom->id,
        'deploy_key_private' => "-----BEGIN OPENSSH PRIVATE KEY-----\ndocs-deploy-key\n-----END OPENSSH PRIVATE KEY-----",
        'deploy_key_public' => 'ssh-ed25519 AAAAdocs',
    ]);
    WebhookEndpoint::factory()->create(['application_id' => $site->id, 'secret' => 'hook-secret-moves']);
    ManagedDatabase::factory()->create(['team_id' => $team->id, 'server_id' => $server->id, 'name' => 'acme', 'db_password' => 'database-password-moves', 'credentials_shown_at' => '2026-10-01 09:30:00']);
    BackupDestination::factory()->create(['team_id' => $team->id, 'bucket' => 'acme-backups', 'access_key_id' => 'AKIAMOVES', 'secret_access_key' => 's3-secret-moves']);

    return $team->fresh();
}

test('each exported app tells an older Coresmith it never sleeps, and says on its own whether it sleeps when idle', function () {
    $team = teamExporterTeam();
    $team->applications()->where('name', 'site')->update(['idle_timeout_minutes' => 30]);

    $applications = collect(app(TeamExporter::class)->payload($team, $team->owner)['applications'])->keyBy('name');

    expect($applications->pluck('idle_timeout_minutes')->all())->toBe([0, 0])
        ->and([$applications['site']['sleeps_when_idle'], $applications['docs']['sleeps_when_idle']])->toBe([true, false]);
});

test("the export carries a Redis's memory limit and what it holds", function () {
    $team = teamExporterTeam();
    ManagedDatabase::factory()->redis()->create(['team_id' => $team->id, 'server_id' => $team->servers()->first()->id, 'name' => 'acme_cache', 'port' => 6380, 'redis_role' => RedisRole::Cache, 'max_memory_mb' => 300]);

    $redis = collect(app(TeamExporter::class)->payload($team, $team->owner)['databases'])->firstWhere('name', 'acme_cache');

    expect($redis)->toMatchArray(['type' => 'redis', 'port' => 6380, 'redis_role' => 'cache', 'max_memory_mb' => 300]);
});

test('the export carries which apps use a database, and the private address other servers reach it at', function () {
    $team = teamExporterTeam();
    $database = $team->databases()->sole();
    $application = $team->applications()->orderBy('id')->firstOrFail();
    $database->applications()->attach($application);
    $database->server->forceFill(['link_address' => '10.206.0.7', 'link_key' => 'LINKKEY='])->save();

    $payload = app(TeamExporter::class)->payload($team, $team->owner);

    expect($payload['databases'][0]['applications'])->toBe([$application->id])
        ->and(collect($payload['servers'])->firstWhere('ref', $database->server_id))->toMatchArray(['link_address' => '10.206.0.7', 'link_key' => 'LINKKEY=']);
});

test('each server takes the Pub/Sub ports its Encore apps use with it, so the next deploy finds the same broker', function () {
    $team = teamExporterTeam();
    $server = $team->databases()->sole()->server;
    EncoreBroker::query()->create(['server_id' => $server->getKey(), 'repository' => 'github.com/acme/shop', 'branch' => 'main', 'port' => 14152]);
    EncoreBroker::query()->create(['server_id' => Server::factory()->create()->getKey(), 'repository' => 'github.com/acme/other', 'branch' => 'main', 'port' => 14150]);

    expect(collect(app(TeamExporter::class)->payload($team, $team->owner)['servers'])->firstWhere('ref', $server->id)['encore_brokers'])->toBe([['repository' => 'github.com/acme/shop', 'branch' => 'main', 'port' => 14152]]);
});

test('the export carries what is known about each engine, and the old version a server still keeps', function (?array $upgrade, ?array $carried) {
    $team = teamExporterTeam();
    $server = $team->databases()->sole()->server;
    DatabaseEngine::factory()->for($server)->create(['type' => DatabaseType::Postgresql, 'memory_mb' => 2048, 'max_connections' => 200, 'suggested' => false, 'version' => '18.1', 'trouble' => 'down', 'upgrade' => $upgrade]);

    $engines = collect(app(TeamExporter::class)->payload($team, $team->owner)['servers'])->firstWhere('ref', $server->id)['engines'];

    expect($engines)->toEqual([['type' => 'postgresql', 'memory_mb' => 2048, 'max_connections' => 200, 'suggested' => false, 'version' => '18.1', 'starts_on' => null, 'restarts_itself' => false, 'isolated' => false, 'upgrade' => $carried]]);
})->with([
    'never upgraded' => [null, null],
    'upgraded, with the old version kept' => [['state' => 'done', 'from' => 17, 'to' => 18, 'kept' => 17, 'kept_until' => '2026-12-24T10:00:00+00:00', 'by' => '01user'], ['state' => 'done', 'from' => 17, 'to' => 18, 'kept' => 17, 'kept_until' => '2026-12-24T10:00:00+00:00']],
    'upgrading right now' => [['state' => 'running', 'from' => 17, 'to' => 18, 'kept' => 16], null],
]);

test("the export carries each database's other users", function () {
    $team = teamExporterTeam();
    DatabaseUser::factory()->for($team->databases()->sole(), 'database')->create(['name' => 'analytics', 'access' => DatabaseAccess::Read, 'password' => 'analytics-moves']);

    expect(app(TeamExporter::class)->payload($team, $team->owner)['databases'][0]['users'])->toBe([['name' => 'analytics', 'access' => 'read', 'password' => 'analytics-moves']]);
});

test('a replica travels with both its servers, and one that is changing holds the move back', function () {
    $team = teamExporterTeam();
    [$server, $other] = [$team->databases()->sole()->server, Server::factory()->for($team)->active()->create(['name' => 'db-02'])];
    $replica = DatabaseReplica::factory()->create(['server_id' => $server->id, 'replica_server_id' => $other->id, 'password' => 'ReplicaPasswordThatMoves1']);

    expect(app(TeamExporter::class)->payload($team, $team->owner)['replicas'])->toHaveCount(1)
        ->and(app(TeamExporter::class)->payload($team, $team->owner)['replicas'][0])->toMatchArray(['server' => $server->id, 'replica_server' => $other->id, 'type' => 'postgresql', 'state' => 'following', 'password' => 'ReplicaPasswordThatMoves1', 'major' => 18]);

    $replica->forceFill(['state' => DatabaseReplica::COPYING])->save();
    expect(fn() => app(TeamExporter::class)->payload($team, $team->owner))->toThrow(ValidationException::class, "The replica of PostgreSQL on {$server->name} is changing. Wait for it to finish, then download the move file.");
});

test('the export carries connection pooling that apps use, and nothing half set up', function (string $state, ?array $expected) {
    $team = teamExporterTeam();
    DatabasePool::factory()->for($team->databases()->sole(), 'database')->create(['state' => $state, 'mode' => PoolMode::Transaction, 'size' => 12, 'switched_at' => '2026-12-16 10:00:00']);

    $pool = app(TeamExporter::class)->payload($team, $team->owner)['databases'][0]['pool'];

    expect($pool === null ? null : array_diff_key($pool, ['switched_at' => null]))->toBe($expected);
})->with([
    'on' => ['on', ['mode' => 'transaction', 'size' => 12, 'state' => 'on']],
    'turned off, with apps still on it' => ['ending', ['mode' => 'transaction', 'size' => 12, 'state' => 'ending']],
    'starting' => ['starting', null],
    'failed' => ['failed', null],
]);

test('the export carries each database by reference, and what a test copy is a copy of and hides', function () {
    $team = teamExporterTeam();
    $source = $team->databases()->sole();
    $copy = ManagedDatabase::factory()->for($source->server)->for($team)->create(['name' => 'acme_test', 'branch' => ['of' => (string) $source->id, 'of_name' => 'acme', 'from' => 'newest', 'hides' => [['schema' => null, 'table' => 'users', 'column' => 'email', 'as' => 'email']], 'made_at' => '2026-12-18T10:00:00+00:00', 'refreshed_at' => null]]);

    $databases = collect(app(TeamExporter::class)->payload($team, $team->owner)['databases'])->keyBy('name');

    expect($databases['acme'])->toMatchArray(['ref' => $source->id, 'branch' => null])
        ->and($databases['acme_test']['ref'])->toBe($copy->id)
        ->and($databases['acme_test']['branch'])->toEqual($copy->fresh()->branch);
});

test("the export carries each database's saved queries", function () {
    $team = teamExporterTeam();
    SavedQuery::factory()->for($team->databases()->sole(), 'database')->create(['name' => 'Orders', 'sql' => 'SELECT * FROM orders;']);

    expect(app(TeamExporter::class)->payload($team, $team->owner)['databases'][0]['queries'])->toBe([['name' => 'Orders', 'sql' => 'SELECT * FROM orders;']]);
});

test('the export carries the team, its servers, apps and databases with their secrets in the clear', function () {
    config(['app.url' => 'https://app.coresmith.io']);
    $team = teamExporterTeam();

    $payload = app(TeamExporter::class)->payload($team, $team->owner);
    $server = $payload['servers'][0];
    $site = collect($payload['applications'])->firstWhere('name', 'site');
    $docs = collect($payload['applications'])->firstWhere('name', 'docs');

    expect($payload['team'])->toBe(['name' => 'Acme', 'slug' => 'acme'])
        ->and($payload['from'])->toBe('https://app.coresmith.io')
        ->and($payload['id'])->toBeString()->not->toBeEmpty()
        ->and(collect($payload['members'])->sortBy('email')->values()->all())->toBe([['email' => 'ada@acme.test', 'role' => 'admin', 'sees_everything' => true], ['email' => 'lin@acme.test', 'role' => 'member', 'sees_everything' => false]])
        ->and($server)->toMatchArray(['name' => 'web-01', 'ip_address' => '203.0.113.10', 'ssh_user' => 'root', 'host_key_fingerprint' => 'SHA256:WebWebWebWebWebWebWebWebWebWebWebWebWebWebW', 'provisioning_phase' => 8, 'installed_runtimes' => ['php' => ['8.5.5']], 'provider_size' => 'cx22'])
        ->and($server['ssh_private_key'])->toContain('OPENSSH PRIVATE KEY')
        ->and($server['cloud_provider'])->toBe($payload['cloud_providers'][0]['ref'])
        ->and($payload['cloud_providers'][0])->toMatchArray(['name' => 'Hetzner', 'api_token' => 'hetzner-token-moves'])
        ->and($site)->toMatchArray(['server' => $server['ref'], 'repository_id' => '123456', 'current_release' => '20261108-1200', 'additional_domains' => ['www.acme.test']])
        ->and($site['env_variables'])->toContain('DB_PASSWORD=site-db-password')->toContain('LOG_LEVEL=debug')
        ->and($site['running_env'])->toBe("APP_KEY=base64:secret-site\nDB_PASSWORD=site-db-password")
        ->and($site['settings_at'])->not->toBeNull()
        ->and($site['processes'])->toBe([['name' => 'queue', 'command' => 'php artisan queue:work']])
        ->and($docs['deploy_key_private'])->toContain('docs-deploy-key')
        ->and($payload['webhook_endpoints'][0])->toMatchArray(['application' => $site['ref'], 'secret' => 'hook-secret-moves'])
        ->and($payload['databases'][0])->toMatchArray(['server' => $server['ref'], 'name' => 'acme', 'db_password' => 'database-password-moves'])
        ->and($payload['databases'][0]['credentials_shown_at'])->not->toBeNull()
        ->and($payload['backup_destination'])->toMatchArray(['bucket' => 'acme-backups', 'access_key_id' => 'AKIAMOVES', 'secret_access_key' => 's3-secret-moves']);
});

test('the export names how each app reaches its repository but never carries a git sign-in', function () {
    $team = teamExporterTeam();

    $payload = app(TeamExporter::class)->payload($team, $team->owner);
    $providers = collect($payload['source_providers'])->keyBy('ref');
    $site = collect($payload['applications'])->firstWhere('name', 'site');
    $docs = collect($payload['applications'])->firstWhere('name', 'docs');

    expect($providers[$site['source_provider']])->toBe(['ref' => $site['source_provider'], 'type' => 'github_app', 'name' => $providers[$site['source_provider']]['name'], 'custom_host' => null])
        ->and($providers[$docs['source_provider']])->toMatchArray(['type' => 'custom', 'name' => 'Our Gitea', 'custom_host' => null])
        ->and(json_encode($payload))->not->toContain('ghs_never_moves');
});

test('a machine handed over goes out at its public address with the runtime user its apps use', function () {
    $team = teamExporterTeam();
    $machine = Server::factory()->active()->for($team)->create(['name' => 'this-machine', 'ip_address' => '127.0.0.1', 'runs_coresmith' => true, 'meta' => ['cpu_cores' => 2]]);

    $servers = collect(app(TeamExporter::class)->payload($team, User::factory()->create(), '203.0.113.50')['servers'])->keyBy('ref');

    expect($servers[$machine->id]['ip_address'])->toBe('203.0.113.50')
        ->and($servers[$machine->id]['meta'])->toBe(['cpu_cores' => 2, 'runtime_user' => 'coresmith-runtime'])
        ->and(collect($servers)->firstWhere('name', 'web-01')['ip_address'])->toBe('203.0.113.10')
        ->and(collect($servers)->firstWhere('name', 'web-01')['meta'] ?? [])->not->toHaveKey('runtime_user');
});

test('the export leaves billing, history and sign-in settings behind', function () {
    $team = teamExporterTeam();
    Deployment::factory()->succeeded()->create(['application_id' => $team->applications()->first()->id, 'commit_message' => 'history stays behind']);

    $json = (string) json_encode(app(TeamExporter::class)->payload($team, $team->owner));

    expect($json)->not->toContain('cus_never_moves')
        ->and($json)->not->toContain('history stays behind')
        ->and(array_keys(app(TeamExporter::class)->payload($team, $team->owner)))->toBe(['id', 'made_at', 'from', 'edition', 'team', 'members', 'cloud_providers', 'servers', 'source_providers', 'projects', 'applications', 'webhook_endpoints', 'application_buckets', 'databases', 'replicas', 'services', 'backup_destination', 'package_credentials']);
});

test('a server that is not ready stops the export', function (ServerStatus $status) {
    $team = teamExporterTeam();
    $team->servers()->first()->forceFill(['status' => $status])->save();

    expect(teamExporterRefusal($team))->toBe("web-01 isn't ready to move. Finish setting it up or remove it, then download the move file.");
})->with([ServerStatus::Pending, ServerStatus::Provisioning, ServerStatus::Failed, ServerStatus::Creating, ServerStatus::Disconnected]);

test('a server whose host key changed stops the export', function () {
    $team = teamExporterTeam();
    $team->servers()->first()->forceFill(['pending_host_key_fingerprint' => 'SHA256:other'])->save();

    expect(teamExporterRefusal($team))->toBe("web-01's host key changed. Accept or reject the new key on its page, then download the move file.");
});

test('a server being resized at its provider stops the export', function () {
    $team = teamExporterTeam();
    CloudTask::start($team->servers()->first(), CloudTask::RESIZE, 'resize');

    expect(teamExporterRefusal($team))->toBe("Coresmith is resizing web-01 at Hetzner Cloud. Download the move file once it's back.");
});

test('a running deploy stops the export', function () {
    $team = teamExporterTeam();
    Deployment::factory()->create(['application_id' => $team->applications()->where('name', 'site')->first()->id, 'status' => DeploymentStatus::Running]);

    expect(teamExporterRefusal($team))->toBe('site is deploying. Wait for it to finish, then download the move file.');
});

test('the export carries projects, and each app\'s project and tags', function () {
    $team = teamExporterTeam();
    $project = Project::factory()->for($team)->create(['name' => 'Storefront']);
    $team->applications()->where('name', 'site')->sole()->update(['project_id' => $project->id, 'tags' => ['staging', 'eu']]);

    $payload = app(TeamExporter::class)->payload($team, $team->owner);
    $site = collect($payload['applications'])->firstWhere('name', 'site');
    $docs = collect($payload['applications'])->firstWhere('name', 'docs');

    expect($payload['projects'])->toBe([['ref' => $project->id, 'name' => 'Storefront']])
        ->and([$site['project'], $site['tags']])->toBe([$project->id, ['staging', 'eu']])
        ->and([$docs['project'], $docs['tags']])->toBe([null, []])
        ->and($payload['databases'][0]['project'])->toBeNull()
        ->and(array_key_exists('environment', $site))->toBeFalse();
});

test("the export carries each server's tags", function () {
    $team = teamExporterTeam();
    $team->servers()->where('name', 'web-01')->sole()->update(['tags' => ['production', 'eu']]);

    $web = collect(app(TeamExporter::class)->payload($team, $team->owner)['servers'])->firstWhere('name', 'web-01');

    expect($web['tags'])->toBe(['production', 'eu']);
});

test('package credentials move with their project and their secret', function () {
    $team = Team::factory()->owned()->create();
    $project = Project::factory()->for($team)->create(['name' => 'Storefront']);
    PackageCredential::factory()->for($team)->create(['target' => 'nova.laravel.com', 'secret' => 'nova-license-moves']);
    PackageCredential::factory()->for($team)->for($project)->npm('https://npm.pkg.github.com/', '@acme', 'ghp_moves_token')->create();

    $payload = app(TeamExporter::class)->payload($team, $team->owner);

    expect(collect($payload['package_credentials'])->sortBy('source')->values()->all())->toBe([
        ['project' => null, 'source' => 'composer', 'target' => 'nova.laravel.com', 'scope' => null, 'username' => 'ops@example.com', 'secret' => 'nova-license-moves'],
        ['project' => $project->id, 'source' => 'npm', 'target' => 'https://npm.pkg.github.com/', 'scope' => '@acme', 'username' => null, 'secret' => 'ghp_moves_token'],
    ]);
});

test('the export says which Coresmith sent it', function () {
    $team = teamExporterTeam();
    $selfHosted = app(TeamExporter::class)->payload($team, $team->owner);
    CloudBilling::enable();

    expect($selfHosted['edition'])->toBe('self-hosted')
        ->and(app(TeamExporter::class)->payload($team, $team->owner)['edition'])->toBe('cloud');
});

test("the export carries each app's object storage connection, keys included", function () {
    $team = teamExporterTeam();
    $application = $team->applications()->orderBy('id')->firstOrFail();
    $application->bucket()->create(['endpoint' => 'https://s3.example.com', 'region' => 'eu-central-1', 'bucket' => 'acme-files', 'prefix' => 'site-x7k2mq', 'access_key_id' => 'AKIAFILES', 'secret_access_key' => 'files-secret', 'public_base_url' => 'https://cdn.example.com']);

    expect(app(TeamExporter::class)->payload($team, $team->owner)['application_buckets'])->toBe([[
        'application' => $application->id,
        'endpoint' => 'https://s3.example.com',
        'region' => 'eu-central-1',
        'bucket' => 'acme-files',
        'prefix' => 'site-x7k2mq',
        'access_key_id' => 'AKIAFILES',
        'secret_access_key' => 'files-secret',
        'public_base_url' => 'https://cdn.example.com',
    ]]);
});
