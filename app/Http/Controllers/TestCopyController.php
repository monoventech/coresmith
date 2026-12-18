<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Ability;
use App\Http\Requests\Database\TestCopyRefreshRequest;
use App\Http\Requests\Database\TestCopyRequest;
use App\Jobs\RefreshTestCopy;
use App\Models\DatabaseHistory;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\History\DatabaseHistories;
use App\Services\Database\RestorePlaces;
use App\Services\Database\TestCopies\HiddenColumn;
use App\Services\Database\TestCopies\TestCopies;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class TestCopyController extends Controller
{
    public function columns(Request $request, Server $server, ManagedDatabase $database, TestCopies $copies): JsonResponse
    {
        $this->assertSource($request, $server, $database, $copies);
        $columns = $copies->columns($database);

        return response()->json(is_string($columns) ? ['error' => $columns] : $columns);
    }

    public function store(TestCopyRequest $request, Server $server, ManagedDatabase $database, TestCopies $copies, RestorePlaces $places, DatabaseHistories $histories): RedirectResponse
    {
        $this->assertSource($request, $server, $database, $copies);
        $from = (string) $request->validated('from');
        $kept = null;
        $moment = null;

        if ($from === TestCopies::MOMENT) {
            $moment = $request->moment();
            $history = DatabaseHistory::of($server, $database->type);
            $kept = $moment === null || $history === null || $histories->refusal($server) !== null || $moment->lt($database->created_at) ? null : $histories->copyFor($history, $moment);
            $kept ?? throw ValidationException::withMessages(['moment' => "Coresmith can't go back to that minute. Pick one it has kept."]);
        }

        $on = $places->pick($request->user(), $database, $request->validated('on'), $kept === null ? null : [(int) $kept->major]);
        $copy = $copies->make($request->user(), $database, $on, $from, $request->hides(), $kept, $moment);

        return to_route('servers.databases.show', [$on, $copy])->with('success', "Making {$copy->name}" . ($on->is($server) ? '' : " on {$on->name}") . ", a test copy of {$database->name}.");
    }

    public function refresh(TestCopyRefreshRequest $request, Server $server, ManagedDatabase $database, TestCopies $copies): RedirectResponse
    {
        abort_unless($database->server_id === $server->id && $database->isTestCopy(), 404);
        $source = $database->testCopySource();

        if ($source === null) {
            return back()->with('error', ((array) $database->branch)['of_name'] . " is gone, so {$database->name} can't be refreshed.");
        }

        $this->authorize('restore', $source);
        $refusal = $copies->refusal($source);
        $refusal === null || throw ValidationException::withMessages(['from' => $refusal]);
        $from = (string) $request->validated('from');

        if ($from === TestCopies::NOW && !$server->is($source->server) && $source->team?->backupDestination === null) {
            throw ValidationException::withMessages(['from' => "A backup made now reaches {$server->name} through your bucket, and this team has none. Refresh it from {$source->name}'s newest backup, or connect a bucket in Settings, Team first."]);
        }

        $stamp = $from === TestCopies::NEWEST ? $copies->newest($source, $server)->stamp : now()->format('YmdHis');
        $by = (string) $request->user()->getKey();

        $claimed = $database->newQuery()->whereKey($database->getKey())->where(fn($query) => $query->whereNull('restore')->orWhere('restore->state', '!=', 'running'))->update(['restore' => json_encode([
            'state' => 'running', 'stamp' => $stamp, 'step' => 'queued', 'copy_of' => $source->name, 'of' => (string) $source->getKey(), 'test' => true, 'refresh' => true, 'safety' => null, 'error' => null, 'by' => $by, 'started_at' => now()->toIso8601String(), 'finished_at' => null,
        ])]);

        if ($claimed === 0) {
            return back()->with('error', "{$database->name} is already being filled. Try again once it's done.");
        }

        $hides = $request->hides();
        RefreshTestCopy::dispatch($database->fresh() ?? $database, $from, $stamp, $request->stops(), $by, $hides === null ? null : array_map(fn(HiddenColumn $hide): array => $hide->toArray(), $hides));

        return back()->with('success', "Refreshing {$database->name} from {$source->name}.");
    }

    private function assertSource(Request $request, Server $server, ManagedDatabase $database, TestCopies $copies): void
    {
        $this->authorize('restore', $database);
        abort_unless($request->user()->hasTeamAbility($server->team, Ability::CreateDatabase), 403);
        abort_unless($database->server_id === $server->id, 404);

        $refusal = $copies->refusal($database);
        $refusal === null || throw ValidationException::withMessages(['from' => $refusal]);
    }
}
