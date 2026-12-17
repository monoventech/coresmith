<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseHealth;
use Illuminate\Http\JsonResponse;

final class DatabaseTablesController extends Controller
{
    public function __invoke(Server $server, ManagedDatabase $database, DatabaseHealth $health): JsonResponse
    {
        $this->authorize('view', $database);
        abort_unless($database->server_id === $server->getKey() && $database->importsData(), 404);
        $reading = $health->refresh($database);

        return response()->json(['empty' => isset($reading['error']) ? null : $reading['tables'] === []]);
    }
}
