<?php

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Enums\ServerStatus;
use App\Jobs\LinkRepository;
use App\Jobs\PostCommitStatus;
use App\Jobs\UnlinkRepository;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\SourceProvider;
use App\Models\Team;
use App\Models\WebhookEndpoint;
use App\Services\Detection\RepositoryAccess;
use App\Services\Detection\RepositoryReader;
use App\Services\Git\DeployKeyManager;
use App\Services\Git\GitProviderFactory;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\Phpseclib3Transport;
use App\Services\Teams\TeamLinks;
use App\Services\Teams\TeamUrls;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function liveGitLabSettings(): ?array
{
    $names = ['url' => 'CORESMITH_LIVE_GITLAB_URL', 'token' => 'CORESMITH_LIVE_GITLAB_TOKEN_FILE', 'ca' => 'CORESMITH_LIVE_GITLAB_CA', 'project' => 'CORESMITH_LIVE_GITLAB_PROJECT', 'host' => 'CORESMITH_LIVE_GITLAB_SSH_HOST', 'user' => 'CORESMITH_LIVE_GITLAB_SSH_USER', 'key' => 'CORESMITH_LIVE_GITLAB_SSH_KEY'];
    $settings = array_map(fn(string $name): string => (string) getenv($name), $names);

    if (in_array('', $settings, true) || !is_readable($settings['token']) || !is_readable($settings['key']) || !is_readable($settings['ca'])) {
        return null;
    }

    $token = trim((string) file_get_contents($settings['token']));

    return $token === '' ? null : [...$settings, 'token' => $token, 'key' => (string) file_get_contents($settings['key']), 'port' => (int) (getenv('CORESMITH_LIVE_GITLAB_SSH_PORT') ?: 22)];
}

function liveGitLabSetup(): array
{
    $settings = (array) liveGitLabSettings();
    $team = Team::factory()->owned()->create();
    $server = Server::factory()->for($team)->create(['name' => 'gitlab-01', 'status' => ServerStatus::Active, 'ip_address' => $settings['host'], 'ssh_port' => $settings['port'], 'ssh_user' => $settings['user'], 'ssh_private_key' => $settings['key'], 'host_key_fingerprint' => null]);
    $connection = SourceProvider::factory()->for($team)->create(['type' => 'gitlab', 'name' => 'root', 'installation_id' => null, 'custom_host' => $settings['url'], 'access_token' => $settings['token'], 'refresh_token' => null, 'token_expires_at' => now()->addDay()]);

    return [$team, $team->owner->fresh(), $server, $connection, liveGitLabApi('/projects/' . rawurlencode($settings['project']))];
}

function liveGitLabApi(string $path): array
{
    $settings = (array) liveGitLabSettings();

    return (array) Http::withToken($settings['token'])->get(rtrim($settings['url'], '/') . '/api/v4' . $path, str_contains($path, '?') ? [] : ['per_page' => 100])->throw()->json();
}

function liveGitLabCommit(array $project): string
{
    $settings = (array) liveGitLabSettings();

    return (string) Http::withToken($settings['token'])->post(rtrim($settings['url'], '/') . "/api/v4/projects/{$project['id']}/repository/commits", [
        'branch' => (string) $project['default_branch'],
        'commit_message' => 'Coresmith live test',
        'actions' => [['action' => 'create', 'file_path' => 'live/' . Str::lower(Str::random(16)) . '.txt', 'content' => 'live']],
    ])->throw()->json('id');
}

beforeEach(function () {
    if (liveGitLabSettings() === null) {
        $this->markTestSkipped('No live GitLab configured. Set CORESMITH_LIVE_GITLAB_URL (https), CORESMITH_LIVE_GITLAB_TOKEN_FILE (a file holding an api-scoped token), CORESMITH_LIVE_GITLAB_CA (the CA file its certificate chains to), CORESMITH_LIVE_GITLAB_PROJECT (a private project the token can maintain, default branch main, with artisan and composer.json at its root), and CORESMITH_LIVE_GITLAB_SSH_HOST, CORESMITH_LIVE_GITLAB_SSH_USER and CORESMITH_LIVE_GITLAB_SSH_KEY (and optionally CORESMITH_LIVE_GITLAB_SSH_PORT) for a server with sudo that can reach the project at its SSH clone address.');
    }

    Http::allowStrayRequests();
    Http::globalOptions(['verify' => (string) getenv('CORESMITH_LIVE_GITLAB_CA')]);
    Exceptions::fake();
    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
    Queue::fake();
    config(['app.url' => rtrim((string) getenv('CORESMITH_LIVE_GITLAB_URL'), '/')]);
});

