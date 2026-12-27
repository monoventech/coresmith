<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Deployment\EncoreInfraConfig;
use App\Services\Deployment\EnvironmentFile;
use App\Services\Deployment\RemovedApplicationFolders;
use App\Services\SSH\SSHConnection;
use Tests\Support\FakeSSHTransport;

function encoreConfigApp(Server $server, ?array $encore, array $attributes = []): Application
{
    $tooling = ['mains' => ['.' => 'urls'], 'web' => '.', 'vendored' => false, 'templ' => null, 'listen' => [], 'flag' => null, 'grpc' => false, 'goose' => null, 'encore' => $encore];

    return Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => 'urls', 'env_variables' => null, 'stack' => ['language_tooling' => $tooling], ...$attributes]);
}

function encoreConfigDatabase(Server $server, string $state, array $attributes = []): ManagedDatabase
{
    return ManagedDatabase::factory()->for($server)->for($server->team)->{$state}()->create($attributes);
}

test("an Encore service's config gives its declared databases the ones connected to it, and its secrets from the app's settings", function () {
    $server = Server::factory()->create();
    $application = encoreConfigApp($server, ['postgres' => 'urls', 'migrations' => 'migrations', 'redis' => 'sessions', 'secrets' => ['APIKey', 'Missing']], ['env_variables' => "APIKey=s3cret\nOTHER=x\n"]);
    $postgres = encoreConfigDatabase($server, 'postgres', ['name' => 'shop_urls', 'db_user' => 'shop', 'db_password' => 'p@ss/word']);
    $redis = encoreConfigDatabase($server, 'redis', ['port' => 6381, 'db_password' => 'r3dis']);
    $application->databases()->attach([$postgres->getKey(), $redis->getKey()]);

    expect(app(EncoreInfraConfig::class)->for($application))->toBe([
        'metadata' => ['app_id' => 'urls', 'env_name' => 'production', 'env_type' => 'production'],
        'sql_servers' => [['host' => '127.0.0.1:5432', 'tls_config' => ['disabled' => true], 'databases' => ['urls' => ['name' => 'shop_urls', 'username' => 'shop', 'password' => 'p@ss/word']]]],
        'redis' => ['sessions' => ['host' => '127.0.0.1:6381', 'tls_config' => ['disabled' => true], 'auth' => ['type' => 'auth_string', 'auth_string' => 'r3dis']]],
        'secrets' => ['APIKey' => 's3cret'],
    ]);
});

test('the shared Redis needs no password, and a declared database with nothing connected is left out', function () {
    $server = Server::factory()->create();
    $application = encoreConfigApp($server, ['postgres' => 'urls', 'migrations' => null, 'redis' => 'sessions', 'secrets' => []]);
    $application->databases()->attach(encoreConfigDatabase($server, 'redis')->getKey());

    expect(app(EncoreInfraConfig::class)->for($application))->toBe([
        'metadata' => ['app_id' => 'urls', 'env_name' => 'production', 'env_type' => 'production'],
        'redis' => ['sessions' => ['host' => '127.0.0.1:' . ManagedDatabase::SHARED_REDIS_PORT, 'tls_config' => ['disabled' => true]]],
    ]);
});

test('an Encore service that declares no infrastructure, and any other app, gets no config', function () {
    $server = Server::factory()->create();

    expect(app(EncoreInfraConfig::class)->for(encoreConfigApp($server, ['postgres' => null, 'migrations' => null, 'redis' => null, 'secrets' => []])))->toBeNull()
        ->and(app(EncoreInfraConfig::class)->for(encoreConfigApp($server, null, ['slug' => 'hello'])))->toBeNull()
        ->and(app(EncoreInfraConfig::class)->for(encoreConfigApp($server, ['postgres' => 'urls', 'migrations' => null, 'redis' => null, 'secrets' => []], ['slug' => 'chi-app', 'framework' => 'chi'])))->toBeNull();
});

