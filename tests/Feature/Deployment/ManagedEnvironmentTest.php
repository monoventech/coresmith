<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Models\Server;
use App\Services\Deployment\EnvironmentFile;
use App\Services\Deployment\ManagedEnvironment;
use App\Services\SSH\SSHConnection;
use Tests\Support\FakeSSHTransport;

function managedEnvApp(array $env, bool $reverb, array $attributes = []): Application
{
    $server = Server::factory()->create(['host_key_fingerprint' => null]);

    return Application::factory()->for($server)->create([
        'slug' => 'chat',
        'domain' => 'chat.example.com',
        'type' => ApplicationType::Php,
        'framework' => 'laravel',
        'base_port' => 8200,
        'env_variables' => implode("\n", array_map(fn(string $key, string $value): string => "{$key}={$value}", array_keys($env), $env)) . "\n",
        'toggles' => ['reverb' => $reverb],
        'stack' => ['packages' => ['reverb' => true]],
        ...$attributes,
    ]);
}

function managedWritten(Application $application): string
{
    $transport = new FakeSSHTransport;

    app(EnvironmentFile::class)->write((new SSHConnection($application->server, $transport))->connect(), $application);

    return $transport->uploads()['/etc/coresmith/env/chat.env'] ?? '';
}

const MANAGED_CREDENTIALS = ['APP_ENV' => 'production', 'REVERB_APP_ID' => 'chat-app', 'REVERB_APP_KEY' => 'chat-key', 'REVERB_APP_SECRET' => 's3cret'];

test('reverb on writes what the server and the browser build need after the app own values', function () {
    expect(managedWritten(managedEnvApp(MANAGED_CREDENTIALS, true)))->toBe(implode("\n", [
        'APP_ENV="production"',
        'REVERB_APP_ID="chat-app"',
        'REVERB_APP_KEY="chat-key"',
        'REVERB_APP_SECRET="s3cret"',
        'APP_URL="https://chat.example.com"',
        'REVERB_SERVER_HOST="127.0.0.1"',
        'REVERB_SERVER_PORT="8202"',
        'REVERB_HOST="chat.example.com"',
        'REVERB_PORT="443"',
        'REVERB_SCHEME="https"',
        'VITE_REVERB_HOST="chat.example.com"',
        'VITE_REVERB_PORT="443"',
        'VITE_REVERB_SCHEME="https"',
        'VITE_REVERB_APP_KEY="chat-key"',
    ]) . "\n");
});

test("the app's own value wins and is not repeated", function () {
    $written = managedWritten(managedEnvApp([...MANAGED_CREDENTIALS, 'REVERB_HOST' => 'ws.example.com', 'VITE_REVERB_PORT' => '8443'], true));

    expect(substr_count($written, 'REVERB_HOST='))->toBe(2)
        ->and($written)->toContain("\nREVERB_HOST=\"ws.example.com\"\n")
        ->and($written)->toContain("\nVITE_REVERB_HOST=\"chat.example.com\"\n")
        ->and(substr_count($written, 'VITE_REVERB_PORT='))->toBe(1)
        ->and($written)->toContain("\nVITE_REVERB_PORT=\"8443\"\n");
});

test('the stack being deployed decides, not the one running now', function () {
    $application = managedEnvApp(MANAGED_CREDENTIALS, true, ['stack' => ['packages' => ['reverb' => false]]]);

    expect(app(ManagedEnvironment::class)->values($application, ['packages' => ['reverb' => true]]))->toHaveKey('REVERB_SERVER_PORT')
        ->and(app(ManagedEnvironment::class)->values(managedEnvApp(MANAGED_CREDENTIALS, true, ['slug' => 'chat-two']), ['packages' => ['reverb' => false]]))->not->toHaveKey('REVERB_SERVER_PORT');
});

test('nothing is managed for Reverb while it is off or not ready', function (array $env, bool $reverb, array $attributes) {
    $application = managedEnvApp($env, $reverb, $attributes);

    expect(array_filter(array_keys(app(ManagedEnvironment::class)->values($application)), fn(string $key): bool => str_contains($key, 'REVERB')))->toBe([])
        ->and(managedWritten($application))->not->toContain('REVERB_SERVER_PORT');
})->with([
    'off' => [MANAGED_CREDENTIALS, false, []],
    'a release without the package' => [MANAGED_CREDENTIALS, true, ['stack' => ['packages' => ['reverb' => false]]]],
    'no secret' => [['REVERB_APP_ID' => 'chat-app', 'REVERB_APP_KEY' => 'chat-key'], true, []],
    'a key that is not path safe' => [[...MANAGED_CREDENTIALS, 'REVERB_APP_KEY' => 'chat/key'], true, []],
    'no domain' => [MANAGED_CREDENTIALS, true, ['domain' => null]],
]);

