<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DeploymentStatus;
use App\Enums\ServerStatus;
use App\Enums\SourceProviderType;
use App\Enums\TeamRole;
use App\Exceptions\GitProviderException;
use App\Http\Controllers\Settings\SourceProviderConnectController;
use App\Jobs\AdoptStrandedApplications;
use App\Jobs\LinkRepository;
use App\Jobs\PostCommitStatus;
use App\Jobs\UnlinkRepository;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\SourceProvider;
use App\Models\Team;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\AutoDeploy\AutoDeployStatus;
use App\Services\Detection\RepositoryReader;
use App\Services\Git\DeployKeyManager;
use App\Services\Git\GitProviderFactory;
use App\Services\Git\OAuthRelinker;
use App\Services\Runtime\RepositoryProbe;
use App\Services\SSH\SSHConnectionManager;
use App\Services\Teams\TeamAccess;
use App\Services\Teams\TeamLinks;
use App\Services\Teams\TeamUrls;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\CloudBilling;
use Tests\Support\FakeSSHTransport;

const GIT_HOSTS_BITBUCKET_ID = '7a1f0c2e-1b2c-4d3e-8f90-a1b2c3d4e5f6';

/**
 * @return array{Team, User, Server, SourceProvider}
 */
function gitHostsTeam(SourceProviderType $type = SourceProviderType::GitLab, array $connection = []): array
{
    $team = Team::factory()->owned()->create();
    $server = Server::factory()->for($team)->create(['name' => 'web-1', 'status' => ServerStatus::Active]);

    return [$team, $team->owner->fresh(), $server, gitHostsConnection($team, $type, $connection)];
}

function gitHostsConnection(Team $team, SourceProviderType $type = SourceProviderType::GitLab, array $attributes = []): SourceProvider
{
    return SourceProvider::factory()->for($team)->create([
        'type' => $type->value,
        'name' => $type === SourceProviderType::GitLab ? 'acme-gl' : 'acme-bb',
        'installation_id' => null,
        'access_token' => $type === SourceProviderType::GitLab ? 'gl-token' : 'bb-token',
        'refresh_token' => 'refresh',
        'token_expires_at' => now()->addHour(),
        'scopes' => $type->scopes(),
        'connected_by' => $team->owner_id,
        ...$attributes,
    ]);
}

function gitHostsFakeGitLab(int $keyStatus = 201, array $keys = []): void
{
    Http::fake([
        'gitlab.com/api/v4/projects/acme%2Fsite/repository/branches*' => Http::response([['name' => 'main'], ['name' => 'develop']]),
        'gitlab.com/api/v4/projects/acme%2Fsite/deploy_keys?*' => Http::response($keys),
        'gitlab.com/api/v4/projects/acme%2Fsite/deploy_keys/7' => Http::response(null, 204),
        'gitlab.com/api/v4/projects/acme%2Fsite/deploy_keys' => $keyStatus === 201 ? Http::response(['id' => 7], 201) : Http::response(['message' => '403 Forbidden'], $keyStatus),
        'gitlab.com/api/v4/projects/acme%2Fsite/hooks/9' => Http::response(null, 204),
        'gitlab.com/api/v4/projects/acme%2Fsite/hooks' => Http::response(['id' => 9], 201),
        'gitlab.com/api/v4/projects/acme%2Fsite/statuses/*' => Http::response(['id' => 1], 201),
        'gitlab.com/api/v4/projects?*' => Http::response([[
            'id' => 42,
            'path_with_namespace' => 'acme/site',
            'ssh_url_to_repo' => 'git@gitlab.com:acme/site.git',
            'default_branch' => 'main',
            'visibility' => 'private',
        ]]),
    ]);
}

function gitHostsFakeBitbucket(): void
{
    Http::fake([
        'api.bitbucket.org/2.0/repositories/acme/site/refs/branches*' => Http::response(['values' => [['name' => 'main'], ['name' => 'release']]]),
        'api.bitbucket.org/2.0/repositories/acme/site/deploy-keys?*' => Http::response(['values' => []]),
        'api.bitbucket.org/2.0/repositories/acme/site/deploy-keys/11' => Http::response(null, 204),
        'api.bitbucket.org/2.0/repositories/acme/site/deploy-keys' => Http::response(['id' => 11], 201),
        'api.bitbucket.org/2.0/repositories/acme/site/hooks' => Http::response(['uuid' => '{0b3c0f5e-1111-4222-8333-944455556666}'], 201),
        'api.bitbucket.org/2.0/repositories?*' => Http::response(['values' => [[
            'uuid' => '{' . GIT_HOSTS_BITBUCKET_ID . '}',
            'full_name' => 'acme/site',
            'is_private' => true,
            'mainbranch' => ['name' => 'main'],
            'links' => ['clone' => [['name' => 'ssh', 'href' => 'git@bitbucket.org:acme/site.git']]],
        ]]]),
    ]);
}

function gitHostsApp(Team $team, Server $server, SourceProvider $connection, array $attributes = []): Application
{
    return Application::factory()->for($team)->for($server)->create([
        'name' => 'Site',
        'slug' => 'site',
        'source_provider_id' => $connection->id,
        'repository_id' => '42',
        'repository_url' => 'git@gitlab.com:acme/site.git',
        'repository_provider' => 'gitlab',
        'repository_branch' => 'main',
        ...$attributes,
    ]);
}

function gitHostsPayload(SourceProvider $connection, string $repositoryId = '42'): array
{
    return [
        'name' => 'Site',
        'type' => ApplicationType::Php->value,
        'repository_branch' => 'main',
        'directory' => '/',
        'web_directory' => '/public',
        'app_size' => 'small',
        'source_provider_id' => $connection->id,
        'repository_id' => $repositoryId,
    ];
}

function gitHostsLink(Application $application): Application
{
    (new LinkRepository($application))->handle(app(GitProviderFactory::class), app(DeployKeyManager::class), app(TeamUrls::class));

    return $application->fresh();
}

