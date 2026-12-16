<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

final readonly class SqlResult
{
    /**
     * @param  list<string>|null  $columns
     * @param  list<list<string|null>>  $rows
     */
    public function __construct(
        public ?array $columns = null,
        public array $rows = [],
        public bool $more = false,
        public ?string $verb = null,
        public ?int $affected = null,
        public ?float $ms = null,
    ) {}

    /**
     * @return list<array<string, string|null>>
     */
    public function named(): array
    {
        return array_map(fn(array $row): array => array_combine((array) $this->columns, $row), $this->rows);
    }
}
