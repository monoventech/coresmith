<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\SourceProviderType;
use App\Events\FleetChanged;
use App\Exceptions\GitProviderException;
use App\Models\Application;
use App\Models\SourceProvider;
use App\Models\WebhookEndpoint;
use App\Services\Git\DeployKeyManager;
use App\Services\Git\GitProviderFactory;
use App\Services\Git\Providers\OAuthGitClient;
use App\Services\Git\RefusalReason;
use App\Services\Git\Repository;
use App\Services\Teams\TeamUrls;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use Throwable;

final class LinkRepository implements ShouldQueue
{
    use Queueable;

    public const TYPES = [SourceProviderType::GitLab, SourceProviderType::Bitbucket];

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(private readonly Application $application) {}

    public function handle(GitProviderFactory $git, DeployKeyManager $keys, TeamUrls $urls): void
    {
        $application = $this->application;
        $connection = $application->sourceProvider;
        $repository = Repository::slug((string) $application->repository_url);

        if (!$connection instanceof SourceProvider || !in_array($connection->type, self::TYPES, true) || $repository === null) {
            return;
        }

        $label = $connection->type->label();

        if ($connection->trashed() || !$connection->connected()) {
            $application->forceFill(['repository_link_error' => "The {$label} connection isn't there any more, so Coresmith couldn't add the deploy key and webhook to {$repository}. Add the deploy key by hand below, or connect {$label} again in Settings, Git."])->save();

            return;
        }

        $client = $git->for($connection);

        if (!$client instanceof OAuthGitClient) {
            return;
        }

        try {
            if ($application->repository_key_id === null) {
                $application = $keys->ensure($application);
                $public = (string) $application->deploy_key_public;
                $application->forceFill(['repository_key_id' => $client->deployKeyId($repository, $public) ?? $client->createDeployKey($repository, $public, "Coresmith: {$application->name}")])->save();
            }

            $endpoint = $application->webhookEndpoints()->where('provider', $connection->type->value)->first()
                ?? WebhookEndpoint::query()->create(['application_id' => $application->getKey(), 'provider' => $connection->type->value, 'secret' => Str::random(40), 'active' => true]);

            if ($endpoint->hook_id === null) {
                $endpoint->forceFill(['hook_id' => $client->createWebhook($repository, $urls->canonical(route('webhooks.deploy', $endpoint, false)), (string) $endpoint->secret)])->save();
            }

            $application->forceFill(['repository_link_error' => null])->save();
        } catch (GitProviderException $refusal) {
            $said = RefusalReason::sentence(Str::after($refusal->getMessage(), "{$label} rejected the request: "));
            $application->forceFill(['repository_link_error' => Str::limit("{$label} didn't let Coresmith add the deploy key and webhook to {$repository}. It said: {$said} Add the deploy key by hand below, or make {$connection->name} a maintainer of the repository, then try again.", 490)])->save();
        } catch (ConnectionException) {
            $application->forceFill(['repository_link_error' => self::unreachable($label, $repository)])->save();
        }

        FleetChanged::forApplication($application);
    }

    public function failed(Throwable $exception): void
    {
        $application = $this->application->fresh();
        $connection = $application?->sourceProvider;
        $repository = Repository::slug((string) $application?->repository_url);

        if ($application === null || !$connection instanceof SourceProvider || $repository === null || $application->repository_link_error !== null) {
            return;
        }

        $application->forceFill(['repository_link_error' => self::unreachable($connection->type->label(), $repository)])->save();
        FleetChanged::forApplication($application);
    }

    private static function unreachable(string $label, string $repository): string
    {
        return "Coresmith couldn't reach {$label} to add the deploy key and webhook to {$repository}. Try again in a minute.";
    }
}
