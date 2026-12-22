<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\DeploymentStatus;
use App\Exceptions\GitHubInstallationException;
use App\Exceptions\GitProviderException;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\SourceProvider;
use App\Services\AutoDeploy\AutoDeploy;
use App\Services\Git\GitProviderFactory;
use App\Services\Git\Providers\GitHubAppClient;
use App\Services\Git\Repository;
use App\Services\Panel\DeploymentPresenter;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamLinks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class PostCommitStatus implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    private const DESCRIPTION_LIMIT = 140;

    private const LOCK_SECONDS = 60;

    private const LOCK_WAIT_SECONDS = 15;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(private readonly Deployment $deployment)
    {
        $this->onQueue('default');
    }

    public static function dispatchFor(Deployment $deployment): void
    {
        try {
            $application = $deployment->application;

            if ($application !== null && ($application->usesGitHubToken() || self::oauthConnection($application) !== null)) {
                self::dispatch($deployment);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(GitProviderFactory $providers, TeamLinks $links): void
    {
        Cache::lock('commit-status:' . $this->deployment->getKey(), self::LOCK_SECONDS)
            ->block(self::LOCK_WAIT_SECONDS, fn() => $this->post($providers, $links));
    }

    private function post(GitProviderFactory $providers, TeamLinks $links): void
    {
        $deployment = $this->deployment->fresh();
        $application = $deployment?->application;
        $server = $application?->server;
        $repository = (string) $application?->repositoryFullName();
        $state = match ($deployment?->status) {
            DeploymentStatus::Running => 'pending',
            DeploymentStatus::Succeeded => 'success',
            DeploymentStatus::Failed => 'failure',
            DeploymentStatus::Cancelled => $deployment->cancelled_by === null ? null : 'error',
            default => null,
        };

        if ($state === null || $server === null || preg_match(AutoDeploy::COMMIT, (string) $deployment->commit_hash) !== 1 || $this->superseded($deployment)) {
            return;
        }

        $oauth = self::oauthConnection($application);
        $linked = Repository::slug((string) $application->repository_url);

        if (!$application->usesGitHubToken() && $oauth !== null && $linked !== null) {
            try {
                $providers->for($oauth)->updateCommitStatus($linked, (string) $deployment->commit_hash, $state, $links->deployment($application, $deployment), $this->description($deployment, $application, $server, $state), 'coresmith/' . $application->slug);
            } catch (GitProviderException $refusal) {
                if (!$this->refusedForGood($refusal)) {
                    throw $refusal;
                }

                report($refusal);
                $this->fail($refusal);
            }

            return;
        }

        if (!$application->usesGitHubToken() || !GitHubAppClient::isFullName($repository)) {
            return;
        }

        $connection = $application->githubConnection();

        try {
            $providers->github($connection)->postDeployStatus(
                $repository,
                $deployment->commit_hash,
                $state,
                $links->deployment($application, $deployment),
                $this->description($deployment, $application, $server, $state),
                'coresmith/' . $application->slug,
            );
        } catch (GitProviderException $refusal) {
            if ($refusal instanceof GitHubInstallationException && $connection->markRefused($refusal)) {
                return;
            }

            if (!$this->refusedForGood($refusal)) {
                throw $refusal;
            }

            report($refusal);
            $this->fail($refusal);
        }
    }

    private static function oauthConnection(Application $application): ?SourceProvider
    {
        $connection = $application->sourceProvider;

        return $connection instanceof SourceProvider && !$connection->trashed() && $connection->connected() && in_array($connection->type, LinkRepository::TYPES, true) ? $connection : null;
    }

    private function refusedForGood(GitProviderException $refusal): bool
    {
        $status = $refusal->getCode();

        return $status >= 400 && $status < 500 && $status !== 429 && stripos($refusal->getMessage(), 'rate limit') === false;
    }

    private function superseded(Deployment $deployment): bool
    {
        return Deployment::query()
            ->where('application_id', $deployment->application_id)
            ->where('commit_hash', $deployment->commit_hash)
            ->where('id', '>', $deployment->getKey())
            ->exists();
    }

    private function description(Deployment $deployment, Application $application, Server $server, string $state): string
    {
        return match (true) {
            $state === 'pending' => $this->fitServer('Deploying to ', $server),
            $state === 'success' => $this->fitServer('Live on ', $server, ' as ' . Formats::release($deployment->release)),
            $state === 'error' => $application->current_release === null ? 'Deploy cancelled, the app has no live release yet' : 'Deploy cancelled. The previous release is still live',
            DeploymentPresenter::reachedUsers($deployment) => 'Deploy failed after going live. Read the log',
            $application->current_release === null => 'Deploy failed. The app has no live release yet',
            default => 'Deploy failed. The previous release is still live',
        };
    }

    private function fitServer(string $before, Server $server, string $after = ''): string
    {
        return $before . mb_substr((string) $server->name, 0, max(0, self::DESCRIPTION_LIMIT - mb_strlen($before . $after))) . $after;
    }
}
