<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Database\SaveQueryRequest;
use App\Models\ManagedDatabase;
use App\Models\SavedQuery;
use App\Models\Server;
use App\Services\Database\DataPresenter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class SavedQueriesController extends Controller
{
    public function __construct(private readonly DataPresenter $presenter) {}

    public function store(SaveQueryRequest $request, Server $server, ManagedDatabase $database): JsonResponse
    {
        $this->allow($server, $database);
        $name = $request->string('name')->squish()->value();
        $names = $database->savedQueries()->pluck('name');

        if ($names->count() >= SavedQuery::MOST) {
            throw ValidationException::withMessages(['name' => "{$database->name} has " . SavedQuery::MOST . ' saved queries, which is the most it can have. Delete one first.']);
        }

        try {
            $saved = $names->contains(fn(string $taken): bool => mb_strtolower($taken) === mb_strtolower($name)) ? null : $database->savedQueries()->create(['name' => $name, 'sql' => $request->sql()]);
        } catch (UniqueConstraintViolationException) {
            $saved = null;
        }

        return $saved === null
            ? throw ValidationException::withMessages(['name' => "There's already a query called {$name}. Pick another name."])
            : $this->done($request, $database, $saved, 'saved_query_added');
    }

    public function update(SaveQueryRequest $request, Server $server, ManagedDatabase $database, SavedQuery $savedQuery): JsonResponse
    {
        $this->allow($server, $database, $savedQuery);
        $savedQuery->forceFill(['sql' => $request->sql()])->save();

        return $this->done($request, $database, $savedQuery, 'saved_query_changed');
    }

    public function destroy(Request $request, Server $server, ManagedDatabase $database, SavedQuery $savedQuery): JsonResponse
    {
        $this->allow($server, $database, $savedQuery);
        $savedQuery->delete();

        return $this->done($request, $database, $savedQuery, 'saved_query_deleted');
    }

    private function allow(Server $server, ManagedDatabase $database, ?SavedQuery $saved = null): void
    {
        $this->authorize('viewCredentials', $database);
        abort_unless($database->server_id === $server->id && $this->presenter->offers($database) && ($saved === null || $saved->database_id === $database->id), 404);
    }

    private function done(Request $request, ManagedDatabase $database, SavedQuery $saved, string $did): JsonResponse
    {
        activity()->performedOn($database)->causedBy($request->user())->withProperties(['query' => $saved->name])->log($did);

        return response()->json(['id' => $saved->id, 'saved' => $this->presenter->saved($database)]);
    }
}
