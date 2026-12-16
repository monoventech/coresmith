<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Enums;

enum RowTest: string
{
    case Is = 'is';
    case Not = 'not';
    case Has = 'has';
    case Starts = 'starts';
    case More = 'more';
    case Less = 'less';
    case Nothing = 'nothing';
    case Something = 'something';

    public function needsValue(): bool
    {
        return !in_array($this, [self::Nothing, self::Something], true);
    }
}
