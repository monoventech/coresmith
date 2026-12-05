<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

final class ModelLabels
{
    public static function for(string $model): string
    {
        if (preg_match('/^claude-([a-z]+)-(\d+)-(\d+)$/', $model, $parts) === 1) {
            return 'Claude ' . ucfirst($parts[1]) . " {$parts[2]}.{$parts[3]}";
        }

        return $model;
    }
}
