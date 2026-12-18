<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\DatabaseType;
use App\Http\Requests\Database\EngineVersionRequest;
use App\Jobs\ChangeEngineVersion;
use App\Models\DatabaseEngine;
use App\Models\DatabaseReplica;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\EngineUpgrade;
use App\Services\Database\EngineUpgraders;
use Illuminate\Http\RedirectResponse;

final class EngineVersionController extends Controller
{
    public function update(EngineVersionRequest $request, Server $server, ManagedDatabase $database): RedirectResponse
    {
        $engine = DatabaseEngine::of($server, $database->type);

        return $this->change($request, $server, $engine, (int) EngineUpgraders::major($engine->type, $engine->version), (int) $request->validated('to'), false);
    }

    public function back(EngineVersionRequest $request, Server $server, ManagedDatabase $database): RedirectResponse
    {
        $engine = DatabaseEngine::of($server, $database->type);
        $kept = ((array) $engine->upgrade)['kept'] ?? null;
        abort_unless(is_int($kept), 404);

        return $this->change($request, $server, $engine, (int) EngineUpgraders::major($engine->type, $engine->version), $kept, true);
    }

    private function change(EngineVersionRequest $request, Server $server, DatabaseEngine $engine, int $from, int $to, bool $back): RedirectResponse
    {
        $replica = DatabaseReplica::of($server, $engine->type);
        $version = app(EngineUpgraders::class)->for($engine->type)->label($to);

        if ($replica !== null && $engine->type === DatabaseType::Mysql) {
            return back()->with('error', "Remove the replica on {$replica->replicaServer?->name} first, since it would stay on the version it runs. Add it again once {$engine->name()} runs {$version}.");
        }

        if ($replica !== null && !in_array($replica->state, [DatabaseReplica::FOLLOWING, DatabaseReplica::FAILED], true)) {
            return back()->with('error', "The replica on {$replica->replicaServer?->name} isn't following {$server->name} yet. Change the version once it is, or remove the replica first.");
        }

        if ($this->busy($server, $engine) || !EngineUpgrade::claim($engine, $from, $to, $back, (string) $request->user()->getKey())) {
            return back()->with('error', "{$engine->name()} on {$server->name} is busy with something else. Try again once it's done.");
        }

        ChangeEngineVersion::dispatch($engine->refresh(), $from, $to, $back, $request->stops());

        return back()->with('success', $back ? "Going back to {$engine->name()} {$version}." : "Upgrading {$engine->name()} to {$version}.");
    }

    private function busy(Server $server, DatabaseEngine $engine): bool
    {
        return $engine->changing() || ManagedDatabase::query()->where('server_id', $server->getKey())->where('type', $engine->type)->get()->contains(fn(ManagedDatabase $database): bool => $database->restoring());
    }
}
