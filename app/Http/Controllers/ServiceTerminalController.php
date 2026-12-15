<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\ServiceStatus;
use App\Enums\TerminalMode;
use App\Models\Server;
use App\Models\Service;
use App\Services\Services\Agent;
use App\Services\Terminal\TerminalOpening;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class ServiceTerminalController extends Controller
{
    public function __invoke(Request $request, Server $server, Service $service, TerminalOpening $terminals): RedirectResponse
    {
        $this->authorize('openTerminal', $service);
        abort_unless($service->status === ServiceStatus::Ready, 409);

        $live = $terminals->live($request->user(), $server, $service);

        if ($live !== null) {
            return to_route('servers.terminal.show', [$server, $live]);
        }

        if (($reason = $terminals->unavailable($server)) !== null) {
            throw ValidationException::withMessages(['mode' => $reason]);
        }

        $confirmed = $terminals->confirmed($request);

        $request->validate([
            'cols' => ['nullable', 'integer', 'between:20,500'],
            'rows' => ['nullable', 'integer', 'between:5,200'],
            'sign_in' => ['nullable', 'boolean'],
            'password' => $confirmed ? ['nullable', 'string'] : ['required', 'string', 'current_password'],
        ], [
            'password.required' => 'Enter your password to open a terminal.',
            'password.current_password' => "That password isn't right.",
        ]);

        if (!$confirmed) {
            $request->session()->put('auth.password_confirmed_at', time());
        }

        return to_route('servers.terminal.show', [$server, $terminals->open($request, $server, TerminalMode::Service, [
            'service_id' => $service->id,
            'sign_in' => $request->boolean('sign_in') && Agent::of($service->kind) !== null,
        ])]);
    }
}
