<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

final class DatabaseUserTaken extends RuntimeException
{
    public function __construct(public readonly string $name)
    {
        parent::__construct("This server already has a database user called {$name}.");
    }
}