function gitHostsReadScript(FakeSSHTransport $transport): string
{
    $command = (string) collect($transport->commands())->first(fn(string $command): bool => str_contains($command, RepositoryReader::MARKER));
    preg_match("~echo '([A-Za-z0-9+/=]+)' \\| base64 -d~", $command, $encoded);

    return (string) base64_decode($encoded[1] ?? '', true);
}

function gitHostsReading(string $output = "@@commit 9f3c2e1a4b5c6d7e8f9012345678901234567890\n@@done\n", int $exitCode = 0): FakeSSHTransport
{
    $transport = (new FakeSSHTransport)->respondTo(RepositoryReader::MARKER, $output, $exitCode);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return $transport;
}

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
});

afterEach(function () {
    SSHConnectionManager::createTransportUsing(null);
});

test("the repository picker lists a GitLab account's repositories and their branches", function () {
    gitHostsFakeGitLab();
    [, $owner, , $connection] = gitHostsTeam();

    $this->actingAs($owner)->getJson(route('source-providers.repositories', $connection))
        ->assertOk()
        ->assertExactJson(['repositories' => [['id' => '42', 'full_name' => 'acme/site', 'default_branch' => 'main', 'private' => true]], 'total' => 1, 'truncated' => false]);

    $this->actingAs($owner)->getJson(route('source-providers.branches', [$connection, '42']))
        ->assertOk()
        ->assertExactJson(['branches' => ['main', 'develop'], 'default' => 'main']);

    $this->actingAs($owner)->getJson(route('source-providers.branches', [$connection, '99']))
        ->assertNotFound()
        ->assertExactJson(['message' => "GitLab doesn't show that repository to the account Coresmith is connected as. Pick another, or check that acme-gl can see it."]);
});

test('a Bitbucket repository is picked by its id, which is not a number', function () {
    gitHostsFakeBitbucket();
    [, $owner, , $connection] = gitHostsTeam(SourceProviderType::Bitbucket);

    $this->actingAs($owner)->getJson(route('source-providers.repositories', $connection))
        ->assertOk()
        ->assertJsonPath('repositories', [['id' => GIT_HOSTS_BITBUCKET_ID, 'full_name' => 'acme/site', 'default_branch' => 'main', 'private' => true]]);

    $this->actingAs($owner)->getJson(route('source-providers.branches', [$connection, GIT_HOSTS_BITBUCKET_ID]))
        ->assertOk()
        ->assertExactJson(['branches' => ['main', 'release'], 'default' => 'main']);

    Http::assertSent(fn(Request $request): bool => $request->url() === 'https://api.bitbucket.org/2.0/repositories?role=member&pagelen=100');
    Http::assertSent(fn(Request $request): bool => $request->url() === 'https://api.bitbucket.org/2.0/repositories/acme/site/refs/branches?pagelen=100');
});

test('a GitLab connection without a token is a not found and asks GitLab nothing', function () {
    [, $owner, , $connection] = gitHostsTeam(connection: ['access_token' => null]);

    $this->actingAs($owner)->getJson(route('source-providers.repositories', $connection))->assertNotFound();
    $this->actingAs($owner)->getJson(route('source-providers.branches', [$connection, '42']))->assertNotFound();
    Http::assertNothingSent();
});

test('a GitLab that will not send the list is a bad gateway that names it', function () {
    Http::fake(['gitlab.com/api/v4/projects?*' => Http::response(['message' => '401 Unauthorized'], 401)]);
    [, $owner, , $connection] = gitHostsTeam();

    $this->actingAs($owner)->getJson(route('source-providers.repositories', $connection))
        ->assertStatus(502)
        ->assertJsonPath('message', fn(string $message): bool => str_starts_with($message, 'GitLab did not send the repository list.'));
});

test('Add an app offers the GitLab account to people who see everything, and nobody else', function () {
    [$team, $owner, $server, $connection] = gitHostsTeam();
    $developer = User::factory()->create();
    $team->members()->attach($developer, ['role' => TeamRole::Developer->value, 'sees_everything' => false]);
    app(TeamAccess::class)->grant($team, $developer->fresh(), $server);

    $this->actingAs($owner)->get(route('servers.applications.create', $server))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->where('git.connections', [['id' => $connection->id, 'provider' => 'GitLab', 'account' => 'acme-gl', 'repositories_href' => route('source-providers.repositories', $connection), 'manage_url' => null]]));

    $this->actingAs($developer->fresh())->get(route('servers.applications.create', $server))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->where('git.connections', []));
});

test('adding an app from GitLab keeps its SSH address and the connection, then links the repository', function () {
    gitHostsFakeGitLab();
    [, $owner, $server, $connection] = gitHostsTeam();

    $this->actingAs($owner)->post(route('servers.applications.store', $server), gitHostsPayload($connection))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $application = Application::query()->where('name', 'Site')->sole();

    expect($application->only(['repository_url', 'repository_provider', 'source_provider_id', 'repository_id']))->toBe([
        'repository_url' => 'git@gitlab.com:acme/site.git',
        'repository_provider' => 'gitlab',
        'source_provider_id' => $connection->id,
        'repository_id' => '42',
    ])
        ->and($application->deploy_key_public)->toStartWith('ssh-ed25519 ');
    Queue::assertPushed(LinkRepository::class, 1);
});

test('adding an app from Bitbucket keeps its id and links the repository', function () {
    gitHostsFakeBitbucket();
    [, $owner, $server, $connection] = gitHostsTeam(SourceProviderType::Bitbucket);

    $this->actingAs($owner)->post(route('servers.applications.store', $server), gitHostsPayload($connection, GIT_HOSTS_BITBUCKET_ID))
        ->assertSessionHasNoErrors();

    $application = Application::query()->where('name', 'Site')->sole();

    expect($application->only(['repository_url', 'repository_provider', 'repository_id']))->toBe([
        'repository_url' => 'git@bitbucket.org:acme/site.git',
        'repository_provider' => 'bitbucket',
        'repository_id' => GIT_HOSTS_BITBUCKET_ID,
    ]);
    Queue::assertPushed(LinkRepository::class, 1);
});

