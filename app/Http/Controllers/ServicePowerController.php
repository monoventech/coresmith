<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\ServiceAction;
use App\Enums\ServiceStatus;
use App\Jobs\ChangeService;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ServicePowerController extends Controller
{
    private const LOGGED = ['start' => 'service_started', 'stop' => 'service_stopped', 'restart' => 'service_restarted'];

    public function __invoke(Request $request, Server $server, Service $service, ServiceAction $action): RedirectResponse
    {
        $this->authorize('update', $service);
        abort_unless($action !== ServiceAction::Apply, 404);
        abort_unless($service->status === ServiceStatus::Ready, 409);

        $service->forgetTrouble()->forceFill([
            'wanted' => $action !== ServiceAction::Stop,
            'awaits_sign_in' => $service->awaits_sign_in && $action === ServiceAction::Stop,
            'active_state' => null,
            'sub_state' => null,
            'error' => null,
        ])->save();

        ChangeService::dispatch($service, $action);
        activity()->performedOn($service)->withProperties(['by' => $request->user()->name])->log(self::LOGGED[$action->value]);

        return back()->with('success', match ($action) {
            ServiceAction::Stop => "Stopping {$service->name}. It stays off until you start it.",
            ServiceAction::Restart => "Restarting {$service->name}.",
            default => "Starting {$service->name}.",
        });
    }
}
