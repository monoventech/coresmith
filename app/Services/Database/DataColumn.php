<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;

final readonly class DataColumn
{
    private const BINARY = ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'vector'];

    private const SHAPES = ['geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geometrycollection', 'geomcollection'];

    public function __construct(public string $name, public string $type, public ?int $key = null) {}

    public function binary(DatabaseType $type): bool
    {
        return $type === DatabaseType::Postgresql ? $this->type === 'bytea' : $this->is(self::BINARY);
    }

    public function shape(): bool
    {
        return $this->is(self::SHAPES);
    }

    public function writable(DatabaseType $type): bool
    {
        return !$this->binary($type) && ($type === DatabaseType::Postgresql || (!$this->shape() && !$this->is(['bit'])));
    }

    /**
     * @param  list<string>  $kinds
     */
    public function is(array $kinds): bool
    {
        return preg_match('/^[a-z]+/', strtolower($this->type), $word) === 1 && in_array($word[0], $kinds, true);
    }
}
