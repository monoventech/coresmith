<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\TestCopies;

final readonly class HiddenColumn
{
    public const EMAIL = 'email';

    public const TEXT = 'text';

    public const EMPTY = 'empty';

    public const KINDS = [self::EMAIL, self::TEXT, self::EMPTY];

    public function __construct(public ?string $schema, public string $table, public string $column, public string $as) {}

    /**
     * @param  array<string, mixed>  $kept
     */
    public static function from(array $kept): self
    {
        $schema = $kept['schema'] ?? null;

        return new self(is_string($schema) && $schema !== '' ? $schema : null, (string) ($kept['table'] ?? ''), (string) ($kept['column'] ?? ''), in_array($kept['as'] ?? null, self::KINDS, true) ? (string) $kept['as'] : self::TEXT);
    }

    /**
     * @return array{schema: string|null, table: string, column: string, as: string}
     */
    public function toArray(): array
    {
        return ['schema' => $this->schema, 'table' => $this->table, 'column' => $this->column, 'as' => $this->as];
    }

    public function label(): string
    {
        return ($this->schema === null ? '' : "{$this->schema}.") . "{$this->table}.{$this->column}";
    }

    public function key(): string
    {
        return implode("\0", [$this->schema ?? '', $this->table, $this->column]);
    }
}
