<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Enums;

enum ServiceKind: string
{
    case Command = 'command';
    case Amp = 'amp';
    case ClaudeCode = 'claude-code';

    public function label(): string
    {
        return match ($this) {
            self::Command => 'Your own command',
            self::Amp => 'Amp runner',
            self::ClaudeCode => 'Claude Code',
        };
    }

    public function isAgent(): bool
    {
        return $this !== self::Command;
    }
}
