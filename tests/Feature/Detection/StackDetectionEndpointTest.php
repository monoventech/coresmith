<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Models\Application;
use App\Models\PackageCredential;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Detection\RepositoryReader;
use App\Services\Git\DeployKeyManager;
use App\Services\Runtime\RepositoryProbe;
use App\Services\SSH\SSHConnectionManager;
use App\Services\Teams\TeamAccess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\CloudBilling;
use Tests\Support\FakeSSHTransport;

afterEach(function () {
    SSHConnectionManager::createTransportUsing(null);
});

/**
 * @return array{User, Server}
 */
function stackEndpointServer(array $server = []): array
{
    $team = Team::factory()->owned()->create();

    return [$team->owner->fresh(), Server::factory()->for($team)->create(['name' => 'web-01', 'status' => ServerStatus::Active, ...$server])];
}

function stackEndpointAnswer(string $fixture, string $installed = ''): FakeSSHTransport
{
    $probe = Process::env([RepositoryProbe::DIRECTORY_VARIABLE => base_path('tests/Fixtures/repositories/' . $fixture)])->input(app(RepositoryProbe::class)->script())->run('bash -s')->output();
    $transport = (new FakeSSHTransport)->respondTo(RepositoryReader::MARKER, "@@commit 9f3c2e1a4b5c6d7e8f9012345678901234567890\n" . $installed . $probe);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return $transport;
}

/**
 * @param  array<string, string>  $query
 */
function stackEndpointGet(User $user, Server $server, array $query): TestResponse
{
    return test()->actingAs($user)->getJson(route('servers.repository-stack', [$server, ...$query]));
}

test('the form\'s detection reads a public repository and fills in a ready Laravel stack', function () {
    [$owner, $server] = stackEndpointServer();
    stackEndpointAnswer('laravel-13');

    stackEndpointGet($owner, $server, ['repository_url' => 'https://github.com/laravel/laravel.git', 'repository_branch' => '13.x'])
        ->assertOk()
        ->assertJsonPath('state', 'read')
        ->assertJsonPath('verdict', 'ready')
        ->assertJsonPath('fields.type', 'php')
        ->assertJsonPath('fields.framework', 'laravel')
        ->assertJsonPath('fields.web_directory', '/public')
        ->assertJsonPath('commit', '9f3c2e1a4b5c6d7e8f9012345678901234567890')
        ->assertJson(fn($json) => $json->whereType('id', 'string')->etc());
});

test('the version shown is the one the deploy would pick from what the server already has', function () {
    [$owner, $server] = stackEndpointServer();
    stackEndpointAnswer('laravel-locked-84', "@@installed php 8.4.11\n@@installed php 8.5.10\n");

    stackEndpointGet($owner, $server, ['repository_url' => 'https://github.com/acme/shop.git', 'repository_branch' => 'main'])
        ->assertJsonPath('fields.version', '8.4.11');
});

test('a repository with a build names the tool its lockfile picks, so the form can say what builds a static site', function (string $fixture, ?array $expected) {
    [$owner, $server] = stackEndpointServer();
    stackEndpointAnswer($fixture);

    stackEndpointGet($owner, $server, ['repository_url' => 'https://github.com/acme/site.git', 'repository_branch' => 'main'])
        ->assertOk()
        ->assertJsonPath('builds_with', $expected);
})->with([
    'bun' => ['vite-outdir', ['tool' => 'Bun', 'lockfile' => 'bun.lock']],
    'npm' => ['sveltekit-static', ['tool' => 'npm', 'lockfile' => 'package-lock.json']],
    'pnpm' => ['astro-paper', ['tool' => 'pnpm', 'lockfile' => 'pnpm-lock.yaml']],
    'no lockfile' => ['vite-no-lockfile', ['tool' => 'npm', 'lockfile' => null]],
    'nothing to build' => ['static-html', null],
]);

test('a git@ url is never read before the app exists', function () {
    [$owner, $server] = stackEndpointServer();
    $transport = stackEndpointAnswer('laravel-13');

    stackEndpointGet($owner, $server, ['repository_url' => 'git@github.com:acme/shop.git', 'repository_branch' => 'main'])
        ->assertOk()
        ->assertJsonPath('state', 'needs_key');

    expect($transport->commands())->toBe([]);
});

