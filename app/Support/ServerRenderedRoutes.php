<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Http\Request;
use Tighten\Ziggy\Ziggy;

final class ServerRenderedRoutes
{
    /**
     * @return array<string, Closure(): array<string, mixed>>
     */
    public static function props(Request $request): array
    {
        if (!config('inertia.ssr.enabled') || $request->hasHeader('X-Inertia')) {
            return [];
        }

        return ['ziggy' => fn(): array => [...(new Ziggy)->toArray(), 'location' => $request->fullUrl()]];
    }
}
