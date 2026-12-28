<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\PowerState;
use App\Jobs\RefreshEncoreConfig;
use App\Models\Application;
use App\Models\ApplicationBucket;
use App\Models\Server;
use App\Services\Deployment\ApplicationBucketInput;
use App\Stacks\GoTooling;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class ApplicationBucketController extends Controller
{
    public function update(Request $request, Server $server, Application $application): RedirectResponse
    {
        $this->authorize('manageEnvironment', $application);
        abort_unless($application->server_id === $server->id, 404);

        $validated = $request->validate(ApplicationBucketInput::rules($application->bucket()->exists()), ApplicationBucketInput::messages());
        $values = ApplicationBucketInput::values($validated);
        $values['prefix'] ??= ApplicationBucket::defaultFolder($application);
        $other = $this->sharing($application, $values);

        if ($other !== null) {
            throw ValidationException::withMessages(['prefix' => "{$other->name} already keeps its files in this folder of {$values['bucket']}. Choose another folder."]);
        }

        $application->bucket()->updateOrCreate([], $values);

        activity()->performedOn($application)->causedBy($request->user())->withProperties(['bucket' => $values['bucket']])->log('object_storage_connected');

        return back()->with('success', match ($this->refresh($application)) {
            'live' => "Saved. {$application->name} restarts with the bucket in a few seconds.",
            'resting' => "Saved. {$application->name} picks up the bucket when it starts again.",
            'undeployed' => "Saved. The first deploy gives {$application->name} the bucket.",
            default => 'Saved.',
        });
    }

    public function destroy(Request $request, Server $server, Application $application): RedirectResponse
    {
        $this->authorize('manageEnvironment', $application);
        abort_unless($application->server_id === $server->id, 404);

        $bucket = $application->bucket()->first();
        $bucket?->delete();

        activity()->performedOn($application)->causedBy($request->user())->withProperties(['bucket' => $bucket?->bucket])->log('object_storage_disconnected');

        return back()->with('success', match ($this->refresh($application)) {
            'live' => "Disconnected. {$application->name} restarts without the bucket in a few seconds.",
            'resting' => "Disconnected. {$application->name} won't have the bucket when it starts again.",
            default => 'Disconnected.',
        });
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function sharing(Application $application, array $values): ?Application
    {
        return ApplicationBucket::query()
            ->with('application')
            ->where('application_id', '!=', $application->getKey())
            ->whereHas('application', fn($query) => $query->where('team_id', $application->team_id))
            ->where('bucket', $values['bucket'])
            ->where('prefix', $values['prefix'])
            ->get()
            ->first(fn(ApplicationBucket $bucket): bool => $bucket->endpoint === ($values['endpoint'] ?? null))
            ?->application;
    }

    private function refresh(Application $application): ?string
    {
        $declared = GoTooling::fromArray(((array) $application->stack)['language_tooling'] ?? null)?->encore['buckets'] ?? [];

        if ($declared === []) {
            return null;
        }

        if ($application->current_release === null) {
            return 'undeployed';
        }

        RefreshEncoreConfig::dispatch($application);

        return in_array($application->power_state, [PowerState::Stopped, PowerState::Sleeping], true) ? 'resting' : 'live';
    }
}
