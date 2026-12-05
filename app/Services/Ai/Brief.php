<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

final readonly class Brief
{
    public string $inputHash;

    public int $inputTokens;

    /**
     * @param  array<int, string>  $lines
     * @param  array<string, mixed>  $context
     */
    public function __construct(public string $text, public array $lines = [], public array $context = [])
    {
        $this->inputHash = hash('sha256', $text);
        $this->inputTokens = (int) ceil(strlen($text) / 3.5);
    }
}
