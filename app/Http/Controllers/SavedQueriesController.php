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
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

final class SavedQueriesController extends Controller
{
    public function __construct(private readonly DataPresenter $presenter) {}

    public function index(Server $server, ManagedDatabase $database): JsonResponse
    {
        $this->allow($server, $database);

        return response()->json(['saved' => $this->presenter->saved($database)]);
    }

    public function store(SaveQueryRequest $request, Server $server, ManagedDatabase $database): JsonResponse
    {
        $this->allow($server, $database);
        $name = $request->string('name')->squish()->value();

        $saved = $this->alone($database, function () use ($request, $database, $name): SavedQuery {
            $names = $database->savedQueries()->pluck('name')->all();

            if (count($names) >= SavedQuery::MOST) {
                throw ValidationException::withMessages(['name' => "{$database->name} has " . SavedQuery::MOST . ' saved queries, which is the most it can have. Delete one first.']);
            }

            if (!SavedQuery::namedApart([...$names, $name])) {
                throw ValidationException::withMessages(['name' => "There's already a query called {$name}. Pick another name."]);
            }

            return $database->savedQueries()->create(['name' => $name, 'sql' => $request->sql()]);
        });

        return $this->done($request, $database, $saved, 'saved_query_added');
    }

    public function update(SaveQueryRequest $request, Server $server, ManagedDatabase $database, SavedQuery $savedQuery): JsonResponse
    {
        $this->allow($server, $database, $savedQuery);

        $changed = $this->alone($database, function () use ($request, $savedQuery): bool {
            $same = $savedQuery->refresh()->sql === $request->sql('before');
            $same && $savedQuery->forceFill(['sql' => $request->sql()])->save();

            return $same;
        });

        return $changed
            ? $this->done($request, $database, $savedQuery, 'saved_query_changed')
            : response()->json(['message' => "Someone else changed {$savedQuery->name} after you opened it. Save your changes again to replace theirs, or save yours as new.", 'saved' => $this->presenter->saved($database)], 409);
    }

    public function destroy(Request $request, Server $server, ManagedDatabase $database, SavedQuery $savedQuery): JsonResponse
    {
        $this->allow($server, $database, $savedQuery);
        $savedQuery->delete();

        return $this->done($request, $database, $savedQuery, 'saved_query_deleted');
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function alone(ManagedDatabase $database, Closure $work): mixed
    {
        return Cache::lock("saved-queries:{$database->getKey()}", 10)->block(5, $work);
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
