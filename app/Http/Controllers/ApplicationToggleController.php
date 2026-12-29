<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\PowerState;
use App\Exceptions\CronListRefused;
use App\Models\Application;
use App\Models\Server;
use App\Services\Panel\CronJobs;
use App\Services\Panel\Reverb;
use App\Services\Panel\SmartToggles;
use App\Services\Server\PortAllocator;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ApplicationToggleController extends Controller
{
    public function update(Request $request, Server $server, Application $application, string $toggle, SmartToggles $toggles): RedirectResponse
    {
        $this->authorize('update', $application);
        abort_unless($application->server_id === $server->id, 404);
        abort_unless(in_array($toggle, $toggles->available($application), true), 404);

        $on = (bool) $request->validate(['on' => ['required', 'boolean']])['on'];
        $label = $toggles->label($toggle);

        if ($toggle === SmartToggles::MAINTENANCE && $application->power_state === PowerState::Stopped) {
            return back()->with('error', 'The app is stopped, so visitors already see the maintenance page. Start it first.');
        }

        if ($toggles->isOn($application, $toggle) === $on) {
            return back();
        }

        if ($toggle === SmartToggles::SCHEDULER && $on && count(app(CronJobs::class)->entries($application)) >= CronJobs::MAX_ENTRIES) {
            return back()->with('error', 'This app already has ' . CronJobs::MAX_ENTRIES . ' cron jobs. Remove one, then turn the scheduler on.');
        }

        $problem = $toggle === SmartToggles::REVERB && $on ? app(Reverb::class)->problem($application) : null;

        if ($problem !== null) {
            return back()->with('error', $problem);
        }

        $asleep = $application->power_state === PowerState::Sleeping;

        try {
            $toggles->apply($application, $toggle, $on);
        } catch (CronListRefused $e) {
            return back()->with('error', $e->getMessage());
        } catch (LockTimeoutException) {
            return back()->with('error', PortAllocator::busy($server));
        }

        $message = match (true) {
            $toggle === SmartToggles::MAINTENANCE && $on => 'Maintenance page is on. Visitors see it now, your processes keep running.',
            $toggle === SmartToggles::MAINTENANCE => 'Maintenance page is off. Traffic reaches the app again.',
            $toggle === SmartToggles::AUTO_DEPLOY && $on && !$application->deployedBefore() => "Auto deploy is on. It starts after the app's first deploy.",
            $toggle === SmartToggles::AUTO_DEPLOY && $on => "Auto deploy is on, {$application->repository_branch} deploys whenever it changes.",
            $toggle === SmartToggles::AUTO_DEPLOY => 'Auto deploy is off. Deploy from this page when you\'re ready.',
            $toggle === SmartToggles::SLEEP && $on => 'Sleep when idle is on. The app stops after ' . SmartToggles::IDLE_MINUTES . ' minutes without a visit.',
            $toggle === SmartToggles::SLEEP && $asleep => 'Sleep when idle is off. The app is starting and stays awake.',
            $toggle === SmartToggles::SLEEP => 'Sleep when idle is off. The app stays awake.',
            in_array($toggle, [SmartToggles::REVERB, SmartToggles::INERTIA_SSR], true) && $on => "{$label} starts with the next deploy.",
            $toggle === SmartToggles::SCHEDULER && $on && $application->current_release === null => 'It runs after the first deploy.',
            $toggle === SmartToggles::SCHEDULER && $on && $application->power_state === PowerState::Stopped => 'It runs once you start the app.',
            $on => "{$label} is starting on {$server->name}, no deployment needed.",
            default => "{$label} stopped. Nothing else was touched.",
        };

        return back()->with('success', 'Saved. ' . $message);
    }
}
