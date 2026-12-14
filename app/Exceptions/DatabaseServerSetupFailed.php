<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Support\Str;
use RuntimeException;

final class DatabaseServerSetupFailed extends RuntimeException
{
    public static function on(string $engine, SSHCommandFailedException $failure): self
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", mb_scrub($failure->output(), 'UTF-8'))), fn(string $line): bool => $line !== ''));
        $errors = array_values(array_filter($lines, fn(string $line): bool => preg_match('/\b(error|failed|fatal)\b|^E: /i', $line) === 1));
        $line = $errors === [] ? end($lines) : end($errors);

        if ($line === false) {
            return new self("Setting up {$engine} failed. Check the server is online, then try again.", previous: $failure);
        }

        $said = Str::limit(rtrim($line, '.'), 300);

        return new self("Setting up {$engine} failed: {$said}." . (str_ends_with(strtolower($said), 'try again') ? '' : ' Fix that on the server, then try again.'), previous: $failure);
    }
}
