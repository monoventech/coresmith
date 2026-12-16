<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Enums;

enum DatabaseAccess: string
{
    case Read = 'read';
    case Write = 'write';

    public function label(): string
    {
        return match ($this) {
            self::Read => 'Read only',
            self::Write => 'Read and write',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Read => 'For reports, dashboards and AI agents. It can look at every table and change nothing.',
            self::Write => "It can add, change and delete rows. It can't change the tables themselves.",
        };
    }

    public function tables(): string
    {
        return match ($this) {
            self::Read => 'SELECT',
            self::Write => 'SELECT, INSERT, UPDATE, DELETE',
        };
    }

    public function sequences(): string
    {
        return match ($this) {
            self::Read => 'SELECT',
            self::Write => 'SELECT, USAGE, UPDATE',
        };
    }
}
