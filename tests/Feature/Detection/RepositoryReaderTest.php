<?php

declare(strict_types=1);

use App\Models\Application;
use App\Models\GitHubApp;
use App\Models\Server;
use App\Models\SourceProvider;
use App\Models\Team;
use App\Services\Detection\AppFolders;
use App\Services\Detection\RepositoryAccess;
use App\Services\Detection\RepositoryRead;
use App\Services\Detection\RepositoryReader;
use App\Services\Git\CloneToken;
use App\Services\Git\DeployKeyManager;
use App\Services\Runtime\RepositoryProbe;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use phpseclib3\Crypt\PublicKeyLoader;
use Tests\Support\FakeSSHTransport;

beforeEach(function () {
    Http::preventStrayRequests();
});

function readerRun(FakeSSHTransport $transport, RepositoryAccess $access, string $branch = 'main', string $directory = '/', array $server = []): RepositoryRead
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        return app(RepositoryReader::class)->read(Server::factory()->create(['name' => 'web-01', ...$server]), $access, $branch, $directory);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }
}

function readerCommand(FakeSSHTransport $transport): string
{
    $command = collect($transport->commands())->first(fn(string $command): bool => str_contains($command, RepositoryReader::MARKER));

    expect($command)->not->toBeNull();

    return (string) $command;
}

function readerScript(FakeSSHTransport $transport): string
{
    preg_match("~echo '([A-Za-z0-9+/=]+)' \\| base64 -d~", readerCommand($transport), $matches);

    return (string) base64_decode($matches[1] ?? '', true);
}

function readerAnswer(string $probe): FakeSSHTransport
{
    return (new FakeSSHTransport)->respondTo(RepositoryReader::MARKER, "@@commit 9f3c2e1a4b5c6d7e8f9012345678901234567890\n" . $probe);
}

test("the sparse checkout takes Go files two folders deep, so a Go module's packages can be read before it's cloned", function () {
    $transport = readerAnswer("@@done\n");

    readerRun($transport, RepositoryAccess::public('https://github.com/acme/shop.git'), 'main');

    expect(readerScript($transport))->toContain("'/*.go' '/*/*.go' '/*/*/*.go'");
});

test("the sparse checkout takes a Rust project's binary sources and its members' manifests, so they can be read before it's cloned", function () {
    $transport = readerAnswer("@@done\n");

    readerRun($transport, RepositoryAccess::public('https://github.com/acme/shop.git'), 'main');

    expect(readerScript($transport))->toContain("'/src/main.rs' '/src/bin/*.rs' '/src/bin/*/main.rs' '/*/src/main.rs' '/*/src/bin/*.rs' '/*/*/src/main.rs' '/*/*/src/bin/*.rs'")
        ->and(readerScript($transport))->toContain("'/*/Cargo.toml' '/*/*/Cargo.toml'")
        ->and(readerScript($transport))->toContain("'/Cargo.toml' '/Cargo.lock' '/rust-toolchain.toml'");
});

test('a public repository is read with a sparse checkout of just the probe\'s files, and the folder is removed', function () {
    $transport = readerAnswer('@@file composer.json ' . base64_encode('{"require":{"laravel/framework":"^13.0"}}') . "\n@@has artisan\n@@has public/index.php\n@@done\n");

    $read = readerRun($transport, RepositoryAccess::public('https://github.com/laravel/laravel.git'), '13.x');
    $script = readerScript($transport);

    expect($read->failure)->toBeNull()
        ->and($read->commit)->toBe('9f3c2e1a4b5c6d7e8f9012345678901234567890')
        ->and($read->facts?->complete)->toBeTrue()
        ->and($read->facts?->exists('artisan'))->toBeTrue()
        ->and($script)->toContain("clone --quiet --depth 1 --filter=blob:none --no-checkout --single-branch --branch '13.x' -- 'https://github.com/laravel/laravel.git'")
        ->and($script)->toContain("sparse-checkout set --no-cone '/.tool-versions'")
        ->and($script)->toContain("'/composer.json'")
        ->and($script)->toContain("'/artisan'")
        ->and($script)->toContain("'/.env.example' '/.env.sample' '/.env.dist' '/.env.template'")
        ->and($script)->toContain('git -c core.symlinks=false checkout')
        ->and($script)->toContain('export GIT_TERMINAL_PROMPT=0')
        ->and($script)->toContain("limit='timeout 120'")
        ->and($script)->toContain('$limit git clone')
        ->and($script)->toContain("trap 'rm -rf \"\$dir\"' EXIT")
        ->and($script)->not->toContain('credential.helper')
        ->and($script)->not->toContain('GIT_SSH_COMMAND');
});

