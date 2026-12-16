<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\RowTest;

final readonly class RowsAsked
{
    public function __construct(
        public int $page = 1,
        public ?string $sort = null,
        public bool $descending = false,
        public ?string $column = null,
        public ?RowTest $test = null,
        public string $value = '',
    ) {}

    public function filtered(): bool
    {
        return $this->column !== null && $this->test !== null;
    }
}