test('a repository the GitLab account cannot see is refused at Add an app', function () {
    gitHostsFakeGitLab();
    [, $owner, $server, $connection] = gitHostsTeam();

    $this->actingAs($owner)->post(route('servers.applications.store', $server), gitHostsPayload($connection, '77'))
        ->assertSessionHasErrors(['repository_id' => "GitLab doesn't show that repository to the account Coresmith is connected as. Pick another, or check that acme-gl can see it."]);

    expect(Application::query()->count())->toBe(0);
    Queue::assertNotPushed(LinkRepository::class);
});

test('a developer cannot add an app from a team GitLab connection', function () {
    [$team, , $server, $connection] = gitHostsTeam();
    $developer = User::factory()->create();
    $team->members()->attach($developer, ['role' => TeamRole::Developer->value, 'sees_everything' => false]);
    app(TeamAccess::class)->grant($team, $developer->fresh(), $server);

    $this->actingAs($developer->fresh())->post(route('servers.applications.store', $server), gitHostsPayload($connection))
        ->assertSessionHasErrors(['source_provider_id' => "That GitLab connection isn't available. Pick another one, or connect GitLab again in Git settings."]);

    Http::assertNothingSent();
});

test('a GitLab that does not answer is said to be out of reach at Add an app', function () {
    Http::fake(['gitlab.com/api/v4/projects?*' => Http::response(['message' => 'Bad gateway'], 502)]);
    [, $owner, $server, $connection] = gitHostsTeam();

    $this->actingAs($owner)->post(route('servers.applications.store', $server), gitHostsPayload($connection))
        ->assertSessionHasErrors(['repository_id' => "Coresmith couldn't reach GitLab to check that repository. Try again in a minute."]);
});

test('linking adds a read-only deploy key and a webhook with its own secret, and the app page says so', function () {
    gitHostsFakeGitLab();
    [$team, $owner, $server, $connection] = gitHostsTeam();

    $application = gitHostsLink(gitHostsApp($team, $server, $connection));
    $endpoint = WebhookEndpoint::query()->where('application_id', $application->id)->sole();

    expect($application->repository_key_id)->toBe('7')
        ->and($application->repository_link_error)->toBeNull()
        ->and($endpoint->only(['provider', 'hook_id', 'active']))->toBe(['provider' => 'gitlab', 'hook_id' => '9', 'active' => true])
        ->and(strlen((string) $endpoint->secret))->toBe(40);
    Http::assertSent(fn(Request $request): bool => str_ends_with($request->url(), '/projects/acme%2Fsite/deploy_keys')
        && $request['key'] === $application->deploy_key_public
        && $request['title'] === 'Coresmith: Site'
        && $request['can_push'] === false);
    Http::assertSent(fn(Request $request): bool => str_ends_with($request->url(), '/projects/acme%2Fsite/hooks')
        && $request['url'] === app(TeamUrls::class)->canonical(route('webhooks.deploy', $endpoint, false))
        && $request['token'] === $endpoint->secret
        && $request['push_events'] === true);

    $this->actingAs($owner)->get(route('servers.applications.show', [$server, $application]))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->where('application.repository_link', ['provider' => 'GitLab', 'repository' => 'acme/site', 'state' => 'linked', 'message' => null, 'retry_href' => null]));
});

test('linking again adds nothing twice', function () {
    gitHostsFakeGitLab();
    [$team, , $server, $connection] = gitHostsTeam();
    $application = gitHostsLink(gitHostsApp($team, $server, $connection));

    gitHostsLink($application);

    expect(WebhookEndpoint::query()->where('application_id', $application->id)->count())->toBe(1);
    Http::assertSentCount(3);
});