test('a read the server turns away says why and what to do', function (Closure $transport, array $server, string $failure) {
    $read = readerRun($transport(), RepositoryAccess::public('https://github.com/laravel/laravel.git'), server: $server);

    expect($read->failure)->toBe($failure)
        ->and($read->definitive)->toBeFalse();
})->with([
    'a changed host key' => [fn() => (new FakeSSHTransport)->setHostKey(FakeSSHTransport::keyNamed('impostor')), ['host_key_fingerprint' => FakeSSHTransport::fingerprintOf('original-key')], "web-01 presented a different host key, so Coresmith didn't read the repository. Review the key on the server page, then try again."],
    'a refused sign-in' => [fn() => (new FakeSSHTransport)->failLogin(), [], "Coresmith couldn't sign in to web-01 over SSH, so it couldn't read the repository. Check the server's SSH key, then try again."],
    'a read that took too long' => [fn() => (new FakeSSHTransport)->timeOutOn(RepositoryReader::MARKER), [], 'web-01 took too long to read the repository. Try again in a minute.'],
    'a dropped connection' => [fn() => (new FakeSSHTransport)->dropConnectionOn(RepositoryReader::MARKER), [], 'Coresmith lost its connection to web-01 while reading the repository. Try again.'],
]);

test('a read that fails for a reason other than the connection is reported', function () {
    Exceptions::fake();
    SSHConnectionManager::createTransportUsing(fn() => throw new RuntimeException('The transport broke.'));

    try {
        $read = app(RepositoryReader::class)->read(Server::factory()->create(['name' => 'web-01']), RepositoryAccess::public('https://github.com/laravel/laravel.git'), 'main', '/');
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    expect($read->failure)->not->toBeNull();
    Exceptions::assertReported(fn(RuntimeException $reported): bool => $reported->getMessage() === 'The transport broke.');
});

test('the read lists the PHP extensions of each PHP on the server', function () {
    $transport = readerAnswer("@@installed php 8.4.25\n@@phpext 8.4.25 bcmath ctype pdo_mysql zend-opcache\n@@done\n");

    $read = readerRun($transport, RepositoryAccess::public('https://github.com/laravel/laravel.git'));

    expect($read->extensions('8.4.25'))->toBe(['bcmath', 'ctype', 'pdo_mysql', 'zend-opcache'])
        ->and($read->extensions('8.3.0'))->toBeNull()
        ->and(readerScript($transport))->toContain('/bin/php -m');
});

test('the read lists the Python versions installed on the server', function () {
    $transport = readerAnswer("@@installed python 3.13.18\n@@installed python 3.14.10\n@@done\n");

    $read = readerRun($transport, RepositoryAccess::public('https://github.com/pallets/flask.git'));

    expect($read->installed('python'))->toBe(['3.13.18', '3.14.10'])
        ->and(readerScript($transport))->toContain('for r in php nodejs bun deno ruby python go java rust; do');
});

test('the read says what kind of machine the server is', function () {
    $transport = readerAnswer("@@arch aarch64\n@@done\n");

    $read = readerRun($transport, RepositoryAccess::public('https://github.com/laravel/laravel.git'));

    expect($read->arch)->toBe('aarch64')
        ->and(readerScript($transport))->toContain('uname -m');
});

test('an app in a subfolder is read from that folder', function () {
    $transport = readerAnswer("@@done\n");

    readerRun($transport, RepositoryAccess::public('https://github.com/acme/mono.git'), 'main', '/apps/web');

    expect(readerScript($transport))->toContain("'/apps/web/package.json'")
        ->and(readerScript($transport))->toContain('app="$dir/repo"/\'apps/web\'');
});

test('a connected GitHub repository is read with a one-hour token that only the read holds, and that is revoked afterwards', function () {
    Http::fake([
        'api.github.com/app/installations/51842/access_tokens' => Http::response(['token' => 'ghs_readtoken0000000000000000000000000', 'expires_at' => '2026-11-13T13:00:00Z'], 201),
        'api.github.com/installation/token' => Http::response(null, 204),
    ]);
    $team = Team::factory()->create();
    $provider = SourceProvider::factory()->for($team)->githubApp(GitHubApp::factory()->for($team)->create())->create(['name' => 'monoventech', 'installation_id' => '51842']);
    $transport = readerAnswer("@@done\n");

    readerRun($transport, RepositoryAccess::github($provider, '70000001', 'monoventech/atlas'));

    $script = readerScript($transport);

    expect($transport->inputFor(RepositoryReader::MARKER))->toBe("ghs_readtoken0000000000000000000000000\n")
        ->and(readerCommand($transport))->toStartWith(RepositoryReader::MARKER . ' bash -c "$(echo ')
        ->and($transport->uploads())->toBe([])
        ->and($script)->toContain("-- 'https://github.com/monoventech/atlas.git'")
        ->and($script)->toContain("IFS= read -r CORESMITH_GIT_TOKEN\nexec </dev/null\n")
        ->and($script)->toContain('GIT_CONFIG_KEY_1=credential.helper')
        ->and($script)->toContain('unset CORESMITH_GIT_TOKEN')
        ->and($script)->not->toContain('ghs_')
        ->and(implode("\n", $transport->commands()))->not->toContain('ghs_')
        ->and(implode("\n", $transport->commands()))->not->toContain(DeployKeyManager::KEY_DIR . '/read-');

    Http::assertSent(fn($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/installation/token'));
});

test('the token reaches git through the read\'s own environment, and only for github.com', function () {
    $ask = fn(string $host) => Process::input("protocol=https\nhost={$host}\n\n")
        ->env([CloneToken::VARIABLE => 'ghs_fromtheread', 'GIT_TERMINAL_PROMPT' => '0', 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_COUNT' => '1', 'GIT_CONFIG_KEY_0' => 'credential.helper', 'GIT_CONFIG_VALUE_0' => app(CloneToken::class)->environmentHelper()])
        ->run('git credential fill');

    $github = $ask('github.com');
    $gitlab = $ask('gitlab.com');

    expect($github->exitCode())->toBe(0)
        ->and($github->output())->toContain("username=x-access-token\npassword=ghs_fromtheread\n")
        ->and($gitlab->exitCode())->not->toBe(0)
        ->and($gitlab->output())->not->toContain('ghs_fromtheread');
});

test('a GitLab repository is read with a key Coresmith adds for the read and takes off again, and no token reaches the server', function () {
    Http::fake([
        'gitlab.com/api/v4/projects/acme%2Fsite/deploy_keys/31' => Http::response(null, 204),
        'gitlab.com/api/v4/projects/acme%2Fsite/deploy_keys' => Http::response(['id' => 31], 201),
    ]);
    $provider = SourceProvider::factory()->create(['type' => 'gitlab', 'name' => 'acme', 'installation_id' => null, 'access_token' => 'gl-secret-token', 'token_expires_at' => now()->addHour()]);
    $transport = readerAnswer("@@done\n");

    readerRun($transport, RepositoryAccess::oauth($provider, '42', 'acme/site', 'git@gitlab.com:acme/site.git'));

    $added = (string) collect(Http::recorded())->first(fn(array $pair): bool => $pair[0]->method() === 'POST')[0]['key'];
    $key = (string) $transport->inputFor(RepositoryReader::MARKER);
    $script = readerScript($transport);

    expect(PublicKeyLoader::load($key)->getPublicKey()->toString('OpenSSH', ['comment' => 'coresmith']))->toBe(trim($added))
        ->and(readerCommand($transport))->toStartWith(RepositoryReader::MARKER . ' ssh-agent bash -c "$(echo ')
        ->and($transport->uploads())->toBe([])
        ->and($script)->toContain("-- 'git@gitlab.com:acme/site.git'")
        ->and($script)->toContain('ssh-add -q -')
        ->and($script)->toContain(escapeshellarg(trim($added)))
        ->and($script)->not->toContain('PRIVATE KEY')
        ->and(implode("\n", [...$transport->commands(), $key]))->not->toContain('gl-secret-token')
        ->and(implode("\n", $transport->commands()))->not->toContain(DeployKeyManager::KEY_DIR . '/read-');
    Http::assertSent(fn($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/deploy_keys') && $request['can_push'] === false && $request['title'] === 'Coresmith: reading for Add an app');
    Http::assertSent(fn($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/deploy_keys/31'));
});

test('a GitLab account that cannot add a key says so, and nothing is read', function (int $status, string $failure) {
    Http::fake(['gitlab.com/api/v4/projects/acme%2Fsite/deploy_keys' => Http::response(['message' => 'Forbidden'], $status)]);
    $provider = SourceProvider::factory()->create(['type' => 'gitlab', 'name' => 'acme', 'installation_id' => null, 'access_token' => 'gl-token', 'token_expires_at' => now()->addHour()]);
    $transport = readerAnswer("@@done\n");

    $read = readerRun($transport, RepositoryAccess::oauth($provider, '42', 'acme/site', 'git@gitlab.com:acme/site.git'));

    expect($read->facts)->toBeNull()
        ->and($read->definitive)->toBeFalse()
        ->and($read->failure)->toBe($failure)
        ->and($transport->uploads())->toBe([])
        ->and($transport->inputs())->toBe([])
        ->and(collect($transport->commands())->contains(fn(string $command): bool => str_contains($command, RepositoryReader::MARKER)))->toBeFalse();
})->with([
    'refused' => [403, "GitLab didn't let Coresmith add a key to read acme/site. It said: Forbidden. Pick the stack yourself, or make acme a maintainer of the repository."],
    'down' => [503, "Coresmith couldn't add a key to read acme/site. GitLab rejected the request: Forbidden."],
]);

test('a GitLab connection that cannot be refreshed says so, and nothing is read', function () {
    $provider = SourceProvider::factory()->create(['type' => 'gitlab', 'name' => 'acme', 'installation_id' => null, 'access_token' => 'gl-old', 'refresh_token' => null, 'token_expires_at' => now()->subHour()]);
    $transport = readerAnswer("@@done\n");

    $read = readerRun($transport, RepositoryAccess::oauth($provider, '42', 'acme/site', 'git@gitlab.com:acme/site.git'));

    expect($read->facts)->toBeNull()
        ->and($read->definitive)->toBeFalse()
        ->and($read->failure)->toBe("Coresmith couldn't add a key to read acme/site. This GitLab connection has expired and cannot be refreshed. Connect it again from Settings, Git.")
        ->and($transport->uploads())->toBe([]);
});

test('a git@ repository is read with the app\'s deploy key, which never reaches the server\'s disk', function () {
    $application = Application::factory()->create(['repository_url' => 'git@gitlab.com:acme/shop.git', 'repository_branch' => 'main']);
    $transport = readerAnswer("@@done\n");

    readerRun($transport, RepositoryAccess::deployKey($application));

    $application->refresh();

    expect($transport->inputFor(RepositoryReader::MARKER))->toBe(rtrim((string) $application->deploy_key_private) . "\n")
        ->and(readerCommand($transport))->toStartWith(RepositoryReader::MARKER . ' ssh-agent bash -c "$(echo ')
        ->and($transport->uploads())->toBe([])
        ->and(readerScript($transport))->toContain(escapeshellarg(trim((string) $application->deploy_key_public)) . ' > "$dir/key.pub"')
        ->and(readerScript($transport))->toContain('export GIT_SSH_COMMAND')
        ->and(readerScript($transport))->toContain('kill "$SSH_AGENT_PID"')
        ->and(implode("\n", $transport->commands()))->not->toContain(DeployKeyManager::KEY_DIR . '/read-')
        ->and(collect($transport->commands())->contains(fn(string $command): bool => str_starts_with($command, "mkdir -p '/etc/coresmith/deploy-keys' && chown root:root '/etc/coresmith/deploy-keys' && chmod 700 '/etc/coresmith/deploy-keys' && ")))->toBeTrue();
});

test('a key read clears the key files older reads left behind, and never an app\'s own', function () {
    $server = Server::factory()->create(['name' => 'web-01']);
    Application::factory()->for($server)->create(['slug' => 'read-0123456789abcdefghij']);
    $application = Application::factory()->for($server)->create(['repository_url' => 'git@gitlab.com:acme/shop.git', 'repository_branch' => 'main']);
    $transport = readerAnswer("@@done\n");
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        app(RepositoryReader::class)->read($server, RepositoryAccess::deployKey($application), 'main', '/');
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    $folder = (string) collect($transport->commands())->first(fn(string $command): bool => str_starts_with($command, 'mkdir -p '));

    expect($folder)->toContain("find '/etc/coresmith/deploy-keys' -maxdepth 1 -type f -regextype posix-extended -regex '.*/read-[a-z0-9]{20}(\\.git-token)?' ! -name 'read-0123456789abcdefghij' ! -name 'read-0123456789abcdefghij.git-token' -delete")
        ->and($folder)->not->toContain($application->slug);
});

test('a key the server cannot load is named as one, not as a refused key', function (int $exitCode, string $output, string $said) {
    $application = Application::factory()->create(['repository_url' => 'git@gitlab.com:acme/shop.git', 'repository_branch' => 'main']);

    $read = readerRun((new FakeSSHTransport)->respondTo(RepositoryReader::MARKER, $output, $exitCode), RepositoryAccess::deployKey($application));

    expect($read->facts)->toBeNull()
        ->and($read->definitive)->toBeFalse()
        ->and($read->failure)->toBe("web-01 couldn't load the key Coresmith reads the repository with. It said: {$said} Check OpenSSH's client is installed on web-01, then try again.");
})->with([
    'a key the agent refuses' => [74, "Error loading key \"(stdin)\": invalid format\n", 'Error loading key "(stdin)": invalid format.'],
    'no agent on the server' => [127, "bash: line 1: ssh-agent: command not found\n", 'bash: line 1: ssh-agent: command not found.'],
]);

test('a server out of disk space is named as one, whichever step ran out', function (int $exitCode, string $output) {
    $application = Application::factory()->create(['repository_url' => 'git@gitlab.com:acme/shop.git', 'repository_branch' => 'main']);

    $read = readerRun((new FakeSSHTransport)->respondTo(RepositoryReader::MARKER, $output, $exitCode), RepositoryAccess::deployKey($application));

    expect($read->facts)->toBeNull()
        ->and($read->definitive)->toBeFalse()
        ->and($read->failure)->toBe("web-01 is out of disk space, so Coresmith couldn't read the repository. Free some space, then try again.");
})->with([
    'the agent' => [1, "mkdtemp: private socket dir: No space left on device\n"],
    'the clone' => [71, "fatal: write error: No space left on device\nfatal: fetch-pack: invalid index-pack output\n"],
]);

test('git failures say what to do and whether they are settled', function (string $output, bool $definitive, string $says) {
    $transport = (new FakeSSHTransport)->respondTo(RepositoryReader::MARKER, $output, 71);

    $read = readerRun($transport, RepositoryAccess::public('https://github.com/acme/private-shop.git'), 'release');

    expect($read->facts)->toBeNull()
        ->and($read->definitive)->toBe($definitive)
        ->and($read->failure)->toContain($says);
})->with([
    'a branch that is not there' => ["warning: Could not find remote branch release to clone.\nfatal: Remote branch release not found in upstream origin\n", true, 'release'],
    'a private repository over https' => ["fatal: could not read Username for 'https://github.com': terminal prompts disabled\n", true, 'git@'],
    'a repository that does not exist' => ["remote: Repository not found.\nfatal: repository 'https://github.com/acme/private-shop.git/' not found\n", true, 'https://github.com/acme/private-shop.git'],
    'dns' => ["fatal: unable to access 'https://github.com/acme/private-shop.git/': Could not resolve host: github.com\n", false, 'web-01'],
    'something else' => ["fatal: the remote end hung up unexpectedly\n", false, 'web-01'],
]);

test('a folder that is not in the repository is settled', function () {
    $read = readerRun(readerAnswer("@@nodir\n"), RepositoryAccess::public('https://github.com/acme/mono.git'), 'main', '/apps/api');

    expect($read->definitive)->toBeTrue()
        ->and($read->failure)->toContain('/apps/api');
});

test('a server Coresmith cannot reach is not settled', function () {
    $read = readerRun((new FakeSSHTransport)->refuseConnections(), RepositoryAccess::public('https://github.com/laravel/laravel.git'));

    expect($read->facts)->toBeNull()
        ->and($read->definitive)->toBeFalse()
        ->and($read->failure)->toContain('web-01');
});

test('the read script checks out only the probe\'s files from a real repository, never follows a link, and cleans up', function () {
    $source = sys_get_temp_dir() . '/coresmith-source-' . Str::random(8);
    File::ensureDirectoryExists($source . '/public');
    File::ensureDirectoryExists($source . '/apps/web');
    File::ensureDirectoryExists($source . '/app');
    File::put($source . '/composer.json', '{"require":{"laravel/framework":"^13.0"}}');
    File::put($source . '/artisan', '#!/usr/bin/env php');
    File::put($source . '/public/index.php', '<?php');
    File::put($source . '/package-lock.json', str_repeat('{"lockfileVersion":3}', 2000));
    File::put($source . '/app/Secret.php', '<?php return "not part of the probe";');
    File::put($source . '/apps/web/package.json', '{"scripts":{"start":"node server.js"}}');
    symlink('/etc/hosts', $source . '/composer.lock');
    $git = fn(string $command) => Process::path($source)->env(['GIT_AUTHOR_NAME' => 'a', 'GIT_AUTHOR_EMAIL' => 'a@example.com', 'GIT_COMMITTER_NAME' => 'a', 'GIT_COMMITTER_EMAIL' => 'a@example.com'])->run($command)->throw();
    $git('git init --quiet --initial-branch=main');
    $git('git config uploadpack.allowFilter true');
    $git('git config uploadpack.allowAnySHA1InWant true');
    $git('git add -A');
    $git('git commit --quiet -m start');
    $scratch = sys_get_temp_dir() . '/coresmith-reader-' . Str::random(8);
    File::ensureDirectoryExists($scratch);
    $leftover = fn(): int => count(glob($scratch . '/coresmith-read.*') ?: []);
    $run = fn(string $directory) => Process::input(app(RepositoryReader::class)->script('file://' . $source, 'main', trim($directory, '/')))->env(['TMPDIR' => $scratch])->run('bash -s');

    $root = $run('/');
    $facts = app(RepositoryProbe::class)->parse($root->output());
    $web = app(RepositoryProbe::class)->parse($run('/apps/web')->output());
    $missing = $run('/apps/api')->output();

    $left = $leftover();
    File::deleteDirectory($source);
    File::deleteDirectory($scratch);

    expect($root->exitCode())->toBe(0)
        ->and($root->output())->toMatch('/^@@commit [0-9a-f]{40}$/m')
        ->and($facts->complete)->toBeTrue()
        ->and($facts->json('composer.json')['require'])->toBe(['laravel/framework' => '^13.0'])
        ->and($facts->exists('artisan'))->toBeTrue()
        ->and($facts->exists('public/index.php'))->toBeTrue()
        ->and($facts->lockfiles)->toBe(['package-lock.json'])
        ->and((string) $facts->file('composer.lock'))->not->toContain('localhost')
        ->and($root->output())->not->toContain(base64_encode('<?php return "not part of the probe";'))
        ->and($web->script('start'))->toBeTrue()
        ->and($missing)->toContain('@@nodir')
        ->and($left)->toBe(0);
});

test('a read with a key gives the key to an agent that is gone right after checkout, and ssh is offered no other key', function (string $directory, Closure $read) {
    $source = sys_get_temp_dir() . '/coresmith-keyed-' . Str::random(8);
    $scratch = sys_get_temp_dir() . '/coresmith-reader-' . Str::random(8);
    File::ensureDirectoryExists($source . '/public');
    File::ensureDirectoryExists($scratch . '/bin');
    File::put($source . '/composer.json', '{"require":{"laravel/framework":"^13.0"}}');
    File::put($source . '/artisan', '#!/usr/bin/env php');
    File::put($source . '/public/index.php', '<?php');
    $git = fn(string $command) => Process::path($source)->env(['GIT_AUTHOR_NAME' => 'a', 'GIT_AUTHOR_EMAIL' => 'a@example.com', 'GIT_COMMITTER_NAME' => 'a', 'GIT_COMMITTER_EMAIL' => 'a@example.com'])->run($command)->throw();
    $git('git init --quiet --initial-branch=main');
    $git('git config uploadpack.allowFilter true');
    $git('git config uploadpack.allowAnySHA1InWant true');
    $git('git add -A');
    $git('git commit --quiet -m start');
    File::put($scratch . '/bin/ssh', <<<'BASH'
    #!/bin/bash
    while [ $# -gt 0 ]; do
      case "$1" in
        -i) identity=$2; shift 2 ;;
        -o) options="$options $2"; shift 2 ;;
        *) break ;;
      esac
    done
    { printf 'identity %s\n' "$(cat "$identity")"; printf 'options%s\n' "$options"; printf 'agent %s %s\n' "$SSH_AGENT_PID" "$SSH_AUTH_SOCK"; ssh-add -L 2>&1 | sed 's/^/holds /'; } >> "$CORESMITH_FAKE_SSH_LOG"
    exec git-upload-pack "$CORESMITH_FAKE_SSH_SOURCE"
    BASH);
    File::put($scratch . '/bin/uname', <<<'BASH'
    #!/bin/bash
    for i in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18 19 20; do
      ssh-add -l >/dev/null 2>&1
      [ $? -eq 2 ] && break
      sleep 0.1
    done
    ssh-add -l >/dev/null 2>&1
    if [ $? -eq 2 ]; then echo 'after checkout no agent' >> "$CORESMITH_FAKE_SSH_LOG"; else echo 'after checkout agent still up' >> "$CORESMITH_FAKE_SSH_LOG"; fi
    exec /usr/bin/uname "$@"
    BASH);
    chmod($scratch . '/bin/ssh', 0755);
    chmod($scratch . '/bin/uname', 0755);
    $application = Application::factory()->create(['repository_url' => 'git@git.example.invalid:acme/shop.git', 'repository_branch' => 'main']);
    $transport = readerAnswer("@@done\n");
    readerRun($transport, RepositoryAccess::deployKey($application), 'main', $directory);
    $public = trim((string) $application->refresh()->deploy_key_public);

    $run = Process::input((string) $transport->inputFor(RepositoryReader::MARKER))
        ->env(['PATH' => $scratch . '/bin:' . getenv('PATH'), 'TMPDIR' => $scratch, 'CORESMITH_FAKE_SSH_LOG' => $scratch . '/ssh.log', 'CORESMITH_FAKE_SSH_SOURCE' => $source])
        ->run(['bash', '-c', readerCommand($transport)]);

    $log = (string) @file_get_contents($scratch . '/ssh.log');
    preg_match_all('/^identity (.*)$/m', $log, $identities);
    preg_match_all('/^holds (.*)$/m', $log, $held);
    preg_match_all('/^agent (\d+) (\S+)$/m', $log, $agents);
    $gone = fn(): bool => collect($agents[1])->every(fn(string $pid): bool => !Process::run(['kill', '-0', $pid])->successful()) && collect($agents[2])->every(fn(string $socket): bool => !file_exists($socket));

    foreach (range(1, 20) as $ignored) {
        if ($gone()) {
            break;
        }

        usleep(100_000);
    }

    $ended = $gone();
    $left = glob($scratch . '/coresmith-read.*') ?: [];
    File::deleteDirectory($source);
    File::deleteDirectory($scratch);

    expect($run->exitCode())->toBe(0)
        ->and($read($run->output()))->toBeTrue()
        ->and($identities[1])->not->toBeEmpty()
        ->and(array_unique($identities[1]))->toBe([$public])
        ->and(count($held[1]))->toBe(count($identities[1]))
        ->and(collect($held[1])->every(fn(string $key): bool => str_starts_with($key, implode(' ', array_slice(explode(' ', $public), 0, 2)))))->toBeTrue()
        ->and($log)->toContain('IdentitiesOnly=yes')
        ->and($log)->toContain('IdentityAgent=SSH_AUTH_SOCK')
        ->and($log)->toContain("after checkout no agent\n")
        ->and($ended)->toBeTrue()
        ->and($left)->toBe([]);
})->with([
    'the whole repository' => ['/', fn(string $output): bool => app(RepositoryProbe::class)->parse($output)->exists('artisan')],
    'a folder that is really a file' => ['public/index.php', fn(string $output): bool => str_contains($output, "@@nodir\n")],
]);

test('a token read hands git the token while it clones, and no credential at all after the checkout', function () {
    Http::fake([
        'api.github.com/app/installations/51842/access_tokens' => Http::response(['token' => 'ghs_readtoken0000000000000000000000000', 'expires_at' => '2026-11-13T13:00:00Z'], 201),
        'api.github.com/installation/token' => Http::response(null, 204),
    ]);
    $team = Team::factory()->create();
    $provider = SourceProvider::factory()->for($team)->githubApp(GitHubApp::factory()->for($team)->create())->create(['name' => 'monoventech', 'installation_id' => '51842']);
    $transport = readerAnswer("@@done\n");
    readerRun($transport, RepositoryAccess::github($provider, '70000001', 'monoventech/atlas'));
    $source = sys_get_temp_dir() . '/coresmith-tokened-' . Str::random(8);
    $scratch = sys_get_temp_dir() . '/coresmith-reader-' . Str::random(8);
    File::ensureDirectoryExists($source);
    File::ensureDirectoryExists($scratch . '/bin');
    File::put($source . '/composer.json', '{"require":{"laravel/framework":"^13.0"}}');
    File::put($source . '/artisan', '#!/usr/bin/env php');
    $git = fn(string $command) => Process::path($source)->env(['GIT_AUTHOR_NAME' => 'a', 'GIT_AUTHOR_EMAIL' => 'a@example.com', 'GIT_COMMITTER_NAME' => 'a', 'GIT_COMMITTER_EMAIL' => 'a@example.com'])->run($command)->throw();
    $git('git init --quiet --initial-branch=main');
    $git('git add -A');
    $git('git commit --quiet -m start');
    File::put($scratch . '/bin/git', <<<'BASH'
    #!/bin/bash
    ask() { printf 'protocol=https\nhost=github.com\n\n' | "$CORESMITH_REAL_GIT" credential fill 2>/dev/null | grep '^password=' || echo 'no password'; }
    case "$1" in
      clone)
        echo "while cloning: $(ask)" >> "$CORESMITH_FAKE_GIT_LOG"
        for last; do :; done
        exec "$CORESMITH_REAL_GIT" clone --quiet --no-checkout "$CORESMITH_FAKE_SOURCE" "$last"
        ;;
      rev-parse)
        echo "after checkout: $(ask)" >> "$CORESMITH_FAKE_GIT_LOG"
        ;;
    esac
    exec "$CORESMITH_REAL_GIT" "$@"
    BASH);
    chmod($scratch . '/bin/git', 0755);

    $run = Process::input((string) $transport->inputFor(RepositoryReader::MARKER))
        ->env(['PATH' => $scratch . '/bin:' . getenv('PATH'), 'HOME' => $scratch, 'GIT_CONFIG_NOSYSTEM' => '1', 'TMPDIR' => $scratch, 'CORESMITH_REAL_GIT' => trim(Process::run('command -v git')->output()), 'CORESMITH_FAKE_GIT_LOG' => $scratch . '/git.log', 'CORESMITH_FAKE_SOURCE' => $source])
        ->run(['bash', '-c', readerCommand($transport)]);

    $log = (string) @file_get_contents($scratch . '/git.log');
    $facts = app(RepositoryProbe::class)->parse($run->output());
    File::deleteDirectory($source);
    File::deleteDirectory($scratch);

    expect($run->exitCode())->toBe(0)
        ->and($facts->exists('artisan'))->toBeTrue()
        ->and($log)->toBe("while cloning: password=ghs_readtoken0000000000000000000000000\nafter checkout: no password\n");
});

test('the read lists the folders that hold an app, three folders deep at most, leaving out dependencies, hidden folders and build output', function () {
    $source = sys_get_temp_dir() . '/coresmith-folders-' . Str::random(8);

    foreach ([
        'composer.json' => '{}',
        'apps/web/package.json' => '{}',
        'apps/web/public/index.html' => '<html>',
        'apps/web/dist/index.html' => '<html>',
        'apps/api/Gemfile' => "gem 'rack'",
        'services/edge/deno.json' => '{}',
        'site/index.html' => '<html>',
        'src/index.html' => '<html>',
        'a/b/c/package.json' => '{}',
        'a/b/c/d/package.json' => '{}',
        'node_modules/left-pad/package.json' => '{}',
        'vendor/acme/lib/composer.json' => '{}',
        '.github/actions/check/package.json' => '{}',
    ] as $path => $content) {
        File::ensureDirectoryExists(dirname($source . '/' . $path));
        File::put($source . '/' . $path, $content);
    }

    $git = fn(string $command) => Process::path($source)->env(['GIT_AUTHOR_NAME' => 'a', 'GIT_AUTHOR_EMAIL' => 'a@example.com', 'GIT_COMMITTER_NAME' => 'a', 'GIT_COMMITTER_EMAIL' => 'a@example.com'])->run($command)->throw();
    $git('git init --quiet --initial-branch=main');
    $git('git config uploadpack.allowFilter true');
    $git('git config uploadpack.allowAnySHA1InWant true');
    $git('git add -A');
    $git('git commit --quiet -m start');

    $output = Process::input(app(RepositoryReader::class)->script('file://' . $source, 'main', ''))->run('bash -s')->output();

    File::deleteDirectory($source);

    expect(AppFolders::in($output))->toBe(['a/b/c', 'apps/api', 'apps/web', 'services/edge', 'site']);
});

test('Python apps in folders are offered by their dependency list, and a virtualenv is not', function () {
    $source = sys_get_temp_dir() . '/coresmith-py-folders-' . Str::random(8);

    foreach ([
        'backend/pyproject.toml' => "[project]\nname = 'api'\n",
        'examples/javascript/pyproject.toml' => "[project]\nname = 'js_example'\n",
        'services/worker/requirements.txt' => "celery\n",
        'billing/Pipfile' => "[packages]\n",
        'venv/requirements.txt' => "pip\n",
        'site-packages/requirements.txt' => "pip\n",
    ] as $path => $content) {
        File::ensureDirectoryExists(dirname($source . '/' . $path));
        File::put($source . '/' . $path, $content);
    }

    $git = fn(string $command) => Process::path($source)->env(['GIT_AUTHOR_NAME' => 'a', 'GIT_AUTHOR_EMAIL' => 'a@example.com', 'GIT_COMMITTER_NAME' => 'a', 'GIT_COMMITTER_EMAIL' => 'a@example.com'])->run($command)->throw();
    $git('git init --quiet --initial-branch=main');
    $git('git config uploadpack.allowFilter true');
    $git('git config uploadpack.allowAnySHA1InWant true');
    $git('git add -A');
    $git('git commit --quiet -m start');

    $output = Process::input(app(RepositoryReader::class)->script('file://' . $source, 'main', ''))->run('bash -s')->output();

    File::deleteDirectory($source);

    expect(AppFolders::in($output))->toBe(['backend', 'billing', 'examples/javascript', 'services/worker']);
});

test('the folders a read finds come back with it', function () {
    $read = readerRun(readerAnswer("@@manifest apps/web/package.json\n@@manifest apps/web/public/index.html\n@@manifest packages/ui/package.json\n@@manifest node_modules/x/package.json\n@@done\n"), RepositoryAccess::public('https://github.com/acme/mono.git'));

    expect($read->folders)->toBe(['apps/web', 'packages/ui']);
});

test('Go modules in folders are offered by their go.mod, and vendored modules are not', function () {
    $source = sys_get_temp_dir() . '/coresmith-go-folders-' . Str::random(8);

    foreach ([
        'run/helloworld/go.mod' => "module example.com/helloworld\n\ngo 1.25.0\n",
        'heroku/go.mod' => "module main\n\ngo 1.26.0\n",
        'heroku/vendor/github.com/acme/lib/go.mod' => "module github.com/acme/lib\n",
    ] as $path => $content) {
        File::ensureDirectoryExists(dirname($source . '/' . $path));
        File::put($source . '/' . $path, $content);
    }

    $git = fn(string $command) => Process::path($source)->env(['GIT_AUTHOR_NAME' => 'a', 'GIT_AUTHOR_EMAIL' => 'a@example.com', 'GIT_COMMITTER_NAME' => 'a', 'GIT_COMMITTER_EMAIL' => 'a@example.com'])->run($command)->throw();
    $git('git init --quiet --initial-branch=main');
    $git('git config uploadpack.allowFilter true');
    $git('git config uploadpack.allowAnySHA1InWant true');
    $git('git add -A');
    $git('git commit --quiet -m start');

    $output = Process::input(app(RepositoryReader::class)->script('file://' . $source, 'main', ''))->run('bash -s')->output();

    File::deleteDirectory($source);

    expect(AppFolders::in($output))->toBe(['heroku', 'run/helloworld']);
});

test('Rust crates in folders are offered by their Cargo.toml', function () {
    $source = sys_get_temp_dir() . '/coresmith-rust-folders-' . Str::random(8);

    foreach ([
        'services/api/Cargo.toml' => "[package]\nname = \"api\"\n",
        'services/api/src/main.rs' => "fn main() {}\n",
        'tools/seed/Cargo.toml' => "[package]\nname = \"seed\"\n",
    ] as $path => $content) {
        File::ensureDirectoryExists(dirname($source . '/' . $path));
        File::put($source . '/' . $path, $content);
    }

    $git = fn(string $command) => Process::path($source)->env(['GIT_AUTHOR_NAME' => 'a', 'GIT_AUTHOR_EMAIL' => 'a@example.com', 'GIT_COMMITTER_NAME' => 'a', 'GIT_COMMITTER_EMAIL' => 'a@example.com'])->run($command)->throw();
    $git('git init --quiet --initial-branch=main');
    $git('git config uploadpack.allowFilter true');
    $git('git config uploadpack.allowAnySHA1InWant true');
    $git('git add -A');
    $git('git commit --quiet -m start');

    $output = Process::input(app(RepositoryReader::class)->script('file://' . $source, 'main', ''))->run('bash -s')->output();

    File::deleteDirectory($source);

    expect(AppFolders::in($output))->toBe(['services/api', 'tools/seed']);
});

test('a lockfile is found in a folder that holds a great many files', function () {
    $source = sys_get_temp_dir() . '/coresmith-crowded-' . Str::random(8);
    File::ensureDirectoryExists($source);
    File::put($source . '/package.json', '{"scripts":{"start":"node server.js"}}');
    File::put($source . '/pnpm-lock.yaml', "lockfileVersion: '9.0'\n");

    foreach (range(1, 2000) as $n) {
        File::put($source . '/' . sprintf('zz-%04d-', $n) . str_repeat('x', 150), '');
    }

    $git = fn(string $command) => Process::path($source)->env(['GIT_AUTHOR_NAME' => 'a', 'GIT_AUTHOR_EMAIL' => 'a@example.com', 'GIT_COMMITTER_NAME' => 'a', 'GIT_COMMITTER_EMAIL' => 'a@example.com'])->run($command)->throw();
    $git('git init --quiet --initial-branch=main');
    $git('git config uploadpack.allowFilter true');
    $git('git config uploadpack.allowAnySHA1InWant true');
    $git('git add -A');
    $git('git commit --quiet -m start');

    $result = Process::input(app(RepositoryReader::class)->script('file://' . $source, 'main', ''))->run('bash -s');

    File::deleteDirectory($source);

    expect($result->exitCode())->toBe(0)
        ->and(app(RepositoryProbe::class)->parse($result->output())->lockfiles)->toBe(['pnpm-lock.yaml']);
});
