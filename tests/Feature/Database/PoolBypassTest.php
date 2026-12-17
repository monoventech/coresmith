<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DatabaseType;
use App\Enums\PoolMode;
use App\Jobs\CheckDomainReach;
use App\Jobs\DeployApplication;
use App\Models\Application;
use App\Models\DatabasePool;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Services\Database\Pool\PoolBypass;
use App\Services\Deployment\DeploymentCommands;
use App\Services\Runtime\AsdfManager;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Bus;
use Symfony\Component\Process\Process;
use Tests\Support\FakeSSHTransport;

beforeEach(fn() => Bus::fake([CheckDomainReach::class]));

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

function bypassApplication(PoolMode $mode = PoolMode::Transaction, string $state = DatabasePool::ON, array $attributes = []): Application
{
    $application = Application::factory()->create(['slug' => 'my-app', 'domain' => 'app.example.com', 'type' => ApplicationType::Ruby, 'framework' => 'rails', 'run_migrations' => true, 'base_port' => 8000, ...$attributes]);
    $database = ManagedDatabase::factory()->for($application->server)->for($application->team)->create(['type' => DatabaseType::Postgresql, 'port' => 5432, 'status' => ManagedDatabase::READY]);
    $application->databases()->attach($database);
    DatabasePool::factory()->for($database, 'database')->create(['mode' => $mode, 'state' => $state]);

    return $application;
}

function bypassDeploy(Application $application): FakeSSHTransport
{
    $transport = (new FakeSSHTransport)->respondTo('df /', "40\n", 0);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    (new DeployApplication(Deployment::factory()->for($application)->create(), '20261217090000'))->handle(app(SSHConnectionManager::class), new DeploymentCommands(new AsdfManager));

    return $transport;
}

test('whatever held the address of the pool holds the one of PostgreSQL, and nothing else changes', function () {
    $command = PoolBypass::around(bypassApplication(), 'printf "%s\n" "$DATABASE_URL" "$DB_PORT" "$SPRING_DATASOURCE_URL" "$GREETING" "$CACHE_URL"');
    $process = new Process(['bash', '-c', $command], null, [
        'DATABASE_URL' => 'postgresql://shop:p%3A%2Fw$x@127.0.0.1:6432/shop?schema=a b',
        'DB_PORT' => '6432',
        'SPRING_DATASOURCE_URL' => 'jdbc:postgresql://10.206.0.7:6432/shop',
        'GREETING' => "it's \"6432\" * here",
        'CACHE_URL' => 'redis://127.0.0.1:6379',
    ]);
    $process->mustRun();

    expect($process->getOutput())->toBe(implode("\n", [
        'postgresql://shop:p%3A%2Fw$x@127.0.0.1:5432/shop?schema=a b',
        '5432',
        'jdbc:postgresql://10.206.0.7:5432/shop',
        "it's \"6432\" * here",
        'redis://127.0.0.1:6379',
    ]) . "\n")->and($process->getErrorOutput())->toBe('');
});

test('a deploy runs migrations past the pool, and nothing else', function () {
    $commands = collect(bypassDeploy(bypassApplication())->commands());
    $holding = fn(string $part): string => (string) $commands->first(fn(string $command): bool => str_contains($command, $part));

    expect($holding('rails db:migrate'))->toContain('compgen -e')->toContain(':6432/:5432')
        ->and($holding('rails assets:precompile'))->not->toBe('')->not->toContain('compgen')
        ->and(Deployment::query()->sole()->log)->toContain('migrations: straight on PostgreSQL, not through the pool')->not->toContain('compgen');
});

test('a deploy script of your own goes past the pool too', function () {
    $transport = bypassDeploy(bypassApplication(attributes: ['custom_blueprint' => "bin/rails db:migrate\n"]));

    expect(collect($transport->uploads())->flatten()->contains(fn(mixed $text): bool => is_string($text) && str_contains($text, 'compgen -e') && str_contains($text, 'bin/rails db:migrate')))->toBeTrue();
});

test('apps that get a connection each, keep their settings in the release, or have no pool are left as they are', function (PoolMode $mode, string $state, ApplicationType $type) {
    expect(PoolBypass::around(bypassApplication($mode, $state, ['type' => $type]), 'migrate it'))->toBe('migrate it');
})->with([
    'one for each request' => [PoolMode::Session, DatabasePool::ON, ApplicationType::Ruby],
    'a pool that never started' => [PoolMode::Transaction, DatabasePool::FAILED, ApplicationType::Ruby],
    'PHP' => [PoolMode::Transaction, DatabasePool::ON, ApplicationType::Php],
]);
