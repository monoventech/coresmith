<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\DatabaseType;
use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Services\Teams\TeamAccess;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

abstract class ApiController extends Controller
{
    private const PER_PAGE = 25;

    private const MOST_PER_PAGE = 100;

    protected function team(Request $request): Team
    {
        $team = $request->attributes->get('api_team');

        abort_unless($team instanceof Team, 403);

        return $team;
    }

    protected function seenServer(Request $request, Server $server): void
    {
        abort_unless($server->team_id === $this->team($request)->getKey() && app(TeamAccess::class)->canSeeServer($request->user(), $server), 404);
    }

    protected function seenDatabase(Request $request, ManagedDatabase $database): void
    {
        abort_unless($database->team_id === $this->team($request)->getKey() && $database->type !== DatabaseType::Sqlite && $database->server !== null && app(TeamAccess::class)->canSeeDatabase($request->user(), $database), 404);
    }

    protected function perPage(Request $request): int
    {
        $asked = $request->input('per_page');

        return is_numeric($asked) ? max(1, min((int) $asked, self::MOST_PER_PAGE)) : self::PER_PAGE;
    }

    /**
     * @return array{page: int, per_page: int, total: int}
     */
    protected function pages(LengthAwarePaginator $found): array
    {
        return ['page' => $found->currentPage(), 'per_page' => $found->perPage(), 'total' => $found->total()];
    }

    protected function seenApplication(Request $request, Application $application): void
    {
        abort_unless($application->team_id === $this->team($request)->getKey() && app(TeamAccess::class)->canSeeApplication($request->user(), $application), 404);
    }
}
