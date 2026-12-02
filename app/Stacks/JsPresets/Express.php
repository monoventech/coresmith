<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks\JsPresets;

use App\Services\Runtime\RepositoryFacts;

final class Express extends ServerPreset
{
    public function key(): string
    {
        return 'express';
    }

    public function label(): string
    {
        return 'Express';
    }

    public function package(): string
    {
        return 'express';
    }

    public function claims(RepositoryFacts $facts, string $build): bool
    {
        return parent::claims($facts, $build) && $facts->dependency('@nestjs/core') === null;
    }
}
