<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Ability;
use App\Jobs\EndHistory;
use App\Jobs\GoBackInTime;
use App\Jobs\StartHistory;
use App\Models\DatabaseHistory;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\Backup;
use App\Services\Database\DatabaseCopies;
use App\Services\Database\DatabaseCreator;
use App\Services\Database\DeletedDatabases;
use App\Services\Database\History\DatabaseHistories;
use App\Services\Database\RestorePlaces;
use App\Services\Database\RestoreSources;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class DatabaseHistoryController extends Controller
{
    public function store(Server $server, ManagedDatabase $database, DatabaseHistories $histories): RedirectResponse
    {
        $this->assertKept($server, $database);
        $this->authorize('update', $server);
        $refusal = $histories->refusal($server);

        if ($refusal !== null) {
            return back()->with('error', $refusal);
        }

        $history = DatabaseHistory::of($server, $database->type);

        if ($history !== null && $history->state !== DatabaseHistory::FAILED) {
            return back();
        }

        $history = DatabaseHistory::query()->updateOrCreate(['server_id' => $server->getKey(), 'type' => $database->type], ['state' => DatabaseHistory::STARTING, 'error' => null]);
        StartHistory::dispatch($history);

        return back()->with('success', "Turning it on for {$server->name}'s {$history->engine()} databases.");
    }

    public function destroy(Server $server, ManagedDatabase $database): RedirectResponse
    {
        $this->assertKept($server, $database);
        $this->authorize('update', $server);
        $history = DatabaseHistory::of($server, $database->type);

        if ($history === null || $history->state === DatabaseHistory::STOPPING) {
            return back();
        }

        $needed = RestoreSources::history($history);

        if ($needed !== null) {
            return back()->with('error', $needed);
        }

        $history->forceFill(['state' => DatabaseHistory::STOPPING, 'error' => null])->save();
        EndHistory::dispatch($history);

        return back()->with('success', 'Turning it off. Coresmith deletes the copies from your bucket too.');
    }

    public function back(Request $request, Server $server, ManagedDatabase $database, DatabaseHistories $histories, DatabaseCreator $creator, RestorePlaces $places, DeletedDatabases $deleted): RedirectResponse
    {
        abort_if($server->trashed() || ($database->trashed() && !$deleted->mayBringBack($request->user(), $database)), 404);
        $this->assertKept($server, $database);
        $this->authorize('restore', $database);
        abort_unless($request->user()->hasTeamAbility($server->team, Ability::CreateDatabase), 403);
        abort_if($database->isTestCopy(), 404);

        $value = (string) $request->validate(['moment' => ['required', 'date_format:Y-m-d\TH:i,Y-m-d\TH:i:s']], ['moment.*' => 'Pick a day and a time.'])['moment'];
        $moment = CarbonImmutable::createFromFormat(strlen($value) === 16 ? '!Y-m-d\TH:i' : '!Y-m-d\TH:i:s', $value, 'UTC');

        if ($database->dropped_at !== null && $moment->gte($database->dropped_at)) {
            throw ValidationException::withMessages(['moment' => "{$database->name} was deleted at " . Backup::moment($database->dropped_at->format('YmdHis')) . ' UTC. Pick a moment before that.']);
        }
        $history = DatabaseHistory::of($server, $database->type);
        $copy = $history === null || $histories->refusal($server) !== null || $moment->lt($database->created_at) ? null : $histories->copyFor($history, $moment);

        if ($copy === null) {
            throw ValidationException::withMessages(['moment' => "Coresmith can't go back to that minute. Pick one it has kept."]);
        }

        $on = $places->pick($request->user(), $database, $request->validate(['on' => ['nullable', 'string']])['on'] ?? null, [(int) $copy->major]);
        $places->startOn($server, $on, $database->type, $on->is($server) ? null : (int) $copy->major);
        $by = (string) $request->user()->getKey();
        $stamp = $moment->setTimezone((string) config('app.timezone', 'UTC'))->format('YmdHis');

        $back = $creator->named($on, "{$database->name}_back", $database->type, fn(string $name): ManagedDatabase => ManagedDatabase::create([
            'server_id' => $on->getKey(),
            'team_id' => $server->team_id,
            'project_id' => $database->project_id,
            'type' => $database->type,
            'name' => $name,
            'db_user' => strlen($name) <= DatabaseCopies::USER_LENGTH ? $name : 'back_' . Str::lower(Str::random(12)),
            'host' => $database->host,
            'port' => $database->port,
            'privilege_level' => $database->privilege_level,
            'extensions' => $database->extensions,
            'status' => ManagedDatabase::CREATING,
            'restore' => ['state' => 'running', 'stamp' => $stamp, 'step' => 'queued', 'copy_of' => $database->name, 'of' => (string) $database->getKey(), 'back' => true, 'safety' => null, 'error' => null, 'by' => $by, 'started_at' => now()->toIso8601String(), 'finished_at' => null],
        ]));
        $creator->keepInSight($back, $request->user());

        activity()->performedOn($back)->causedBy($request->user())->withProperties(['of' => $database->name, 'at' => $stamp])->log('database_rebuilt');
        GoBackInTime::dispatch($back, (string) $copy->getKey(), $stamp, $by);

        return to_route('servers.databases.show', [$on, $back])->with('success', "Making {$back->name}" . ($on->is($server) ? '' : " on {$on->name}") . " as {$database->name} was at " . Backup::moment($stamp) . ' UTC.');
    }

    private function assertKept(Server $server, ManagedDatabase $database): void
    {
        abort_unless($database->server_id === $server->getKey() && $database->tunable(), 404);
    }
}
