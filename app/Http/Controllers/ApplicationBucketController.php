<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\PowerState;
use App\Jobs\RefreshEncoreConfig;
use App\Models\Application;
use App\Models\Server;
use App\Services\Deployment\ApplicationBucketInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ApplicationBucketController extends Controller
{
    public function update(Request $request, Server $server, Application $application): RedirectResponse
    {
        $this->authorize('manageEnvironment', $application);
        abort_unless($application->server_id === $server->id, 404);

        $validated = $request->validate(ApplicationBucketInput::rules($application->bucket()->exists()), ApplicationBucketInput::messages());
        $application->bucket()->updateOrCreate([], ApplicationBucketInput::values($validated));

        activity()->performedOn($application)->causedBy($request->user())->withProperties(['bucket' => $validated['bucket']])->log('object_storage_connected');

        return back()->with('success', $this->refresh($application) ? "Saved. {$application->name} restarts with the bucket in a few seconds." : 'Saved.');
    }

    public function destroy(Request $request, Server $server, Application $application): RedirectResponse
    {
        $this->authorize('manageEnvironment', $application);
        abort_unless($application->server_id === $server->id, 404);

        $application->bucket()->delete();

        activity()->performedOn($application)->causedBy($request->user())->log('object_storage_disconnected');

        return back()->with('success', $this->refresh($application) ? "Disconnected. {$application->name} restarts without the bucket in a few seconds." : 'Disconnected.');
    }

    private function refresh(Application $application): bool
    {
        if ($application->current_release === null) {
            return false;
        }

        RefreshEncoreConfig::dispatch($application);

        return !in_array($application->power_state, [PowerState::Stopped, PowerState::Sleeping], true);
    }
}
