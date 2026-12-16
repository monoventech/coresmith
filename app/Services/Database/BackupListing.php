<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

final readonly class BackupListing
{
    /**
     * @param  list<Backup>  $backups
     */
    public function __construct(
        public array $backups,
        public ?string $serverError = null,
        public ?string $s3Error = null,
    ) {}

    /**
     * @param  array{backups: list<array{stamp: string, size: int, path: string|null, key: string|null}>, server_error: string|null, s3_error: string|null}  $stored
     */
    public static function fromArray(array $stored): self
    {
        return new self(array_map(Backup::fromArray(...), $stored['backups']), $stored['server_error'], $stored['s3_error']);
    }

    /**
     * @return array{backups: list<array{stamp: string, size: int, path: string|null, key: string|null}>, server_error: string|null, s3_error: string|null}
     */
    public function toArray(): array
    {
        return [
            'backups' => array_map(fn(Backup $backup): array => $backup->toArray(), $this->backups),
            'server_error' => $this->serverError,
            's3_error' => $this->s3Error,
        ];
    }
}