test('a Laravel app gets APP_URL from its first domain without a wildcard unless its own variables set a real one', function (array $env, array $attributes, ?string $url) {
    $values = app(ManagedEnvironment::class)->values(managedEnvApp($env, false, $attributes));

    expect($values['APP_URL'] ?? null)->toBe($url);
})->with([
    'none set' => [['APP_ENV' => 'production'], [], 'https://chat.example.com'],
    'its own' => [['APP_URL' => 'https://www.example.org'], [], null],
    'a private address' => [['APP_URL' => 'http://192.168.0.20'], [], null],
    'its own domain, though it ends in .test' => [['APP_URL' => 'https://chat.test'], ['domain' => 'chat.test'], null],
    'localhost' => [['APP_URL' => 'http://localhost'], [], 'https://chat.example.com'],
    'empty' => [['APP_URL' => ''], [], 'https://chat.example.com'],
    'a wildcard' => [['APP_URL' => 'https://*.chat.example.com'], [], 'https://chat.example.com'],
    'a wildcard domain before a plain one' => [['APP_ENV' => 'production'], ['domain' => '*.chat.example.com', 'additional_domains' => ['chat.example.com']], 'https://chat.example.com'],
    'only a wildcard domain' => [['APP_ENV' => 'production'], ['domain' => '*.chat.example.com'], null],
    'no domain yet' => [['APP_ENV' => 'production'], ['domain' => null], null],
    'not Laravel' => [['APP_ENV' => 'production'], ['framework' => 'symfony'], null],
    'Laravel Rust' => [['APP_ENV' => 'production'], ['type' => ApplicationType::Rust, 'framework' => 'laravel-rust'], 'https://chat.example.com'],
    'Laravel Rust from its .env.example' => [['APP_URL' => 'http://localhost:8000'], ['type' => ApplicationType::Rust, 'framework' => 'laravel-rust'], 'https://chat.example.com'],
    'another Rust framework' => [['APP_ENV' => 'production'], ['type' => ApplicationType::Rust, 'framework' => 'axum'], null],
    'Laravel Go' => [['APP_ENV' => 'production'], ['type' => ApplicationType::Go, 'framework' => 'laravel-go'], 'https://chat.example.com'],
    'Laravel Go from its .env.example' => [['APP_URL' => 'http://localhost:8000'], ['type' => ApplicationType::Go, 'framework' => 'laravel-go'], 'https://chat.example.com'],
    'another Go framework' => [['APP_ENV' => 'production'], ['type' => ApplicationType::Go, 'framework' => 'gin'], null],
]);

test('the env file carries the primary domain in place of an APP_URL that only works on a developer\'s computer', function () {
    $written = managedWritten(managedEnvApp(['APP_URL' => 'http://localhost'], false));

    expect($written)->toContain('APP_URL="https://chat.example.com"')
        ->not->toContain('localhost');
});

test('an APP_URL visitors can\'t open is replaced with the app\'s domain where it stands', function (string $line, string $from, string $stored) {
    $application = managedEnvApp([], false, ['env_variables' => "APP_NAME=Chat\n{$line}\nMAIL_FROM=chat@example.com\n"]);

    expect(app(ManagedEnvironment::class)->replaceUnusableUrl($application))->toBe(['from' => $from, 'to' => 'https://chat.example.com'])
        ->and((string) $application->fresh()->env_variables)->toBe("APP_NAME=Chat\n{$stored}\nMAIL_FROM=chat@example.com\n");
})->with([
    'localhost' => ['APP_URL=http://localhost', 'http://localhost', 'APP_URL=https://chat.example.com'],
    'a loopback address and port' => ['APP_URL=http://127.0.0.1:8000', 'http://127.0.0.1:8000', 'APP_URL=https://chat.example.com'],
    'every address' => ['APP_URL=http://0.0.0.0:8000', 'http://0.0.0.0:8000', 'APP_URL=https://chat.example.com'],
    'IPv6 loopback, quoted' => ['APP_URL="http://[::1]:8000"', 'http://[::1]:8000', 'APP_URL="https://chat.example.com"'],
    'a .test name, single quoted' => ["APP_URL='http://chat.test'", 'http://chat.test', "APP_URL='https://chat.example.com'"],
    'a .localhost name, exported' => ['export APP_URL=http://chat.localhost', 'http://chat.localhost', 'export APP_URL=https://chat.example.com'],
    'empty' => ['APP_URL=', '', 'APP_URL=https://chat.example.com'],
    'a wildcard' => ['APP_URL=https://*.chat.example.com', 'https://*.chat.example.com', 'APP_URL=https://chat.example.com'],
]);

test('the first domain without a wildcard takes the place of an APP_URL visitors can\'t open', function () {
    $application = managedEnvApp([], false, ['domain' => '*.chat.example.com', 'additional_domains' => ['chat.example.com'], 'env_variables' => "APP_URL=http://localhost\n"]);

    expect(app(ManagedEnvironment::class)->replaceUnusableUrl($application))->toBe(['from' => 'http://localhost', 'to' => 'https://chat.example.com'])
        ->and((string) $application->fresh()->env_variables)->toBe("APP_URL=https://chat.example.com\n");
});

test('an APP_URL that can be a real address, or one with no domain to take its place, is left as it is', function (string $env, array $attributes) {
    $application = managedEnvApp([], false, ['env_variables' => $env, ...$attributes]);

    expect(app(ManagedEnvironment::class)->replaceUnusableUrl($application))->toBeNull()
        ->and((string) $application->fresh()->env_variables)->toBe($env);
})->with([
    'its own address' => ["APP_URL=https://www.example.org\n", []],
    'a private address' => ["APP_URL=http://192.168.0.20\n", []],
    'its own domain, though it ends in .test' => ["APP_URL=https://chat.test\n", ['domain' => 'chat.test']],
    'its own .localhost domain' => ["APP_URL=http://chat.localhost\n", ['domain' => 'chat.localhost']],
    'not set' => ["APP_NAME=Chat\n", []],
    'no domain yet' => ["APP_URL=http://localhost\n", ['domain' => null]],
    'only a wildcard domain' => ["APP_URL=http://localhost\n", ['domain' => '*.chat.example.com']],
    'not Laravel' => ["APP_URL=http://localhost\n", ['framework' => 'symfony']],
    'variables kept as JSON' => ['{"APP_URL":"http://localhost"}', []],
]);
