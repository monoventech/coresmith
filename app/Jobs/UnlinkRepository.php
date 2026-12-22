<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Application;
use App\Models\SourceProvider;
use App\Services\Git\GitProviderFactory;
use App\Services\Git\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class UnlinkRepository implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(private readonly Application $application) {}

    public function handle(GitProviderFactory $git): void
    {
        $application = $this->application;
        $connection = $application->sourceProvider;
        $repository = Repository::slug((string) $application->repository_url);

        if (!$connection instanceof SourceProvider || $connection->trashed() || !$connection->connected() || !in_array($connection->type, LinkRepository::TYPES, true) || $repository === null) {
            return;
        }

        $client = $git->for($connection);

        foreach ($application->webhookEndpoints()->whereNotNull('hook_id')->get() as $endpoint) {
            rescue(fn() => $client->deleteWebhook($repository, (string) $endpoint->hook_id), report: false);
            $endpoint->forceFill(['hook_id' => null])->save();
        }

        if ($application->repository_key_id !== null) {
            rescue(fn() => $client->deleteDeployKey($repository, (string) $application->repository_key_id), report: false);
            $application->forceFill(['repository_key_id' => null])->saveQuietly();
        }
    }
}
