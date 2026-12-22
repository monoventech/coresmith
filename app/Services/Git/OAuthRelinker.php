<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Git;

use App\Exceptions\GitProviderException;
use App\Jobs\LinkRepository;
use App\Models\Application;
use App\Models\SourceProvider;
use Illuminate\Database\Eloquent\Builder;

final class OAuthRelinker
{
    public function __construct(private readonly OAuthRepositoryCatalog $catalog) {}

    public function adopt(SourceProvider $connection): int
    {
        if (!in_array($connection->type, LinkRepository::TYPES, true) || $connection->trashed() || !$connection->connected()) {
            return 0;
        }

        $stranded = Application::query()
            ->where('team_id', $connection->team_id)
            ->whereNotNull('repository_id')
            ->where('source_provider_id', '!=', $connection->getKey())
            ->whereHas('sourceProvider', fn(Builder $provider): Builder => $provider
                ->whereNotNull('deleted_at')
                ->where('type', $connection->type->value)
                ->when($connection->custom_host === null, fn(Builder $query): Builder => $query->whereNull('custom_host'), fn(Builder $query): Builder => $query->where('custom_host', $connection->custom_host)))
            ->orderBy('id')
            ->get();

        if ($stranded->isEmpty()) {
            return 0;
        }

        try {
            $visible = collect($this->catalog->for($connection)['repositories'])->pluck('id')->all();
        } catch (GitProviderException $e) {
            report_if(app()->hasDebugModeEnabled(), $e);

            return 0;
        }

        $moved = 0;

        foreach ($stranded as $application) {
            if (in_array((string) $application->repository_id, $visible, true) && $this->move($application, $connection)) {
                $moved++;
            }
        }

        return $moved;
    }

    private function move(Application $application, SourceProvider $to): bool
    {
        $from = $application->source_provider_id;

        $moved = Application::query()
            ->whereKey($application->getKey())
            ->where('source_provider_id', $from)
            ->update(['source_provider_id' => $to->getKey(), 'updated_at' => now()]);

        if ($moved === 0) {
            return false;
        }

        activity()
            ->performedOn($application)
            ->withProperties(['from' => $from, 'to' => $to->getKey(), 'repository' => $application->repositoryFullName()])
            ->log('application_relinked');

        return true;
    }
}
