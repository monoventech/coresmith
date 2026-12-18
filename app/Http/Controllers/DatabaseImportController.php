<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Database\ImportDatabaseRequest;
use App\Jobs\ImportDatabase;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\CoresmithDatabase;
use Illuminate\Http\RedirectResponse;

final class DatabaseImportController extends Controller
{
    public function __invoke(ImportDatabaseRequest $request, Server $server, ManagedDatabase $database, CoresmithDatabase $own): RedirectResponse
    {
        abort_unless($database->server_id === $server->id && $database->importsData() && !$database->isTestCopy() && !$own->holds($database), 404);

        $source = $request->source();
        $stamp = now()->format('YmdHis');
        $by = (string) $request->user()->getKey();

        $claimed = $database->newQuery()
            ->whereKey($database->getKey())
            ->where(fn($query) => $query->whereNull('restore')->orWhere('restore->state', '!=', 'running'))
            ->update(['restore' => json_encode([
                'state' => 'running',
                'stamp' => $stamp,
                'step' => 'queued',
                'import' => $source->host,
                'safety' => null,
                'error' => null,
                'by' => $by,
                'started_at' => now()->toIso8601String(),
                'finished_at' => null,
            ])]);

        if ($claimed === 0) {
            return back()->with('error', "Coresmith is still working on {$database->name}. Wait until that's done, then import.");
        }

        ImportDatabase::dispatch($database->fresh() ?? $database, (string) $request->validated('data_from'), $stamp, array_values(array_map(strval(...), (array) $request->validated('stop', []))), $by);

        return back()->with('success', "Copying the data from {$source->host}.");
    }
}