function stackEndpointKeyedApp(Server $server, array $attributes = []): Application
{
    return app(DeployKeyManager::class)->ensure(Application::factory()->for($server->team)->for($server)->create([
        'name' => 'shop',
        'type' => ApplicationType::Php,
        'framework' => 'laravel',
        'repository_url' => 'git@github.com:acme/shop.git',
        'repository_branch' => 'main',
        'directory' => '/',
        'web_directory' => '/public',
        'app_size' => 'small',
        'source_provider_id' => null,
        ...$attributes,
    ]));
}

/**
 * @return array<string, string>
 */
function stackEndpointSetup(array $changes = []): array
{
    return ['type' => 'php', 'framework' => 'laravel', 'repository_url' => 'git@github.com:acme/shop.git', 'repository_branch' => 'main', 'directory' => '/', 'web_directory' => '/public', 'app_size' => 'small', ...$changes];
}

function stackEndpointKeyFile(FakeSSHTransport $transport): ?string
{
    return collect(array_keys($transport->uploads()))->first(fn(string $path): bool => str_starts_with($path, DeployKeyManager::KEY_DIR . '/read-'));
}

test('Edit setup reads a git@ repository with the app\'s own deploy key, and the setup saves as checked', function () {
    Queue::fake();
    [$owner, $server] = stackEndpointServer();
    $shop = stackEndpointKeyedApp($server);
    $transport = stackEndpointAnswer('laravel-13');

    $id = stackEndpointGet($owner, $server, ['repository_url' => 'git@github.com:acme/shop.git', 'repository_branch' => 'main', 'application_id' => $shop->id])
        ->assertOk()
        ->assertJsonPath('state', 'read')
        ->assertJsonPath('verdict', 'ready')
        ->json('id');
    $keyFile = (string) stackEndpointKeyFile($transport);

    expect($transport->uploads()[$keyFile] ?? null)->toBe($shop->deploy_key_private)
        ->and($transport->commands())->toContain('rm -f ' . escapeshellarg($keyFile));

    $this->actingAs($owner)->put(route('servers.applications.setup.update', [$server, $shop]), stackEndpointSetup(['app_size' => 'medium', 'detection' => $id]))
        ->assertSessionHasNoErrors();

    expect($shop->fresh()->repository_check)->toBe(['state' => 'passed', 'commit' => '9f3c2e1a4b5c6d7e8f9012345678901234567890']);
});

test('Edit setup reads a git@ address the app moves to with the same key', function () {
    [$owner, $server] = stackEndpointServer();
    $shop = stackEndpointKeyedApp($server);
    $transport = stackEndpointAnswer('laravel-13');

    stackEndpointGet($owner, $server, ['repository_url' => 'git@gitlab.com:acme/shop.git', 'repository_branch' => 'main', 'application_id' => $shop->id])
        ->assertJsonPath('state', 'read');

    expect($transport->uploads()[(string) stackEndpointKeyFile($transport)] ?? null)->toBe($shop->deploy_key_private);
});

test('a deploy key refused on Edit setup says how to add it, and does not stop the setup saving', function (string $output, string $failure) {
    Queue::fake();
    [$owner, $server] = stackEndpointServer();
    $shop = stackEndpointKeyedApp($server);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo(RepositoryReader::MARKER, $output, 128));

    $id = stackEndpointGet($owner, $server, ['repository_url' => 'git@github.com:acme/shop.git', 'repository_branch' => 'main', 'application_id' => $shop->id])
        ->assertJsonPath('state', 'failed')
        ->assertJsonPath('definitive', false)
        ->assertJsonPath('failure', $failure)
        ->json('id');

    $this->actingAs($owner)->put(route('servers.applications.setup.update', [$server, $shop]), stackEndpointSetup(['app_size' => 'medium', 'detection' => $id]))
        ->assertSessionHasNoErrors();

    expect($shop->fresh()->app_size)->toBe('medium');
})->with([
    'refused' => ["git@github.com: Permission denied (publickey).\nfatal: Could not read from remote repository.\n", "github.com refused this app's deploy key, so Coresmith couldn't read git@github.com:acme/shop.git. Copy the public key on the app page and add it to the repository's deploy keys."],
    'unseen' => ["ERROR: Repository not found.\nfatal: Could not read from remote repository.\n", "There's no repository at git@github.com:acme/shop.git that this app's deploy key can read. Check the URL is right and the key is among the repository's deploy keys."],
]);

