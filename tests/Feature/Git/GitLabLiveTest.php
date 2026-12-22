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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function liveGitLabSettings(): ?array
{
    $names = ['url' => 'CORESMITH_LIVE_GITLAB_URL', 'token' => 'CORESMITH_LIVE_GITLAB_TOKEN_FILE', 'ca' => 'CORESMITH_LIVE_GITLAB_CA', 'project' => 'CORESMITH_LIVE_GITLAB_PROJECT', 'host' => 'CORESMITH_LIVE_GITLAB_SSH_HOST', 'user' => 'CORESMITH_LIVE_GITLAB_SSH_USER', 'key' => 'CORESMITH_LIVE_GITLAB_SSH_KEY'];
    $settings = array_map(fn(string $name): string => (string) getenv($name), $names);

    if (in_array('', $settings, true) || !is_readable($settings['token']) || !is_readable($settings['key']) || !is_readable($settings['ca'])) {
        return null;
    }

    return [...$settings, 'token' => trim((string) file_get_contents($settings['token'])), 'key' => (string) file_get_contents($settings['key']), 'port' => (int) (getenv('CORESMITH_LIVE_GITLAB_SSH_PORT') ?: 22)];
}

function liveGitLabSetup(): array
{
    $settings = (array) liveGitLabSettings();
    $team = Team::factory()->owned()->create();
    $server = Server::factory()->for($team)->create(['name' => 'gitlab-01', 'status' => ServerStatus::Active, 'ip_address' => $settings['host'], 'ssh_port' => $settings['port'], 'ssh_user' => $settings['user'], 'ssh_private_key' => $settings['key'], 'host_key_fingerprint' => null]);
    $connection = SourceProvider::factory()->for($team)->create(['type' => 'gitlab', 'name' => 'root', 'installation_id' => null, 'custom_host' => $settings['url'], 'access_token' => $settings['token'], 'refresh_token' => null, 'token_expires_at' => now()->addDay()]);

    return [$team, $team->owner->fresh(), $server, $connection, $settings['project']];
}

function liveGitLabApi(string $path): array
{
    $settings = (array) liveGitLabSettings();

    return (array) Http::withToken($settings['token'])->get(rtrim($settings['url'], '/') . '/api/v4' . $path)->throw()->json();
}

beforeEach(function () {
    if (liveGitLabSettings() === null) {
        $this->markTestSkipped('No live GitLab configured. Set CORESMITH_LIVE_GITLAB_URL (https), CORESMITH_LIVE_GITLAB_TOKEN_FILE (a file holding an api-scoped token), CORESMITH_LIVE_GITLAB_CA (the CA file its certificate chains to), CORESMITH_LIVE_GITLAB_PROJECT (a project the token can maintain), and CORESMITH_LIVE_GITLAB_SSH_HOST, CORESMITH_LIVE_GITLAB_SSH_USER and CORESMITH_LIVE_GITLAB_SSH_KEY (and optionally CORESMITH_LIVE_GITLAB_SSH_PORT) for a server with sudo that can reach the project over SSH.');
    }

    Http::allowStrayRequests();
    Http::globalOptions(['verify' => (string) getenv('CORESMITH_LIVE_GITLAB_CA')]);
    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
    Queue::fake();
    config(['app.url' => rtrim((string) getenv('CORESMITH_LIVE_GITLAB_URL'), '/')]);
});

test('a real GitLab lists the repositories and branches, and Add an app reads one with a key it adds and takes off', function () {
    [, $owner, $server, $connection, $project] = liveGitLabSetup();

    $listed = $this->actingAs($owner)->getJson(route('source-providers.repositories', $connection))->assertOk()->json('repositories');
    $shop = collect($listed)->firstWhere('full_name', $project);
    $branches = $this->actingAs($owner)->getJson(route('source-providers.branches', [$connection, (string) $shop['id']]))->assertOk()->json();
    $read = $this->actingAs($owner)->getJson(route('servers.repository-stack', [$server, 'source_provider_id' => $connection->id, 'repository_id' => (string) $shop['id'], 'repository_branch' => 'main']))->assertOk()->json();
    $keys = liveGitLabApi('/projects/' . rawurlencode($project) . '/deploy_keys');

    expect($shop)->toMatchArray(['full_name' => $project, 'default_branch' => 'main', 'private' => true])
        ->and($branches)->toMatchArray(['default' => 'main'])
        ->and($branches['branches'])->toContain('main')
        ->and($read['state'])->toBe('read')
        ->and($read['failure'] ?? null)->toBeNull()
        ->and(collect($keys)->pluck('title'))->not->toContain('Coresmith: reading for Add an app');
});