test('a deploy key someone added by hand is taken over, not added twice', function () {
    [$team, , $server, $connection] = gitHostsTeam();
    $application = app(DeployKeyManager::class)->ensure(gitHostsApp($team, $server, $connection));
    gitHostsFakeGitLab(keys: [['id' => 3, 'key' => 'ssh-ed25519 AAAAother someone@laptop'], ['id' => 31, 'key' => trim((string) $application->deploy_key_public) . ' added-by-hand']]);

    $application = gitHostsLink($application);

    expect($application->repository_key_id)->toBe('31')
        ->and($application->repository_link_error)->toBeNull();
    Http::assertNotSent(fn(Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/deploy_keys'));
});

test('a copy of the key added by hand with write access is not passed off as read-only', function () {
    [$team, , $server, $connection] = gitHostsTeam();
    $application = app(DeployKeyManager::class)->ensure(gitHostsApp($team, $server, $connection));
    gitHostsFakeGitLab(keys: [['id' => 31, 'key' => trim((string) $application->deploy_key_public), 'can_push' => true]]);

    expect(gitHostsLink($application)->repository_key_id)->toBe('7');
    Http::assertSent(fn(Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/deploy_keys') && $request['can_push'] === false);
});

test('a GitLab that does not answer while linking is said to be out of reach, with a way to try again', function () {
    Http::fake(['gitlab.com/*' => fn() => throw new ConnectionException('Connection timed out')]);
    [$team, $owner, $server, $connection] = gitHostsTeam();

    $application = gitHostsLink(gitHostsApp($team, $server, $connection));

    expect($application->repository_link_error)->toBe("Coresmith couldn't reach GitLab to add the deploy key and webhook to acme/site. Try again in a minute.");

    $this->actingAs($owner)->get(route('servers.applications.show', [$server, $application]))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->where('application.repository_link.state', 'failed')
        ->where('application.repository_link.retry_href', route('servers.applications.repository-link.store', [$server, $application])));
});

test('a link that stops for any other reason is not left looking busy', function () {
    [$team, , $server, $connection] = gitHostsTeam();
    $application = gitHostsApp($team, $server, $connection);

    (new LinkRepository($application))->failed(new RuntimeException('The queue worker ran out of time.'));

    expect($application->fresh()->repository_link_error)->toBe("Coresmith couldn't finish adding the deploy key and webhook to acme/site. Try again in a minute.");
});

test('a removed app is never linked', function () {
    gitHostsFakeGitLab();
    [$team, , $server, $connection] = gitHostsTeam();
    $application = gitHostsApp($team, $server, $connection);
    $application->delete();

    gitHostsLink(Application::withTrashed()->findOrFail($application->id));

    Http::assertNothingSent();
});

test('an app removed while it was being linked has its key and webhook taken off again', function () {
    [$team, , $server, $connection] = gitHostsTeam();
    $application = gitHostsApp($team, $server, $connection);
    Http::fake([
        'gitlab.com/api/v4/projects/acme%2Fsite/deploy_keys?*' => Http::response([]),
        'gitlab.com/api/v4/projects/acme%2Fsite/deploy_keys' => Http::response(['id' => 7], 201),
        'gitlab.com/api/v4/projects/acme%2Fsite/deploy_keys/7' => Http::response(null, 204),
        'gitlab.com/api/v4/projects/acme%2Fsite/hooks/9' => Http::response(null, 204),
        'gitlab.com/api/v4/projects/acme%2Fsite/hooks' => function () use ($application) {
            Application::query()->whereKey($application->id)->update(['deleted_at' => now()]);

            return Http::response(['id' => 9], 201);
        },
    ]);

    gitHostsLink($application);

    Http::assertSent(fn(Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/projects/acme%2Fsite/hooks/9'));
    Http::assertSent(fn(Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/projects/acme%2Fsite/deploy_keys/7'));
});

test('a webhook GitLab refuses after the key went on says the key is there and what to check', function () {
    [$team, , $server, $connection] = gitHostsTeam();
    Http::fake([
        'gitlab.com/api/v4/projects/acme%2Fsite/deploy_keys?*' => Http::response([]),
        'gitlab.com/api/v4/projects/acme%2Fsite/deploy_keys' => Http::response(['id' => 7], 201),
        'gitlab.com/api/v4/projects/acme%2Fsite/hooks' => Http::response(['message' => 'Invalid url given'], 422),
    ]);

    $application = gitHostsLink(gitHostsApp($team, $server, $connection));

    expect($application->repository_key_id)->toBe('7')
        ->and($application->repository_link_error)->toBe("GitLab didn't let Coresmith add a webhook to acme/site, so pushes aren't delivered here yet. It said: Invalid url given. Check that acme-gl is a maintainer of the repository and that GitLab can reach Coresmith's address, then try again.");
});

test('a GitLab that is down says to try again in a minute, not to change who can manage the repository', function () {
    [$team, , $server, $connection] = gitHostsTeam();
    Http::fake([
        'gitlab.com/api/v4/projects/acme%2Fsite/deploy_keys?*' => Http::response([]),
        'gitlab.com/api/v4/projects/acme%2Fsite/deploy_keys' => Http::response(['message' => '502 Bad Gateway'], 502),
    ]);

    expect(gitHostsLink(gitHostsApp($team, $server, $connection))->repository_link_error)
        ->toBe("GitLab couldn't add the deploy key and webhook to acme/site just now. It said: 502 Bad Gateway. Try again in a minute.");
});

test('a Bitbucket refusal asks for an admin, the role Bitbucket has', function () {
    [$team, , $server, $connection] = gitHostsTeam(SourceProviderType::Bitbucket);
    Http::fake([
        'api.bitbucket.org/2.0/repositories/acme/site/deploy-keys?*' => Http::response(['values' => []]),
        'api.bitbucket.org/2.0/repositories/acme/site/deploy-keys' => Http::response(['error' => ['message' => 'Your credentials lack one or more required privilege scopes.']], 403),
    ]);

    expect(gitHostsLink(gitHostsApp($team, $server, $connection, ['repository_id' => GIT_HOSTS_BITBUCKET_ID, 'repository_url' => 'git@bitbucket.org:acme/site.git', 'repository_provider' => 'bitbucket']))->repository_link_error)
        ->toEndWith('Copy the public key and add it to the repository yourself, or make acme-bb an admin of the repository, then try again.');
});

test('one app is linked by one job at a time', function () {
    [$team, , $server, $connection] = gitHostsTeam();
    $application = gitHostsApp($team, $server, $connection);

    LinkRepository::dispatch($application);
    LinkRepository::dispatch($application);

    Queue::assertPushed(LinkRepository::class, 1);
});

test('trying a refused link again clears the refusal and links once more', function () {
    [$team, $owner, $server, $connection] = gitHostsTeam();
    $application = gitHostsApp($team, $server, $connection, ['repository_link_error' => "GitLab didn't let Coresmith add the deploy key."]);

    $this->actingAs($owner)->from(route('servers.applications.show', [$server, $application]))
        ->post(route('servers.applications.repository-link.store', [$server, $application]))
        ->assertRedirect(route('servers.applications.show', [$server, $application]))
        ->assertSessionHas('success', 'Trying again.');

    expect($application->fresh()->repository_link_error)->toBeNull();
    Queue::assertPushed(LinkRepository::class, 1);

    $this->actingAs($owner)->post(route('servers.applications.repository-link.store', [$server, $application]))->assertNotFound();
    Queue::assertPushed(LinkRepository::class, 1);
});

test('only a link that failed can be tried again, and only by someone who may change the app', function () {
    [$team, , $server, $connection] = gitHostsTeam();
    $linked = gitHostsApp($team, $server, $connection);
    $refused = gitHostsApp($team, $server, $connection, ['name' => 'Vault', 'slug' => 'vault', 'repository_link_error' => 'Refused.']);
    $member = User::factory()->create();
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);

    $this->actingAs($team->owner->fresh())->post(route('servers.applications.repository-link.store', [$server, $linked]))->assertNotFound();
    $this->actingAs($member->fresh())->post(route('servers.applications.repository-link.store', [$server, $refused]))->assertForbidden();
    $this->actingAs($member->fresh())->get(route('servers.applications.show', [$server, $refused]))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->where('application.repository_link.state', 'failed')
        ->where('application.repository_link.retry_href', null));

    Queue::assertNotPushed(LinkRepository::class);
    expect($refused->fresh()->repository_link_error)->toBe('Refused.');
});

test('Auto deploy says pushes deploy once GitLab has reached Coresmith, and checks the branch until then', function (?array $hook, string $says, string $interval) {
    $this->freezeTime();
    [$team, , $server, $connection] = gitHostsTeam();
    $application = gitHostsApp($team, $server, $connection, ['quick_deploy' => true, 'current_release' => '20261201-120000', 'repository_key_id' => '7']);

    if ($hook !== null) {
        WebhookEndpoint::query()->create([
            'application_id' => $application->id,
            'provider' => 'gitlab',
            'secret' => 'shh',
            'active' => true,
            'hook_id' => '9',
            'last_status' => $hook['status'] ?? null,
            'last_delivered_at' => isset($hook['minutes']) ? now()->subMinutes($hook['minutes']) : null,
        ]);
    }

    $status = app(AutoDeployStatus::class);
    $application = $application->fresh();

    expect($status->describe($application))->toBe($says)
        ->and($status->interval($application))->toBe((int) config("coresmith.auto_deploy.{$interval}"))
        ->and($status->source($application))->toBe(AutoDeployStatus::SERVER);
})->with([
    'reached' => [['status' => 202, 'minutes' => 5], 'Deploys every push to main. GitLab reached Coresmith 5 minutes ago.', 'safety_net_minutes'],
    'not yet' => [null, "Checks main for new commits every 5 minutes from web-1. There's no GitLab webhook for this app yet, so pushes aren't delivered here.", 'server_poll_minutes'],
    'no push yet' => [[], "Checks main for new commits every 5 minutes from web-1. GitLab hasn't sent Coresmith a push yet.", 'server_poll_minutes'],
    'turned away' => [['status' => 401, 'minutes' => 1], "Checks main for new commits every 5 minutes from web-1. Coresmith couldn't accept GitLab's last push, so it checks for new commits instead.", 'server_poll_minutes'],
]);

test('linking a Bitbucket repository adds its deploy key and a push webhook', function () {
    gitHostsFakeBitbucket();
    [$team, , $server, $connection] = gitHostsTeam(SourceProviderType::Bitbucket);

    $application = gitHostsLink(gitHostsApp($team, $server, $connection, ['repository_id' => GIT_HOSTS_BITBUCKET_ID, 'repository_url' => 'git@bitbucket.org:acme/site.git', 'repository_provider' => 'bitbucket']));
    $endpoint = WebhookEndpoint::query()->where('application_id', $application->id)->sole();

    expect($application->repository_key_id)->toBe('11')
        ->and($endpoint->only(['provider', 'hook_id']))->toBe(['provider' => 'bitbucket', 'hook_id' => '{0b3c0f5e-1111-4222-8333-944455556666}']);
    Http::assertSent(fn(Request $request): bool => str_ends_with($request->url(), '/repositories/acme/site/hooks')
        && $request['events'] === ['repo:push']
        && $request['secret'] === $endpoint->secret);
});

test('a link GitLab refuses is kept with what it said, and the deploy key is shown to add by hand', function () {
    gitHostsFakeGitLab(keyStatus: 403);
    [$team, $owner, $server, $connection] = gitHostsTeam();

    $application = gitHostsLink(gitHostsApp($team, $server, $connection));

    expect($application->repository_key_id)->toBeNull()
        ->and($application->repository_link_error)->toBe("GitLab didn't let Coresmith add the deploy key and webhook to acme/site. It said: 403 Forbidden. Copy the public key and add it to the repository yourself, or make acme-gl a maintainer of the repository, then try again.")
        ->and(WebhookEndpoint::query()->where('application_id', $application->id)->exists())->toBeFalse();

    $this->actingAs($owner)->get(route('servers.applications.show', [$server, $application]))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->where('application.repository_link.state', 'failed')
        ->where('application.repository_link.message', $application->repository_link_error)
        ->where('application.deploy_key.public_key', $application->deploy_key_public));
});

test('a link whose connection was removed says so and asks GitLab nothing', function () {
    [$team, , $server, $connection] = gitHostsTeam();
    $application = gitHostsApp($team, $server, $connection);
    $connection->delete();

    $application = gitHostsLink($application);

    expect($application->repository_link_error)->toBe("The GitLab connection isn't there any more, so Coresmith couldn't add the deploy key and webhook to acme/site. Copy the public key and add it to the repository yourself, or connect GitLab again in Settings, Git.");
    Http::assertNothingSent();
});

test('an app still being linked says Coresmith is adding the key and the webhook', function () {
    [$team, $owner, $server, $connection] = gitHostsTeam();
    $application = gitHostsApp($team, $server, $connection);

    $this->actingAs($owner)->get(route('servers.applications.show', [$server, $application]))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->where('application.repository_link', ['provider' => 'GitLab', 'repository' => 'acme/site', 'state' => 'pending', 'message' => null, 'retry_href' => null]));
});

test('removing the app takes its webhook and deploy key off the repository', function () {
    gitHostsFakeGitLab();
    [$team, $owner, $server, $connection] = gitHostsTeam();
    $application = gitHostsApp($team, $server, $connection, ['repository_key_id' => '7']);
    WebhookEndpoint::query()->create(['application_id' => $application->id, 'provider' => 'gitlab', 'secret' => 'shh', 'active' => true, 'hook_id' => '9']);

    $this->actingAs($owner)->delete(route('servers.applications.destroy', [$server, $application]))->assertRedirect();

    Queue::assertPushed(UnlinkRepository::class, 1);

    (new UnlinkRepository(Application::withTrashed()->findOrFail($application->id)))->handle(app(GitProviderFactory::class));

    Http::assertSent(fn(Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/projects/acme%2Fsite/hooks/9'));
    Http::assertSent(fn(Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/projects/acme%2Fsite/deploy_keys/7'));
    expect(Application::withTrashed()->findOrFail($application->id)->repository_key_id)->toBeNull()
        ->and(WebhookEndpoint::query()->where('application_id', $application->id)->whereNotNull('hook_id')->exists())->toBeFalse();
});

test('removing an app that was never linked asks GitLab nothing', function () {
    [$team, $owner, $server, $connection] = gitHostsTeam();
    $application = gitHostsApp($team, $server, $connection);

    $this->actingAs($owner)->delete(route('servers.applications.destroy', [$server, $application]))->assertRedirect();

    Queue::assertNotPushed(UnlinkRepository::class);
});

test('a deploy of a GitLab app posts its status under a name of its own', function () {
    gitHostsFakeGitLab();
    [$team, , $server, $connection] = gitHostsTeam();
    $application = gitHostsApp($team, $server, $connection);
    $sha = str_repeat('a', 40);
    $deployment = Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Succeeded, 'commit_hash' => $sha]);

    PostCommitStatus::dispatchFor($deployment);
    Queue::assertPushed(PostCommitStatus::class, 1);

    (new PostCommitStatus($deployment))->handle(app(GitProviderFactory::class), app(TeamLinks::class));

    Http::assertSent(fn(Request $request): bool => str_ends_with($request->url(), "/projects/acme%2Fsite/statuses/{$sha}")
        && $request['state'] === 'success'
        && $request['name'] === 'coresmith/site');
});

test('a deploy that starts while GitLab still shows its commit running is not an error, and other refusals still are', function (int $status, string $message, bool $reported) {
    Exceptions::fake();
    Http::fake(['gitlab.com/api/v4/projects/acme%2Fsite/statuses/*' => Http::response(['message' => $message], $status)]);
    [$team, , $server, $connection] = gitHostsTeam();
    $application = gitHostsApp($team, $server, $connection);
    $deployment = Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Running, 'commit_hash' => str_repeat('a', 40)]);

    (new PostCommitStatus($deployment))->handle(app(GitProviderFactory::class), app(TeamLinks::class));

    Http::assertSent(fn(Request $request): bool => $request['state'] === 'running');
    $reported ? Exceptions::assertReported(GitProviderException::class) : Exceptions::assertNothingReported();
})->with([
    'already running' => [400, 'Cannot transition status via :run from :running (Reason(s): Status cannot transition via "run")', false],
    'refused' => [403, '403 Forbidden', true],
    'another transition' => [400, 'Cannot transition status via :enqueue from :running (Reason(s): Status cannot transition via "enqueue")', true],
]);

test('a deploy whose GitLab connection was removed posts no status', function () {
    [$team, , $server, $connection] = gitHostsTeam();
    $application = gitHostsApp($team, $server, $connection);
    $connection->delete();

    PostCommitStatus::dispatchFor(Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Succeeded, 'commit_hash' => str_repeat('b', 40)]));

    Queue::assertNotPushed(PostCommitStatus::class);
});

test('detection reads a GitLab pick over SSH with a read-only key Coresmith adds and removes, never the connection token', function () {
    gitHostsFakeGitLab();
    [, $owner, $server, $connection] = gitHostsTeam();
    $transport = gitHostsReading();

    $this->actingAs($owner)->getJson(route('servers.repository-stack', [$server, 'source_provider_id' => $connection->id, 'repository_id' => '42', 'repository_branch' => 'main']))
        ->assertOk()
        ->assertJsonPath('state', 'read');

    $key = (string) $transport->inputFor(RepositoryReader::MARKER);

    expect($key)->toContain('PRIVATE KEY')
        ->and($transport->uploads())->toBe([])
        ->and(gitHostsReadScript($transport))->toContain("-- 'git@gitlab.com:acme/site.git'")
        ->and(gitHostsReadScript($transport))->not->toContain('PRIVATE KEY')
        ->and(implode("\n", [...$transport->commands(), $key]))->not->toContain('gl-token');
    Http::assertSent(fn(Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/projects/acme%2Fsite/deploy_keys') && $request['can_push'] === false);
    Http::assertSent(fn(Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/projects/acme%2Fsite/deploy_keys/7'));
});

test('detection of a Bitbucket pick reads over SSH with a key it takes off again', function () {
    gitHostsFakeBitbucket();
    [, $owner, $server, $connection] = gitHostsTeam(SourceProviderType::Bitbucket);
    $transport = gitHostsReading();

    $this->actingAs($owner)->getJson(route('servers.repository-stack', [$server, 'source_provider_id' => $connection->id, 'repository_id' => GIT_HOSTS_BITBUCKET_ID, 'repository_branch' => 'main']))
        ->assertOk()
        ->assertJsonPath('state', 'read');

    expect(gitHostsReadScript($transport))->toContain("-- 'git@bitbucket.org:acme/site.git'")
        ->and($transport->uploads())->toBe([])
        ->and(implode("\n", [...$transport->commands(), ...array_values($transport->inputs())]))->not->toContain('bb-token');
    Http::assertSent(fn(Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/repositories/acme/site/deploy-keys/11'));
});

test('detection says what to do when GitLab will not let the account add a key to read the repository', function () {
    gitHostsFakeGitLab(keyStatus: 403);
    [, $owner, $server, $connection] = gitHostsTeam();
    $transport = gitHostsReading();

    $this->actingAs($owner)->getJson(route('servers.repository-stack', [$server, 'source_provider_id' => $connection->id, 'repository_id' => '42', 'repository_branch' => 'main']))
        ->assertOk()
        ->assertJsonPath('state', 'failed')
        ->assertJsonPath('failure', "GitLab didn't let Coresmith add a key to read acme/site. It said: 403 Forbidden. Pick the stack yourself, or make acme-gl a maintainer of the repository.");

    expect($transport->uploads())->toBe([])
        ->and($transport->inputs())->toBe([]);
});

test('detection of a repository the GitLab account cannot see says so before reading anything', function () {
    gitHostsFakeGitLab();
    [, $owner, $server, $connection] = gitHostsTeam();
    $transport = gitHostsReading();

    $this->actingAs($owner)->getJson(route('servers.repository-stack', [$server, 'source_provider_id' => $connection->id, 'repository_id' => '77', 'repository_branch' => 'main']))
        ->assertOk()
        ->assertJsonPath('state', 'failed')
        ->assertJsonPath('failure', "GitLab doesn't show that repository to the account Coresmith is connected as. Pick another, or check that acme-gl can see it.");

    expect($transport->commands())->toBe([]);
});

function gitHostsSetupApp(Team $team, Server $server, SourceProvider $connection, array $attributes = []): Application
{
    return app(DeployKeyManager::class)->ensure(gitHostsApp($team, $server, $connection, ['type' => ApplicationType::Php, 'framework' => 'laravel', 'directory' => '/', 'web_directory' => '/public', 'app_size' => 'small', 'repository_key_id' => '7', ...$attributes]));
}

function gitHostsReadKey(FakeSSHTransport $transport): ?string
{
    return $transport->inputFor(RepositoryReader::MARKER);
}

test('Edit setup reads a linked app with its own deploy key, adds no other, and saves as checked', function (SourceProviderType $type, string $repositoryId, string $url) {
    Http::fake();
    [$team, $owner, $server, $connection] = gitHostsTeam($type);
    $application = gitHostsSetupApp($team, $server, $connection, ['repository_id' => $repositoryId, 'repository_url' => $url, 'repository_provider' => strtolower($type->label())]);
    $probe = Process::env([RepositoryProbe::DIRECTORY_VARIABLE => base_path('tests/Fixtures/repositories/laravel-13')])->input(app(RepositoryProbe::class)->script())->run('bash -s')->output();
    $transport = gitHostsReading("@@commit 9f3c2e1a4b5c6d7e8f9012345678901234567890\n" . $probe);

    $id = $this->actingAs($owner)->getJson(route('servers.repository-stack', [$server, 'source_provider_id' => $connection->id, 'repository_id' => $repositoryId, 'repository_branch' => 'main', 'application_id' => $application->id]))
        ->assertOk()
        ->assertJsonPath('state', 'read')
        ->assertJsonPath('verdict', 'ready')
        ->json('id');

    expect(gitHostsReadKey($transport))->toBe($application->deploy_key_private)
        ->and(gitHostsReadScript($transport))->toContain("-- '{$url}'");
    Http::assertNothingSent();

    $this->actingAs($owner)->put(route('servers.applications.setup.update', [$server, $application]), ['type' => 'php', 'framework' => 'laravel', 'repository_branch' => 'main', 'directory' => '/', 'web_directory' => '/public', 'app_size' => 'medium', 'detection' => $id])
        ->assertSessionHasNoErrors();

    expect($application->fresh()->repository_check)->toBe(['state' => 'passed', 'commit' => '9f3c2e1a4b5c6d7e8f9012345678901234567890']);
})->with([
    'GitLab' => [SourceProviderType::GitLab, '42', 'git@gitlab.com:acme/site.git'],
    'Bitbucket' => [SourceProviderType::Bitbucket, GIT_HOSTS_BITBUCKET_ID, 'git@bitbucket.org:acme/site.git'],
]);

test('a linked app\'s key refused on Edit setup says how to add it again, and does not stop the setup saving', function () {
    Http::fake();
    [$team, $owner, $server, $connection] = gitHostsTeam();
    $application = gitHostsSetupApp($team, $server, $connection);
    gitHostsReading("remote: ERROR: The project you were looking for could not be found or you don't have permission to view it.\nfatal: Could not read from remote repository.\n", 128);

    $id = $this->actingAs($owner)->getJson(route('servers.repository-stack', [$server, 'source_provider_id' => $connection->id, 'repository_id' => '42', 'repository_branch' => 'main', 'application_id' => $application->id]))
        ->assertJsonPath('state', 'failed')
        ->assertJsonPath('definitive', false)
        ->assertJsonPath('failure', "GitLab refused this app's deploy key for acme/site, so Coresmith couldn't read it. Copy the public key on the app page and add it to the repository's deploy keys.")
        ->json('id');
    Http::assertNothingSent();

    $this->actingAs($owner)->put(route('servers.applications.setup.update', [$server, $application]), ['type' => 'php', 'framework' => 'laravel', 'repository_branch' => 'main', 'directory' => '/', 'web_directory' => '/public', 'app_size' => 'medium', 'detection' => $id])
        ->assertSessionHasNoErrors();

    expect($application->fresh()->app_size)->toBe('medium');
});

test('Edit setup still reads with the app\'s own key once its GitLab connection is removed, and saves as checked', function () {
    Http::fake();
    [$team, $owner, $server, $connection] = gitHostsTeam();
    $application = gitHostsSetupApp($team, $server, $connection);
    $connection->delete();
    $probe = Process::env([RepositoryProbe::DIRECTORY_VARIABLE => base_path('tests/Fixtures/repositories/laravel-13')])->input(app(RepositoryProbe::class)->script())->run('bash -s')->output();
    $transport = gitHostsReading("@@commit 9f3c2e1a4b5c6d7e8f9012345678901234567890\n" . $probe);

    $id = $this->actingAs($owner)->getJson(route('servers.repository-stack', [$server, 'source_provider_id' => $connection->id, 'repository_id' => '42', 'repository_branch' => 'main', 'application_id' => $application->id]))
        ->assertJsonPath('state', 'read')
        ->json('id');

    expect(gitHostsReadKey($transport))->toBe($application->deploy_key_private);

    $this->actingAs($owner)->put(route('servers.applications.setup.update', [$server, $application]), ['type' => 'php', 'framework' => 'laravel', 'repository_branch' => 'main', 'directory' => '/', 'web_directory' => '/public', 'app_size' => 'medium', 'detection' => $id])
        ->assertSessionHasNoErrors();

    expect($application->fresh()->repository_check)->toBe(['state' => 'passed', 'commit' => '9f3c2e1a4b5c6d7e8f9012345678901234567890']);
    Http::assertNothingSent();
});

test('Edit setup adds a key of its own to read when the app\'s key is not known to be on that repository', function (string $case) {
    gitHostsFakeGitLab();
    [$team, $owner, $server, $connection] = gitHostsTeam();
    $application = gitHostsSetupApp($team, $server, $connection, match ($case) {
        'not added yet' => ['repository_key_id' => null],
        'another repository' => ['repository_id' => '77', 'repository_url' => 'git@gitlab.com:acme/vault.git'],
        default => [],
    });
    $user = $case === 'a developer who did not add it' ? CloudBilling::member($team, TeamRole::Developer) : $owner;
    $transport = gitHostsReading();

    if ($user !== $owner) {
        app(TeamAccess::class)->grant($team, $user, $server);
        $connection->forceFill(['user_id' => $user->id])->save();
    }

    $this->actingAs($user)->getJson(route('servers.repository-stack', [$server, 'source_provider_id' => $connection->id, 'repository_id' => '42', 'repository_branch' => 'main', 'application_id' => $application->id]))
        ->assertJsonPath('state', 'read');

    expect(gitHostsReadKey($transport))->toContain('PRIVATE KEY')->not->toBe($application->deploy_key_private);
    Http::assertSent(fn(Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/projects/acme%2Fsite/deploy_keys'));
})->with(['not added yet', 'another repository', 'a developer who did not add it']);

test('Edit setup names GitLab as where the repository comes from, and keeps it fixed', function () {
    [$team, $owner, $server, $connection] = gitHostsTeam();
    $application = gitHostsApp($team, $server, $connection, ['type' => ApplicationType::Php, 'framework' => 'laravel', 'directory' => '/', 'web_directory' => '/public']);

    $this->actingAs($owner)->get(route('servers.applications.setup.edit', [$server, $application]))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('setup.application.source', ['kind' => 'github', 'provider' => 'GitLab', 'full_name' => 'acme/site', 'account' => 'acme-gl', 'connection_id' => $connection->id, 'repository_id' => '42']));

    $this->actingAs($owner)->put(route('servers.applications.update', [$server, $application]), ['repository_url' => 'git@gitlab.com:evil/other.git'])
        ->assertSessionHasErrors(['repository_url' => "This app's repository comes from its GitLab connection, so it can't be changed here."]);
});

test('connecting GitLab again moves apps off the removed connection when the new one can see their repository', function () {
    gitHostsFakeGitLab();
    [$team, , $server, $removed] = gitHostsTeam();
    $kept = gitHostsApp($team, $server, $removed);
    $unseen = gitHostsApp($team, $server, $removed, ['name' => 'Vault', 'slug' => 'vault', 'repository_id' => '77', 'repository_url' => 'git@gitlab.com:acme/vault.git']);
    $removed->delete();
    $connection = gitHostsConnection($team);

    expect(app(OAuthRelinker::class)->adopt($connection))->toBe(1)
        ->and($kept->fresh()->source_provider_id)->toBe($connection->id)
        ->and($unseen->fresh()->source_provider_id)->toBe($removed->id)
        ->and(Activity::query()->where('description', 'application_relinked')->where('subject_id', $kept->id)->exists())->toBeTrue();
});

test('adoption asks GitLab nothing when no app is stranded, and never takes a Bitbucket app', function () {
    [$team, , $server, $connection] = gitHostsTeam();
    $bitbucket = gitHostsConnection($team, SourceProviderType::Bitbucket);
    $application = gitHostsApp($team, $server, $bitbucket, ['repository_url' => 'git@bitbucket.org:acme/site.git', 'repository_provider' => 'bitbucket']);
    $bitbucket->delete();

    expect(app(OAuthRelinker::class)->adopt($connection))->toBe(0)
        ->and($application->fresh()->source_provider_id)->toBe($bitbucket->id);
    Http::assertNothingSent();
});

test('connecting GitLab queues the adoption of apps left on a removed connection', function () {
    config(['services.gitlab.client_id' => 'client-abc', 'services.gitlab.client_secret' => 'secret-xyz']);
    Http::fake([
        'gitlab.com/oauth/token' => Http::response(['access_token' => 'at-live', 'refresh_token' => 'rt-live', 'expires_in' => 7200]),
        'gitlab.com/api/v4/user' => Http::response(['username' => 'acme-gl']),
    ]);
    $team = Team::factory()->owned()->create();

    $this->actingAs($team->owner->fresh())
        ->withSession([SourceProviderConnectController::STATE_KEY => ['state' => 'ok', 'type' => 'gitlab', 'team' => $team->getKey()]])
        ->get(route('source-providers.callback', 'gitlab') . '?code=the-code&state=ok')
        ->assertRedirect(route('source-providers.index'));

    Queue::assertPushed(AdoptStrandedApplications::class, fn(AdoptStrandedApplications $job): bool => $job->provider->is(SourceProvider::query()->where('team_id', $team->id)->sole()));
});