test('a mistyped host on Edit setup is named as one, not as a refused key', function () {
    [$owner, $server] = stackEndpointServer();
    $shop = stackEndpointKeyedApp($server);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo(RepositoryReader::MARKER, "ssh: Could not resolve hostname gihub.com: nodename nor servname provided, or not known\r\nfatal: Could not read from remote repository.\n", 128));

    stackEndpointGet($owner, $server, ['repository_url' => 'git@gihub.com:acme/shop.git', 'repository_branch' => 'main', 'application_id' => $shop->id])
        ->assertJsonPath('state', 'failed')
        ->assertJsonPath('definitive', false)
        ->assertJsonPath('failure', "web-01 couldn't look up gihub.com. Check its DNS settings, then try again.");
});

test('a branch the app\'s key cannot find is still settled on Edit setup', function () {
    [$owner, $server] = stackEndpointServer();
    $shop = stackEndpointKeyedApp($server);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo(RepositoryReader::MARKER, "warning: Could not find remote branch nope to clone.\nfatal: Remote branch nope not found in upstream origin\n", 128));

    stackEndpointGet($owner, $server, ['repository_url' => 'git@github.com:acme/shop.git', 'repository_branch' => 'nope', 'application_id' => $shop->id])
        ->assertJsonPath('state', 'failed')
        ->assertJsonPath('definitive', true)
        ->assertJsonPath('failure', "Branch nope isn't in the repository. Check the branch name.");
});

test('Edit setup reads nothing with a key the app does not have yet, or one that is not theirs to use', function (string $case) {
    [$owner, $server] = stackEndpointServer();
    $shop = stackEndpointKeyedApp($server);
    $user = $owner;

    if ($case === 'no key yet') {
        $shop->forceFill(['deploy_key_private' => null, 'deploy_key_public' => null])->save();
    } elseif ($case === 'a developer who did not add it') {
        $user = CloudBilling::member($server->team, TeamRole::Developer);
        app(TeamAccess::class)->grant($server->team, $user, $server);
    } elseif ($case === 'on another server') {
        $shop->forceFill(['server_id' => Server::factory()->for($server->team)->create(['status' => ServerStatus::Active])->id])->save();
    } else {
        $other = Team::factory()->owned()->create();
        $shop->forceFill(['team_id' => $other->id, 'server_id' => Server::factory()->for($other)->create()->id])->save();
    }

    $transport = stackEndpointAnswer('laravel-13');

    stackEndpointGet($user, $server, ['repository_url' => 'git@github.com:acme/shop.git', 'repository_branch' => 'main', 'application_id' => $shop->id])
        ->assertOk()
        ->assertJsonPath('state', 'needs_key');

    expect($transport->commands())->toBe([]);
})->with(['no key yet', 'a developer who did not add it', 'on another server', "another team's app"]);

test('a server that does not answer is named as one within ten seconds, so the form can say why', function () {
    [$owner, $server] = stackEndpointServer();
    $transport = (new FakeSSHTransport)->refuseConnections();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    stackEndpointGet($owner, $server, ['repository_url' => 'https://github.com/acme/shop.git', 'repository_branch' => 'main'])
        ->assertJsonPath('state', 'failed')
        ->assertJsonPath('definitive', false)
        ->assertJsonPath('failure', "Coresmith couldn't reach web-01 over SSH, so it couldn't read the repository. Try again once the server is back.");

    expect($transport->connectTimeouts())->toBe([10]);
});

test('detection waits for a server that is not ready', function () {
    [$owner, $server] = stackEndpointServer(['status' => ServerStatus::Creating]);
    $transport = stackEndpointAnswer('laravel-13');

    stackEndpointGet($owner, $server, ['repository_url' => 'https://github.com/laravel/laravel.git', 'repository_branch' => '13.x'])
        ->assertJsonPath('state', 'server_not_ready');

    expect($transport->commands())->toBe([]);
});

test('a read git refused says what to do and that it is settled', function () {
    [$owner, $server] = stackEndpointServer();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo(RepositoryReader::MARKER, "fatal: could not read Username for 'https://github.com': terminal prompts disabled\n", 71));

    stackEndpointGet($owner, $server, ['repository_url' => 'https://github.com/acme/private.git', 'repository_branch' => 'main'])
        ->assertJsonPath('state', 'failed')
        ->assertJsonPath('definitive', true)
        ->assertJson(fn($json) => $json->where('failure', fn(string $failure): bool => str_contains($failure, 'git@'))->etc());
});

