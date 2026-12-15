<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Enums;

enum ServiceAction: string
{
    case Start = 'start';
    case Stop = 'stop';
    case Restart = 'restart';
    case Apply = 'apply';

    public function verb(): string
    {
        return match ($this) {
            self::Start => 'start',
            self::Stop => 'stop',
            self::Restart => 'restart',
            self::Apply => 'change',
        };
    }
}