test("an Encore service's config is written root-only beside its settings, and one that declares nothing loses any old config", function () {
    $server = Server::factory()->create(['host_key_fingerprint' => null]);
    $declaring = encoreConfigApp($server, ['postgres' => null, 'migrations' => null, 'redis' => null, 'secrets' => ['APIKey']], ['env_variables' => "APIKey=s3cret\n"]);
    $plain = encoreConfigApp($server, ['postgres' => null, 'migrations' => null, 'redis' => null, 'secrets' => []], ['slug' => 'hello']);
    $transport = new FakeSSHTransport;
    $connection = (new SSHConnection($server, $transport))->connect();

    app(EnvironmentFile::class)->write($connection, $declaring);
    app(EnvironmentFile::class)->write($connection, $plain);

    expect($transport->commands())->toBe([
        "mkdir -p '/etc/coresmith/env' && chmod 700 '/etc/coresmith/env' && install -m 600 -o root -g root /dev/null '/etc/coresmith/env/urls.env'",
        "chown root:root '/etc/coresmith/env/urls.env' && chmod 600 '/etc/coresmith/env/urls.env'",
        "install -m 600 -o root -g root /dev/null '/etc/coresmith/env/urls.encore.json'",
        "chown root:root '/etc/coresmith/env/urls.encore.json' && chmod 600 '/etc/coresmith/env/urls.encore.json'",
        "mkdir -p '/etc/coresmith/env' && chmod 700 '/etc/coresmith/env' && install -m 600 -o root -g root /dev/null '/etc/coresmith/env/hello.env'",
        "chown root:root '/etc/coresmith/env/hello.env' && chmod 600 '/etc/coresmith/env/hello.env'",
        "rm -f '/etc/coresmith/env/hello.encore.json'",
    ])->and(json_decode($transport->uploads()['/etc/coresmith/env/urls.encore.json'], true))->toBe([
        'metadata' => ['app_id' => 'urls', 'env_name' => 'production', 'env_type' => 'production'],
        'secrets' => ['APIKey' => 's3cret'],
    ]);
});

test('a deploy writes the config from the stack it is deploying, before the app holds it', function () {
    $server = Server::factory()->create(['host_key_fingerprint' => null]);
    $application = encoreConfigApp($server, null, ['env_variables' => "APIKey=s3cret\n"]);
    $deploying = ['language_tooling' => [...$application->stack['language_tooling'], 'encore' => ['postgres' => null, 'migrations' => null, 'redis' => null, 'secrets' => ['APIKey']]]];
    $transport = new FakeSSHTransport;

    app(EnvironmentFile::class)->write((new SSHConnection($server, $transport))->connect(), $application, $deploying);

    expect(json_decode($transport->uploads()['/etc/coresmith/env/urls.encore.json'] ?? 'null', true))->toBe([
        'metadata' => ['app_id' => 'urls', 'env_name' => 'production', 'env_type' => 'production'],
        'secrets' => ['APIKey' => 's3cret'],
    ]);
});

test("with two PostgreSQL databases connected, as during a switch, the config follows the one the app's DATABASE_URL names", function () {
    $server = Server::factory()->create();
    $old = encoreConfigDatabase($server, 'postgres', ['name' => 'urls_old', 'db_user' => 'old', 'db_password' => 'old-pw']);
    $new = encoreConfigDatabase($server, 'postgres', ['name' => 'urls_new', 'db_user' => 'new', 'db_password' => 'new-pw']);
    $application = encoreConfigApp($server, ['postgres' => 'urls', 'migrations' => null, 'redis' => null, 'secrets' => []], ['env_variables' => "DATABASE_URL=postgresql://new:new-pw@127.0.0.1:5432/urls_new\n"]);
    $application->databases()->attach([$old->getKey(), $new->getKey()]);

    expect(app(EncoreInfraConfig::class)->for($application)['sql_servers'][0]['databases']['urls'])->toBe(['name' => 'urls_new', 'username' => 'new', 'password' => 'new-pw']);
});

test('removing an app, or clearing it from a server after a move, deletes its Encore config with its settings', function () {
    $application = encoreConfigApp(Server::factory()->create(), ['postgres' => 'urls', 'migrations' => null, 'redis' => null, 'secrets' => []]);

    expect(RemovedApplicationFolders::command($application))->toContain("'/etc/coresmith/env/urls.env' '/etc/coresmith/env/urls.encore.json'");
});
