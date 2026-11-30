<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications\Mail;

use Illuminate\Support\Facades\Vite;
use Throwable;

final class MailFonts
{
    public const DISPLAY = 'resources/fonts/BespokeSlab-Variable.woff2';

    public static function display(): ?string
    {
        try {
            $url = Vite::isRunningHot() ? null : Vite::asset(self::DISPLAY);
        } catch (Throwable) {
            return null;
        }

        return filled($url) ? $url : null;
    }
}
