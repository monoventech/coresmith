<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Ability;
use App\Http\Requests\Database\TestCopyRefreshRequest;
use App\Http\Requests\Database\TestCopyRequest;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\RestorePlaces;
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

    public function store(TestCopyRequest $request, Server $server, ManagedDatabase $database, TestCopies $copies, RestorePlaces $places): RedirectResponse
    {
        $this->assertSource($request, $server, $database, $copies);
        $from = (string) $request->validated('from');
        $from === TestCopies::NOW && $this->authorize('backup', $database);
        $moment = $from === TestCopies::MOMENT ? $request->moment() : null;
        $kept = $from === TestCopies::MOMENT ? $copies->kept($server, $database, $moment) : null;

        $on = $places->pick($request->user(), $database, $request->validated('on'), $kept === null ? null : [(int) $kept->major]);
        $copy = $copies->make($request->user(), $database, $on, $from, $request->hides(), $kept, $moment);

        return to_route('servers.databases.show', [$on, $copy])->with('success', "Making {$copy->name}" . ($on->is($server) ? '' : " on {$on->name}") . ", a test copy of {$database->name}.");
    }

    public function refresh(TestCopyRefreshRequest $request, Server $server, ManagedDatabase $database, TestCopies $copies): RedirectResponse
    {
        abort_unless($database->server_id === $server->id && $database->isTestCopy(), 404);
        $source = $database->testCopySource();
        $from = (string) $request->validated('from');
        $source === null || $this->authorize('restore', $source);
        $source !== null && $from === TestCopies::NOW && $this->authorize('backup', $source);
        $refused = $copies->refresh($request->user(), $database, $from, $request->stops(), $request->hides());

        return $refused === null ? back()->with('success', "Refreshing {$database->name} from {$source?->name}.") : back()->with('error', $refused);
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
