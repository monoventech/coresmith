<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Terminal;

use App\Enums\ServerStatus;
use App\Enums\TerminalMode;
use App\Enums\TerminalStatus;
use App\Jobs\RunTerminal;
use App\Models\Server;
use App\Models\Service;
use App\Models\TerminalSession;
use App\Models\User;
use App\Services\Panel\Realtime;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class TerminalOpening
{
    public const CONFIRMED_SECONDS = 900;

    public function live(User $user, Server $server, ?Service $service = null): ?TerminalSession
    {
        return TerminalSession::query()
            ->live()
            ->where('user_id', $user->id)
            ->where('server_id', $server->id)
            ->when($service, fn($sessions, Service $one) => $sessions->where('service_id', $one->getKey()), fn($sessions) => $sessions->where('mode', '!=', TerminalMode::Service->value))
            ->latest()
            ->first();
    }

    public function confirmed(Request $request): bool
    {
        return time() - (int) $request->session()->get('auth.password_confirmed_at', 0) < self::CONFIRMED_SECONDS;
    }

    public function unavailable(Server $server): ?string
    {
        return match (true) {
            !Realtime::available() || Realtime::socket() === null => "Terminals need Coresmith's live connection, and it isn't set up on this install.",
            $server->team?->moving_at !== null, $server->status === ServerStatus::Moving => 'This server is moving, so terminals are closed until the move finishes.',
            $server->status !== ServerStatus::Active => "This server isn't set up yet. Open a terminal once it's ready.",
            $server->pending_host_key_fingerprint !== null => "This server's host key changed. Review it on the server's page first.",
            $server->unreachable_since !== null => "Coresmith can't reach this server right now, so it can't open a terminal there.",
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $about
     */
    public function open(Request $request, Server $server, TerminalMode $mode, array $about): TerminalSession
    {
        if (TerminalSession::query()->live()->count() >= (int) config('coresmith.terminals.max')) {
            throw ValidationException::withMessages(['mode' => 'Coresmith is running as many terminals as it can right now. Try again when one ends.']);
        }

        $session = TerminalSession::query()->create([
            'team_id' => $server->team_id,
            'server_id' => $server->id,
            'user_id' => $request->user()->id,
            'mode' => $mode,
            'status' => TerminalStatus::Starting,
            'cols' => (int) ($request->input('cols') ?? 120),
            'rows' => (int) ($request->input('rows') ?? 32),
            ...$about,
        ]);

        RunTerminal::dispatch($session);

        return $session;
    }
}
