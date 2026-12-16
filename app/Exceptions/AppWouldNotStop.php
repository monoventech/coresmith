<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Application;
use RuntimeException;
use Throwable;

final class AppWouldNotStop extends RuntimeException
{
    public static function because(Application $application, Throwable $e): self
    {
        return new self("Coresmith couldn't stop {$application->name}, so nothing changed. " . SSHCommandFailedException::reason($e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e)), 0, $e);
    }
}
