<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks\JsPresets;

final class Elysia extends ServerPreset
{
    public function key(): string
    {
        return 'elysia';
    }

    public function label(): string
    {
        return 'Elysia';
    }

    public function package(): string
    {
        return 'elysia';
    }

    public function runtimes(): array
    {
        return ['bun'];
    }
}
