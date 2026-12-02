<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\Server;
use App\Rules\DomainAvailable;
use App\Services\Address\DomainTwins;
use App\Services\SafeName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DomainTwinController extends Controller
{
    public function __invoke(Request $request, Server $server, DomainTwins $twins): JsonResponse
    {
        $this->authorize('view', $server);

        $domain = DomainAvailable::normalize($request->query('domain'));
        $near = (new Application)->forceFill(['server_id' => $server->getKey(), 'team_id' => $server->team_id]);

        return response()->json(['twin' => is_string($domain) && SafeName::isDomain($domain) ? $twins->available($near, $domain) : null]);
    }
}
