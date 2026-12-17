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
     * @param  list<array{id: string, name: string, type: string, shared: bool}>  $databases
     */
    public function __construct(
        public bool $read,
        public ?string $error = null,
        public int $files = 0,
        public int $bytes = 0,
        public array $sqlite = [],
        public array $services = [],
        public array $databases = [],
        public bool $away = false,
    ) {}

    public function keepsFiles(): bool
    {
        return $this->files > 0 || (!$this->read && !$this->away);
    }

    public function holdsData(): bool
    {
        return $this->keepsFiles() || $this->databases !== [];
    }

    /**
     * @return list<string>
     */
    public function unmanaged(): array
    {
        $managed = array_unique(array_column($this->databases, 'type'));

        return array_values(array_diff($this->services, $managed));
    }

    /**
     * @return array{read: bool, away: bool, error: string|null, files: int, bytes: int, sqlite: list<string>, services: list<string>, databases: list<array{id: string, name: string, type: string, shared: bool}>, unmanaged: list<string>, holds_data: bool}
     */
    public function toArray(): array
    {
        return [
            'read' => $this->read,
            'away' => $this->away,
            'error' => $this->error,
            'files' => $this->files,
            'bytes' => $this->bytes,
            'sqlite' => $this->sqlite,
            'services' => $this->services,
            'databases' => $this->databases,
            'unmanaged' => $this->unmanaged(),
            'holds_data' => $this->holdsData(),
        ];
    }
}