test('a real GitLab repository takes the app\'s key and webhook, is read with that key, shows each deploy and lets them go', function () {
    [$team, , $server, $connection, $project] = liveGitLabSetup();
    $id = (string) liveGitLabApi('/projects/' . rawurlencode($project))['id'];
    $application = Application::factory()->for($team)->for($server)->create(['name' => 'Live shop', 'slug' => 'live-shop', 'source_provider_id' => $connection->id, 'repository_id' => $id, 'repository_url' => 'git@127.0.0.1:' . $project . '.git', 'repository_provider' => 'gitlab', 'repository_branch' => 'main']);
    $post = fn(Deployment $deployment) => (new PostCommitStatus($deployment))->handle(app(GitProviderFactory::class), app(TeamLinks::class));
    $statuses = fn(string $sha): array => collect(liveGitLabApi("/projects/{$id}/repository/commits/{$sha}/statuses"))->map(fn(array $status): string => $status['name'] . ' ' . $status['status'])->all();

    (new LinkRepository($application))->handle(app(GitProviderFactory::class), app(DeployKeyManager::class), app(TeamUrls::class));
    $application->refresh();
    $hookId = (string) WebhookEndpoint::query()->where('application_id', $application->id)->value('hook_id');
    $keys = collect(liveGitLabApi("/projects/{$id}/deploy_keys"));
    $hooks = collect(liveGitLabApi("/projects/{$id}/hooks"));
    $read = app(RepositoryReader::class)->read($server, RepositoryAccess::linkedForSetup($application, $connection), 'main', '/');
    $sha = (string) liveGitLabApi("/projects/{$id}/repository/commits/main")['id'];
    $first = Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Running, 'commit_hash' => $sha]);
    $post($first);
    $running = $statuses($sha);
    $first->forceFill(['status' => DeploymentStatus::Succeeded])->save();
    $post($first);
    $succeeded = $statuses($sha);
    $second = Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Running, 'commit_hash' => $sha]);
    $redeploy = rescue(fn() => $post($second), fn(Throwable $failure) => $failure->getMessage(), report: false);
    $again = $statuses($sha);
    (new UnlinkRepository($application->fresh()))->handle(app(GitProviderFactory::class));
    $keysAfter = collect(liveGitLabApi("/projects/{$id}/deploy_keys"));
    $hooksAfter = collect(liveGitLabApi("/projects/{$id}/hooks"));

    expect($application->repository_link_error)->toBeNull()
        ->and($keys->firstWhere('id', (int) $application->repository_key_id))->toMatchArray(['title' => 'Coresmith: Live shop', 'can_push' => false])
        ->and($hooks->firstWhere('id', (int) $hookId))->toMatchArray(['push_events' => true, 'url' => config('app.url') . route('webhooks.deploy', WebhookEndpoint::query()->where('application_id', $application->id)->firstOrFail(), false)])
        ->and($read->failure)->toBeNull()
        ->and($read->facts?->exists('artisan'))->toBeTrue()
        ->and($running)->toContain('coresmith/live-shop running')
        ->and($succeeded)->toContain('coresmith/live-shop success')
        ->and($redeploy)->toBeNull()
        ->and($again)->toContain('coresmith/live-shop running')
        ->and($keysAfter->pluck('id'))->not->toContain((int) $application->repository_key_id)
        ->and($hooksAfter->pluck('id'))->not->toContain((int) $hookId);
});
