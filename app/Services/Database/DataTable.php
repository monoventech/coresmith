<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

final readonly class DataTable
{
    /**
     * @param  list<DataColumn>  $columns
     */
    public function __construct(
        public ?string $schema,
        public string $name,
        public bool $view,
        public ?int $rows,
        public ?int $bytes,
        public array $columns,
        public bool $foreign = false,
    ) {}

    /**
     * @param  array<string, mixed>  $kept
     */
    public static function from(array $kept): self
    {
        return new self(
            is_string($kept['schema'] ?? null) ? $kept['schema'] : null,
            (string) $kept['name'],
            (bool) ($kept['view'] ?? false),
            is_numeric($kept['rows'] ?? null) ? (int) $kept['rows'] : null,
            is_numeric($kept['bytes'] ?? null) ? (int) $kept['bytes'] : null,
            array_map(fn(array $column): DataColumn => new DataColumn((string) $column[0], (string) $column[1], is_numeric($column[2] ?? null) ? (int) $column[2] : null), array_values((array) ($kept['columns'] ?? []))),
            (bool) ($kept['foreign'] ?? false),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema' => $this->schema,
            'name' => $this->name,
            'view' => $this->view,
            'rows' => $this->rows,
            'bytes' => $this->bytes,
            'columns' => array_map(fn(DataColumn $column): array => [$column->name, $column->type, $column->key], $this->columns),
            ...($this->foreign ? ['foreign' => true] : []),
        ];
    }

    public function called(?string $schema, string $name): bool
    {
        return $this->name === $name && $this->schema === $schema;
    }

    public function column(?string $name): ?DataColumn
    {
        return collect($this->columns)->firstWhere('name', $name);
    }

    /**
     * @return list<DataColumn>
     */
    public function key(): array
    {
        $key = array_values(array_filter($this->columns, fn(DataColumn $column): bool => $column->key !== null));
        usort($key, fn(DataColumn $a, DataColumn $b): int => $a->key <=> $b->key);

        return $key;
    }
}