test('another team\'s server is refused', function () {
    [, $server] = stackEndpointServer();
    [$stranger] = stackEndpointServer();

    test()->actingAs($stranger)->getJson(route('servers.repository-stack', [$server->id, 'repository_url' => 'https://github.com/laravel/laravel.git', 'repository_branch' => '13.x']))->assertForbidden();
});

test('someone who cannot open the Add an app form cannot read repositories through it either', function () {
    $team = Team::factory()->create();
    $server = Server::factory()->for($team)->create(['name' => 'db']);
    $member = User::factory()->create();
    $team->members()->attach($member, ['role' => TeamRole::Member->value, 'sees_everything' => false]);
    $form = test()->actingAs($member->fresh())->get(route('servers.applications.create', $server))->status();

    expect($form)->toBeGreaterThanOrEqual(400);
    stackEndpointGet($member->fresh(), $server, ['repository_url' => 'https://github.com/laravel/laravel.git', 'repository_branch' => '13.x'])->assertStatus($form);
});

test('a person can read twenty repositories a minute through the form', function () {
    $this->freezeTime();
    [$owner, $server] = stackEndpointServer();
    stackEndpointAnswer('static-html');

    foreach (range(1, 20) as $attempt) {
        stackEndpointGet($owner, $server, ['repository_url' => 'https://github.com/acme/site.git', 'repository_branch' => 'main'])->assertOk();
    }

    stackEndpointGet($owner, $server, ['repository_url' => 'https://github.com/acme/site.git', 'repository_branch' => 'main'])->assertTooManyRequests();
});

test('the form is told which folders hold an app, and a root with none of its own asks for one', function () {
    [$owner, $server] = stackEndpointServer();
    stackEndpointAnswer('empty-repository', "@@manifest apps/api/Gemfile\n@@manifest apps/web/package.json\n");

    stackEndpointGet($owner, $server, ['repository_url' => 'https://github.com/acme/mono.git', 'repository_branch' => 'main'])
        ->assertOk()
        ->assertJsonPath('folders', ['apps/api', 'apps/web'])
        ->assertJsonPath('unsettled.type', "There is no composer.json, Gemfile, requirements.txt, pyproject.toml, go.mod, package.json, deno.json or index.html at the repository's root, so Coresmith can't tell what the app runs on. Pick the folder the app is in.");
});

test('a folder is read on its own, and its messages name it', function () {
    [$owner, $server] = stackEndpointServer();
    stackEndpointAnswer('empty-repository', "@@manifest apps/web/package.json\n");

    stackEndpointGet($owner, $server, ['repository_url' => 'https://github.com/acme/mono.git', 'repository_branch' => 'main', 'directory' => 'apps/web'])
        ->assertOk()
        ->assertJsonPath('folders', ['apps/web'])
        ->assertJsonPath('unsettled.type', "There is no composer.json, Gemfile, requirements.txt, pyproject.toml, go.mod, package.json, deno.json or index.html in apps/web, so Coresmith can't tell what the app runs on.");
});

test('the form names private registries the team has no credentials for, with a way to add them for those who can', function () {
    [$owner, $server] = stackEndpointServer();
    stackEndpointAnswer('laravel-private-registries');

    stackEndpointGet($owner, $server, ['repository_url' => 'https://github.com/acme/shop.git', 'repository_branch' => 'main'])
        ->assertOk()
        ->assertJsonPath('packages', [['host' => 'nova.laravel.com', 'source' => 'Composer'], ['host' => 'npm.pkg.github.com', 'source' => 'npm']])
        ->assertJsonPath('packages_href', route('source-providers.index'));

    PackageCredential::factory()->for($server->team)->create(['target' => 'nova.laravel.com']);
    $developer = CloudBilling::member($server->team, TeamRole::Developer);
    app(TeamAccess::class)->grant($server->team, $developer, $server);
    stackEndpointAnswer('laravel-private-registries');

    stackEndpointGet($developer, $server, ['repository_url' => 'https://github.com/acme/shop.git', 'repository_branch' => 'main'])
        ->assertOk()
        ->assertJsonPath('packages', [['host' => 'npm.pkg.github.com', 'source' => 'npm']])
        ->assertJsonPath('packages_href', null);
});

