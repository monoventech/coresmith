<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\TeamRole;
use App\Enums\TerminalMode;
use App\Jobs\RunTerminal;
use App\Models\Application;
use App\Models\Server;
use App\Models\TerminalSession;
use App\Models\User;
use App\Rules\TwoFactorCode;
use App\Services\Panel\ServerPresenter;
use App\Services\Services\Agent;
use App\Services\Teams\TeamAccess;
use App\Services\Terminal\TerminalChanges;
use App\Services\Terminal\TerminalOpening;
use App\Services\Terminal\TerminalScreen;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class TerminalController extends Controller
{
    public function __construct(private readonly TerminalOpening $terminals) {}

    public function create(Request $request, Server $server, ServerPresenter $presenter, TeamAccess $access): Response|RedirectResponse
    {
        $user = $request->user();
        $root = $user->can('openRootTerminal', $server);
        $app = $user->can('openTerminal', $server);

        abort_unless($root || $app, 403);

        $live = $this->terminals->live($user, $server);

        if ($live !== null) {
            return to_route('servers.terminal.show', [$server, $live]);
        }

        return Inertia::render('servers/TerminalStart', [
            'server' => $presenter->header($server, $user),
            'modes' => [
                'app' => ['allowed' => $app, 'reason' => $app ? null : 'You can open a terminal only on servers you added.'],
                'root' => ['allowed' => $root, 'reason' => $root ? null : $this->rootRefusal($user, $server)],
            ],
            'applications' => $this->applications($access, $user, $server),
            'chosen' => $request->query('app'),
            'asks' => $this->asks($request, $user),
            'unavailable' => $this->terminals->unavailable($server),
            'open_href' => route('servers.terminal.store', $server),
        ]);
    }

    public function store(Request $request, Server $server, TeamAccess $access): RedirectResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'mode' => ['required', Rule::enum(TerminalMode::class)->except([TerminalMode::Service])],
            'application' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string'],
            'cols' => ['nullable', 'integer', 'between:20,500'],
            'rows' => ['nullable', 'integer', 'between:5,200'],
        ], [
            'mode.required' => 'Choose who the shell runs as.',
            'mode.enum' => 'Choose who the shell runs as.',
        ]);

        $mode = TerminalMode::from($validated['mode']);
        $this->authorize($mode === TerminalMode::Root ? 'openRootTerminal' : 'openTerminal', $server);

        $live = $this->terminals->live($user, $server);

        if ($live !== null) {
            return to_route('servers.terminal.show', [$server, $live]);
        }

        if (($reason = $this->terminals->unavailable($server)) !== null) {
            throw ValidationException::withMessages(['mode' => $reason]);
        }

        $application = null;

        if ($mode === TerminalMode::App) {
            $application = $access->applicationsOn($user, $server)
                ->whereNotNull('current_release')
                ->get()
                ->first(fn(Application $candidate): bool => in_array((string) ($validated['application'] ?? ''), [(string) $candidate->getRouteKey(), (string) $candidate->getKey()], true));

            if ($application === null) {
                throw ValidationException::withMessages(['application' => 'Choose an app that has a live release on this server.']);
            }
        }

        $asks = $this->asks($request, $user)[$mode->value];
        $request->validate(array_filter([
            'password' => $asks['password'] ? ['required', 'string', 'current_password'] : null,
            'code' => $asks['code'] ? ['required', 'string', new TwoFactorCode($user)] : null,
        ]), [
            'password.required' => 'Enter your password to open a terminal.',
            'password.current_password' => "That password isn't right.",
            'code.required' => 'Enter the code from your authenticator app.',
        ]);

        if ($asks['password']) {
            $request->session()->put('auth.password_confirmed_at', time());
        }

        $session = $this->terminals->open($request, $server, $mode, ['application_id' => $application?->id]);

        return to_route('servers.terminal.show', [$server, $session]);
    }

    public function show(Request $request, Server $server, TerminalSession $terminal, ServerPresenter $presenter, TerminalScreen $screens): Response
    {
        abort_unless($terminal->user_id === $request->user()->id, 404);

        $terminal->loadMissing(['application', 'service']);

        return Inertia::render('servers/TerminalSession', [
            'server' => $presenter->header($server, $request->user()),
            'terminal' => TerminalController::present($terminal),
            'links' => [
                'input' => route('servers.terminal.input', [$server, $terminal]),
                'resize' => route('servers.terminal.resize', [$server, $terminal]),
                'check_in' => route('servers.terminal.check-in', [$server, $terminal]),
                'screen' => route('servers.terminal.screen', [$server, $terminal]),
                'end' => route('servers.terminal.destroy', [$server, $terminal]),
                'again' => $terminal->service === null ? route('servers.terminal', $server) : route('servers.services.show', [$server, $terminal->service]),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(TerminalSession $terminal): array
    {
        $opened = $terminal->started_at !== null;
        $checking = $opened && $terminal->mode !== TerminalMode::Service && $terminal->changes === null && $terminal->ended_at !== null && $terminal->ended_at->gt(now()->subMinutes(2));

        return [
            'id' => $terminal->getKey(),
            'mode' => $terminal->mode->value,
            'application' => $terminal->application?->name,
            'service' => $terminal->service === null ? null : ['name' => $terminal->service->name, 'agent' => $terminal->sign_in ? Agent::of($terminal->service->kind)?->name : null],
            'as' => $terminal->mode === TerminalMode::Root ? 'root' : (string) ($terminal->service ?? $terminal->application)?->system_user,
            'status' => $terminal->status->value,
            'started_at' => $terminal->started_at?->getTimestamp(),
            'ends_at' => $terminal->started_at?->addSeconds(RunTerminal::LIMIT_SECONDS)->getTimestamp(),
            'idle_seconds' => RunTerminal::IDLE_SECONDS,
            'ended' => $terminal->live() ? null : [
                'reason' => $terminal->end_reason?->value,
                'sentence' => $terminal->end_reason?->sentence(),
                'minutes' => !$opened || $terminal->ended_at === null ? 0 : (int) round($terminal->started_at->diffInMinutes($terminal->ended_at)),
                'opened' => $opened,
                'checking' => $checking,
                'changes' => match (true) {
                    !$opened, $checking, $terminal->mode === TerminalMode::Service => [],
                    $terminal->changes === null => [TerminalChanges::unchecked()],
                    default => array_values((array) $terminal->changes),
                },
            ],
        ];
    }

    /**
     * @return array{root: array{password: bool, code: bool}, app: array{password: bool, code: bool}}
     */
    private function asks(Request $request, User $user): array
    {
        return [
            'root' => ['password' => true, 'code' => TwoFactorCode::required($user)],
            'app' => ['password' => !$this->terminals->confirmed($request), 'code' => false],
        ];
    }

    private function rootRefusal(User $user, Server $server): string
    {
        return $user->roleIn($server->team) === TeamRole::Owner && !$server->team?->root_terminals
            ? 'Root terminals are off for this team. An owner can turn them on under Settings, Team.'
            : 'Only owners can open a root shell.';
    }

    /**
     * @return list<array{key: string, name: string, user: string}>
     */
    private function applications(TeamAccess $access, User $user, Server $server): array
    {
        return $access->applicationsOn($user, $server)
            ->whereNotNull('current_release')
            ->orderBy('name')
            ->get()
            ->map(fn(Application $application): array => ['key' => (string) $application->getRouteKey(), 'name' => (string) $application->name, 'user' => (string) $application->system_user])
            ->values()
            ->all();
    }
}