test('a real GitLab lists the repositories and branches, and Add an app reads one with a key it adds and takes off', function () {
    [, $owner, $server, $connection, $project] = liveGitLabSetup();
    $keys = fn(): array => collect(liveGitLabApi("/projects/{$project['id']}/deploy_keys"))->pluck('id')->sort()->values()->all();
    $before = $keys();

    $listed = $this->actingAs($owner)->getJson(route('source-providers.repositories', $connection))->assertOk()->json('repositories');
    $shop = collect($listed)->firstWhere('full_name', $project['path_with_namespace']);
    $branches = $this->actingAs($owner)->getJson(route('source-providers.branches', [$connection, (string) $shop['id']]))->assertOk()->json();
    $read = $this->actingAs($owner)->getJson(route('servers.repository-stack', [$server, 'source_provider_id' => $connection->id, 'repository_id' => (string) $shop['id'], 'repository_branch' => 'main']))->assertOk()->json();

    expect($shop)->toMatchArray(['full_name' => $project['path_with_namespace'], 'default_branch' => 'main', 'private' => true])
        ->and($branches)->toMatchArray(['default' => 'main'])
        ->and($branches['branches'])->toContain('main')
        ->and($read['state'])->toBe('read')
        ->and($read['failure'] ?? null)->toBeNull()
        ->and($keys())->toBe($before);
    Exceptions::assertNothingReported();
});

test('a real GitLab repository takes the app\'s key and webhook, is read with that key, shows each deploy and lets them go', function () {
    [$team, , $server, $connection, $project] = liveGitLabSetup();
    $id = (string) $project['id'];
    $sha = liveGitLabCommit($project);
    $application = Application::factory()->for($team)->for($server)->create(['name' => 'Live shop', 'slug' => 'live-shop', 'source_provider_id' => $connection->id, 'repository_id' => $id, 'repository_url' => (string) $project['ssh_url_to_repo'], 'repository_provider' => 'gitlab', 'repository_branch' => 'main']);
    $post = fn(Deployment $deployment) => (new PostCommitStatus($deployment))->handle(app(GitProviderFactory::class), app(TeamLinks::class));
    $statuses = fn(): array => collect(liveGitLabApi("/projects/{$id}/repository/commits/{$sha}/statuses"))->where('name', 'coresmith/live-shop')->pluck('status')->all();

    try {
        (new LinkRepository($application))->handle(app(GitProviderFactory::class), app(DeployKeyManager::class), app(TeamUrls::class));
        $application->refresh();
        $endpoint = WebhookEndpoint::query()->where('application_id', $application->id)->firstOrFail();
        $keys = collect(liveGitLabApi("/projects/{$id}/deploy_keys"));
        $hooks = collect(liveGitLabApi("/projects/{$id}/hooks"));
        $read = app(RepositoryReader::class)->read($server, RepositoryAccess::linkedForSetup($application, $connection), 'main', '/');
        $first = Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Running, 'commit_hash' => $sha]);
        $post($first);
        $running = $statuses();
        $first->forceFill(['status' => DeploymentStatus::Succeeded])->save();
        $post($first);
        $succeeded = $statuses();
        $second = Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Running, 'commit_hash' => $sha]);
        $post($second);
        $post($second);
        $again = $statuses();
        $second->forceFill(['status' => DeploymentStatus::Succeeded])->save();
        $post($second);
        $finished = $statuses();
    } finally {
        (new UnlinkRepository($application->fresh()))->handle(app(GitProviderFactory::class));
    }

    $keysAfter = collect(liveGitLabApi("/projects/{$id}/deploy_keys"));
    $hooksAfter = collect(liveGitLabApi("/projects/{$id}/hooks"));

    expect($application->repository_link_error)->toBeNull()
        ->and($keys->firstWhere('id', (int) $application->repository_key_id))->toMatchArray(['title' => 'Coresmith: Live shop', 'can_push' => false])
        ->and($hooks->firstWhere('id', (int) $endpoint->hook_id))->toMatchArray(['push_events' => true, 'url' => config('app.url') . route('webhooks.deploy', $endpoint, false)])
        ->and($read->failure)->toBeNull()
        ->and($read->facts?->exists('artisan'))->toBeTrue()
        ->and($running)->toBe(['running'])
        ->and($succeeded)->toBe(['success'])
        ->and($again)->toBe(['running'])
        ->and($finished)->toBe(['success'])
        ->and($keysAfter->pluck('id'))->not->toContain((int) $application->repository_key_id)
        ->and($hooksAfter->pluck('id'))->not->toContain((int) $endpoint->hook_id);
    Exceptions::assertNothingReported();
});