test('detection lists the repository\'s submodules with where each comes from, and says which ones a deploy could not fetch', function () {
    [$owner, $server] = stackEndpointServer();
    stackEndpointAnswer('static-submodules');

    stackEndpointGet($owner, $server, ['repository_url' => 'https://github.com/acme/site.git', 'repository_branch' => 'main'])
        ->assertOk()
        ->assertJsonPath('submodules', [
            ['path' => 'realworld', 'source' => 'github.com/realworld-apps/realworld', 'refused' => null],
            ['path' => 'theme', 'source' => 'github.com/acme/theme', 'refused' => null],
            ['path' => 'evil', 'source' => 'file:///var/coresmith/apps/other/repo', 'refused' => "The submodule at evil points at file:///var/coresmith/apps/other/repo, which Coresmith can't fetch. Change its url in .gitmodules to an https address."],
        ]);
});

test('a repository without submodules lists none', function () {
    [$owner, $server] = stackEndpointServer();
    stackEndpointAnswer('laravel-13');

    stackEndpointGet($owner, $server, ['repository_url' => 'https://github.com/laravel/laravel.git', 'repository_branch' => '13.x'])
        ->assertOk()
        ->assertJsonPath('submodules', []);
});

test('detection names the env example and the database and Redis it asks for, so the form can pick them', function () {
    [$owner, $server] = stackEndpointServer();
    stackEndpointAnswer('laravel-env-example');

    stackEndpointGet($owner, $server, ['repository_url' => 'https://github.com/acme/shop.git', 'repository_branch' => 'main'])
        ->assertOk()
        ->assertJsonPath('environment', ['example' => '.env.example', 'database' => 'postgresql', 'database_setting' => 'DB_CONNECTION', 'sqlite' => false, 'unkept' => [], 'missing' => [], 'redis' => true, 'horizon' => false]);
});

test('a Laravel repository with Horizon says so, so the form can pick a Redis for its queue', function () {
    [$owner, $server] = stackEndpointServer();
    stackEndpointAnswer('laravel-horizon');

    stackEndpointGet($owner, $server, ['repository_url' => 'https://github.com/acme/jobs.git', 'repository_branch' => 'main'])
        ->assertOk()
        ->assertJsonPath('environment.horizon', true)
        ->assertJsonPath('environment.redis', false);
});

test('a repository without an env example suggests no database', function () {
    [$owner, $server] = stackEndpointServer();
    stackEndpointAnswer('laravel-13');

    stackEndpointGet($owner, $server, ['repository_url' => 'https://github.com/laravel/laravel.git', 'repository_branch' => '13.x'])
        ->assertOk()
        ->assertJsonPath('environment', ['example' => null, 'database' => null, 'database_setting' => null, 'sqlite' => false, 'unkept' => [], 'missing' => [], 'redis' => false, 'horizon' => false]);
});

test('a Laravel Rust or Laravel Go repository whose code trusts no proxy names the file and the line to add', function (string $fixture, string $framework, array $proxy) {
    [$owner, $server] = stackEndpointServer();
    stackEndpointAnswer($fixture);

    stackEndpointGet($owner, $server, ['repository_url' => 'https://github.com/acme/shop.git', 'repository_branch' => 'main'])
        ->assertOk()
        ->assertJsonPath('fields.framework', $framework)
        ->assertJsonPath('proxy', $proxy);
})->with([
    'Laravel Rust' => ['rust-laravel-untrusted', 'laravel-rust', ['file' => 'src/app.rs', 'line' => 'middleware.trust_proxies(["127.0.0.1"])']],
    'Laravel Go' => ['go-laravel-untrusted', 'laravel-go', ['file' => 'bootstrap/app.go', 'line' => 'm.Proxies = []string{"127.0.0.1"}']],
]);

test('a repository of another framework has no proxy line to add', function () {
    [$owner, $server] = stackEndpointServer();
    stackEndpointAnswer('laravel-13');

    stackEndpointGet($owner, $server, ['repository_url' => 'https://github.com/laravel/laravel.git', 'repository_branch' => '13.x'])
        ->assertOk()
        ->assertJsonPath('proxy', null);
});
