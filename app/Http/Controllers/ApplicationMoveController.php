<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\MoveRefused;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\Server;
use App\Services\Moves\Servers\AppMoves;
use App\Services\Moves\Servers\MoveCheck;
use App\Services\Moves\Servers\MoveData;
use App\Services\Moves\Servers\MoveTargets;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class ApplicationMoveController extends Controller
{
    public function check(Request $request, Server $server, Application $application, MoveTargets $targets, MoveCheck $check): JsonResponse
    {
        $this->authorize('move', $application);
        abort_unless($application->server_id === $server->id, 404);

        $result = $check->read($application);
        $server = $application->server;

        return response()->json([
            'refusal' => $targets->refusal($application),
            'deployed' => $application->current_release !== null,
            'commit' => $targets->liveCommit($application),
            'servers' => $targets->for($request->user(), $application),
            'domains' => $targets->domains($application),
            'check' => $result->toArray(),
            'data' => $server === null ? null : MoveData::refusal($application, $server, $result),
            'copies' => $server === null || !$result->holdsData() ? [] : MoveData::summary($server, $result),
            'stays' => $targets->staying($application),
        ]);
    }

    public function store(Request $request, Server $server, Application $application, AppMoves $moves): RedirectResponse
    {
        $this->authorize('move', $application);
        abort_unless($application->server_id === $server->id, 404);

        $id = (string) $request->validate(['server' => ['required', 'string']], ['server.required' => "Pick the server {$application->name} moves to."])['server'];
        $to = Server::query()->where('team_id', $application->team_id)->whereKey($id)->first();

        if ($to === null) {
            throw ValidationException::withMessages(['server' => "Pick the server {$application->name} moves to."]);
        }

        try {
            $move = $moves->start($application, $to, $request->user());
        } catch (MoveRefused $refused) {
            throw ValidationException::withMessages(['server' => $refused->getMessage()]);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['server' => "Coresmith is already starting a move for {$application->name}. Try again in a minute."]);
        }

        return to_route('servers.applications.show', [$to, $application->refresh()])->with('success', match (true) {
            $move->state === ApplicationMove::FINISHED => "Moved. {$application->name} is on {$to->name} now.",
            $server->unreachable_since !== null => "Moving {$application->name} to {$to->name}.",
            $move->state === ApplicationMove::COPYING => $move->was('current_release') === null
                ? "Moving {$application->name} to {$to->name}. Coresmith copies its data first."
                : "Moving {$application->name} to {$to->name}. Visitors see the maintenance page on {$server->name} while Coresmith copies its data.",
            default => "Moving {$application->name} to {$to->name}. It keeps answering on {$server->name} until the new copy is live.",
        });
    }

    public function destroy(Request $request, Server $server, Application $application, AppMoves $moves): RedirectResponse
    {
        $this->authorize('move', $application);
        abort_unless($application->server_id === $server->id, 404);

        $move = $application->activeMove()->with(['fromServer', 'toServer', 'deployment'])->first();

        if ($move === null) {
            return back()->with('error', "{$application->name} isn't moving.");
        }

        $refusal = $moves->cancel($move, $request->user());

        if ($refusal !== null) {
            return back()->with('error', $refusal);
        }

        $move->refresh();
        $application->refresh();

        return $move->state === ApplicationMove::CANCELLED
            ? to_route('servers.applications.show', [$application->server, $application])->with('success', "Cancelled. {$application->name} stays on {$move->fromServer?->name}.")
            : back()->with('success', "Cancelling. {$application->name} keeps answering on {$move->fromServer?->name}.");
    }

    public function finish(Request $request, Server $server, Application $application, AppMoves $moves): RedirectResponse
    {
        $this->authorize('move', $application);
        abort_unless($application->server_id === $server->id, 404);

        $move = $application->activeMove()->with('fromServer')->first();

        if ($move?->state !== ApplicationMove::CUT_OVER) {
            return back()->with('error', "There's no old copy of {$application->name} to remove.");
        }

        $moves->finish($move);

        return back()->with('success', "Removing {$application->name} from {$move->fromServer?->name}.");
    }
}
