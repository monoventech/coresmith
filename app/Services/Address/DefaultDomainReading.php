<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Address;

final readonly class DefaultDomainReading
{
    public const RECORDS = 'records';

    public const TUNNEL = 'tunnel';

    public const DOOR = 'door';

    public const WILDCARD = 'wildcard';

    public const PROXY = 'proxy';

    /**
     * @param  list<string>  $lines
     * @param  list<array{type: string, name: string, value: string, note: string|null}>  $records
     * @param  list<string>  $wildcard
     */
    public function __construct(
        public bool $usable,
        public ?string $via,
        public array $lines,
        public array $records = [],
        public array $wildcard = [],
    ) {}

    public function managed(): bool
    {
        return in_array($this->via, [self::RECORDS, self::TUNNEL, self::DOOR], true);
    }

    /**
     * @return array{usable: bool, via: string|null, lines: list<string>, records: list<array{type: string, name: string, value: string, note: string|null}>}
     */
    public function toArray(): array
    {
        return ['usable' => $this->usable, 'via' => $this->via, 'lines' => $this->lines, 'records' => $this->records];
    }
}
