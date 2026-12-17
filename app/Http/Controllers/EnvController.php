<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\Server;
use App\Services\Deployment\AppSettings;
use App\Services\Deployment\EnvironmentFile;
use App\Services\Panel\Formats;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class EnvController extends Controller
{
    public function __construct(private readonly AppSettings $settings) {}

    public function update(Request $request, Server $server, Application $application): RedirectResponse
    {
        $this->authorize('manageEnvironment', $application);

        abort_unless($application->server_id === $server->id, 404);

        $validated = $request->validate([
            'restart' => ['sometimes', 'boolean'],
            'env' => ['nullable', 'string', 'max:65535', function (string $attribute, mixed $value, Closure $fail): void {
                $error = app(EnvironmentFile::class)->firstError((string) $value);

                if ($error !== null) {
                    $fail($error);
                }
            }],
        ]);

        $changed = $this->settings->change($application, $validated['env'] ?? null);
        activity()->performedOn($application)->log('environment_updated');
        $built = AppSettings::builtIn($changed);
        $runs = $this->settings->runs($application);
        $idle = $runs && AppSettings::idle($application);
        $away = AppSettings::away($application);
        $restarts = $runs && !$away && ($idle || (($validated['restart'] ?? false) && $request->user()->can('update', $application))) && $this->settings->outdated($application);
        $restarts && $this->settings->renew($application);

        return back()->with('success', implode(' ', array_filter([
            'Saved.',
            match (true) {
                $changed === [], count($built) === count($changed) => null,
                $runs && $away => "{$server->name} isn't answering, so {$application->name} can't have the new values yet.",
                $idle => "{$application->name} uses the new values when it starts.",
                $restarts => "Restarting {$application->name} with the new values.",
                $runs => "{$application->name} still runs with the older values.",
                default => "{$application->name} uses the new values from its next deploy.",
            },
            $built === [] ? null : Formats::some($built) . (count($built) === 1 ? ' is part of the build, so it changes at the next deploy.' : ' are part of the build, so they change at the next deploy.'),
        ])));
    }

    public function restart(Server $server, Application $application): RedirectResponse
    {
        $this->authorize('update', $application);
        abort_unless($application->server_id === $server->id, 404);

        if (AppSettings::away($application)) {
            return back()->with('error', "{$server->name} isn't answering, so {$application->name} can't restart now.");
        }

        $this->settings->waiting($application) && $this->settings->renew($application);

        return back()->with('success', "Restarting {$application->name} with its new settings.");
    }
}
