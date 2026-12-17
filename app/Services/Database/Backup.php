<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use Carbon\CarbonImmutable;

final readonly class Backup
{
    public function __construct(
        public string $stamp,
        public CarbonImmutable $at,
        public int $size,
        public ?string $path = null,
        public ?string $key = null,
    ) {}

    /**
     * @param  array{stamp: string, size: int, path: string|null, key: string|null}  $stored
     */
    public static function fromArray(array $stored): self
    {
        return new self($stored['stamp'], self::at($stored['stamp']), $stored['size'], path: $stored['path'], key: $stored['key']);
    }

    /**
     * @return array{stamp: string, size: int, path: string|null, key: string|null}
     */
    public function toArray(): array
    {
        return ['stamp' => $this->stamp, 'size' => $this->size, 'path' => $this->path, 'key' => $this->key];
    }

    public static function moment(string $stamp): string
    {
        $at = self::at($stamp)->utc();

        return $at->format($at->second === 0 ? 'M j, H:i' : 'M j, H:i:s');
    }

    public static function at(string $stamp): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('YmdHis', $stamp, (string) config('app.timezone', 'UTC')) ?: CarbonImmutable::now();
    }

    public function onServer(): bool
    {
        return $this->path !== null;
    }

    public function inS3(): bool
    {
        return $this->key !== null;
    }
}
