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
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use Throwable;

final class LinkRepository implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const TYPES = [SourceProviderType::GitLab, SourceProviderType::Bitbucket];

    private const MESSAGE_LIMIT = 490;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    public function __construct(private readonly Application $application) {}

    public function uniqueId(): string
    {
        return (string) $this->application->getKey();
    }

    public function handle(GitProviderFactory $git, DeployKeyManager $keys, TeamUrls $urls): void
    {
        $application = $this->application;
        $connection = $application->sourceProvider;
        $repository = Repository::slug((string) $application->repository_url);

        if ($application->trashed() || !$connection instanceof SourceProvider || !in_array($connection->type, self::TYPES, true) || $repository === null) {
            return;
        }

        $label = $connection->type->label();

        if ($connection->trashed() || !$connection->connected()) {
            self::refuse($application, "The {$label} connection isn't there any more, so Coresmith couldn't add the deploy key and webhook to {$repository}. Copy the public key and add it to the repository yourself, or connect {$label} again in Settings, Git.");

            return;
        }

        $client = $git->for($connection);

        if (!$client instanceof OAuthGitClient) {
            return;
        }

        $keyAdded = $application->repository_key_id !== null;

        try {
            if (!$keyAdded) {
                $application = $keys->ensure($application);
                $public = (string) $application->deploy_key_public;
                $application->forceFill(['repository_key_id' => $client->deployKeyId($repository, $public) ?? $client->createDeployKey($repository, $public, "Coresmith: {$application->name}")])->save();
                $keyAdded = true;
            }

            $endpoint = $application->webhookEndpoints()->where('provider', $connection->type->value)->first()
                ?? WebhookEndpoint::query()->create(['application_id' => $application->getKey(), 'provider' => $connection->type->value, 'secret' => Str::random(40), 'active' => true]);

            if ($endpoint->hook_id === null) {
                $endpoint->forceFill(['hook_id' => $client->createWebhook($repository, $urls->canonical(route('webhooks.deploy', $endpoint, false)), (string) $endpoint->secret)])->save();
            }

            $application->forceFill(['repository_link_error' => null])->save();
        } catch (GitProviderException $refusal) {
            self::refuse($application, self::refusal($connection, $repository, $keyAdded, $refusal));

            return;
        } catch (ConnectionException) {
            self::refuse($application, self::unreachable($label, $repository, $keyAdded));

            return;
        }

        if (Application::withTrashed()->find($application->getKey())?->trashed() === true) {
            (new UnlinkRepository($application->fresh() ?? $application))->handle($git);

            return;
        }

        FleetChanged::forApplication($application);
    }

    public function failed(Throwable $exception): void
    {
        $application = $this->application->fresh();
        $repository = Repository::slug((string) $application?->repository_url);

        if ($application === null || $application->trashed() || $repository === null || $application->repository_link_error !== null) {
            return;
        }

        self::refuse($application, "Coresmith couldn't finish adding the deploy key and webhook to {$repository}. Try again in a minute.");
    }

    private static function refuse(Application $application, string $message): void
    {
        $application->forceFill(['repository_link_error' => Str::limit($message, self::MESSAGE_LIMIT)])->save();
        FleetChanged::forApplication($application);
    }

    private static function refusal(SourceProvider $connection, string $repository, bool $keyAdded, GitProviderException $refusal): string
    {
        $label = $connection->type->label();
        $said = RefusalReason::sentence(Str::after($refusal->getMessage(), "{$label} rejected the request: "));
        $role = $connection->type === SourceProviderType::GitLab ? 'a maintainer' : 'an admin';
        $what = $keyAdded ? 'the webhook' : 'the deploy key and webhook';
        $status = $refusal->getCode();

        if ($status >= 500 || $status === 429) {
            return "{$label} couldn't add {$what} to {$repository} just now. It said: {$said} Try again in a minute.";
        }

        return $keyAdded
            ? "{$label} didn't let Coresmith add a webhook to {$repository}, so pushes aren't delivered here yet. It said: {$said} Check that {$connection->name} is {$role} of the repository and that {$label} can reach Coresmith's address, then try again."
            : "{$label} didn't let Coresmith add the deploy key and webhook to {$repository}. It said: {$said} Copy the public key and add it to the repository yourself, or make {$connection->name} {$role} of the repository, then try again.";
    }

    private static function unreachable(string $label, string $repository, bool $keyAdded): string
    {
        return "Coresmith couldn't reach {$label} to add " . ($keyAdded ? 'the webhook' : 'the deploy key and webhook') . " to {$repository}. Try again in a minute.";
    }
}
