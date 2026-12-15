<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CheckIn;
use App\Services\CheckIns\CheckInWatch;
use Illuminate\Http\Response;

final class CheckInCallController extends Controller
{
    public function __invoke(string $token, CheckInWatch $watch): Response
    {
        $checkIn = CheckIn::query()->where('token_hash', CheckIn::hash($token))->first();

        if (!$checkIn instanceof CheckIn) {
            return response("No check-in uses this link. Copy it again from Coresmith.\n", 404, ['Content-Type' => 'text/plain']);
        }

        $watch->heard($checkIn);

        return response("ok\n", 200, ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-store']);
    }
}
