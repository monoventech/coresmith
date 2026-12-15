<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications\Mail;

final readonly class Bar
{
    /**
     * @param  list<Fill>  $segments
     * @param  list<string>  $text
     */
    public function __construct(
        public string $summary,
        public array $segments,
        public string $left,
        public ?string $right,
        public string $key,
        public array $text,
    ) {}
}
