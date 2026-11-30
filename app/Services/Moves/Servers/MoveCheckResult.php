<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Moves\Servers;

final readonly class MoveCheckResult
{
    /**
     * @param  list<string>  $sqlite
     * @param  list<string>  $services
     * @param  list<string>  $databases
     */
    public function __construct(
        public bool $read,
        public ?string $error = null,
        public int $files = 0,
        public int $bytes = 0,
        public array $sqlite = [],
        public array $services = [],
        public array $databases = [],
    ) {}

    public function holdsData(): bool
    {
        return $this->files > 0 || $this->services !== [] || $this->databases !== [];
    }

    /**
     * @return array{read: bool, error: string|null, files: int, bytes: int, sqlite: list<string>, services: list<string>, databases: list<string>, holds_data: bool}
     */
    public function toArray(): array
    {
        return [
            'read' => $this->read,
            'error' => $this->error,
            'files' => $this->files,
            'bytes' => $this->bytes,
            'sqlite' => $this->sqlite,
            'services' => $this->services,
            'databases' => $this->databases,
            'holds_data' => $this->holdsData(),
        ];
    }
}
