<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Support\Str;
use RuntimeException;

final class ProcessDidNotStart extends RuntimeException
{
    public function __construct(
        public readonly string $unit,
        public readonly string $state,
        public readonly string $journal,
        public readonly string $advice,
        public readonly ?string $worker = null,
    ) {
        parent::__construct($this->describe($advice));
    }

    public function describe(string $advice): string
    {
        $process = Str::afterLast($this->unit, '-');

        $subject = $this->worker === null ? 'The ' . ($process === 'fpm' ? 'PHP' : $process) . ' process' : "The {$this->worker} worker";

        return "{$subject} didn't start ({$this->state}). {$advice}";
    }
}
