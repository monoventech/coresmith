<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

final class AiProviderRefused extends RuntimeException
{
    private function __construct(string $reason, private readonly bool $keyRefused = false)
    {
        parent::__construct($reason);
    }

    public static function key(string $reason): self
    {
        return new self($reason, true);
    }

    public static function because(string $reason): self
    {
        return new self($reason);
    }

    public function reason(): string
    {
        return $this->getMessage();
    }

    public function isKeyRefused(): bool
    {
        return $this->keyRefused;
    }
}
