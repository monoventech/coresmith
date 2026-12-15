<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications\Mail\Rows;

use App\Models\Server;
use App\Notifications\Mail\Step;
use App\Services\Panel\Formats;
use App\Services\Panel\ServerPresenter;

final class ProvisioningSteps
{
    private const MARKER = '/^\[(\d{2}):(\d{2}):(\d{2})\] phase (\d+) of \d+, [^:]+: (started|done|failed)\b/m';

    /**
     * @return list<Step>
     */
    public static function of(Server $server, ?int $failed = null): array
    {
        return Step::upTo(
            array_column(ServerPresenter::PROVISIONING_PHASES, 'name'),
            $failed === null ? null : $failed - 1,
            self::times((string) $server->provisioning_log),
        );
    }

    /**
     * @return array<int, string>
     */
    private static function times(string $log): array
    {
        preg_match_all(self::MARKER, $log, $markers, PREG_SET_ORDER);

        $started = [];
        $times = [];

        foreach ($markers as [, $hours, $minutes, $seconds, $phase, $event]) {
            $index = (int) $phase - 1;
            $moment = (int) $hours * 3600 + (int) $minutes * 60 + (int) $seconds;

            if ($event === 'started') {
                $started[$index] = $moment;
            } elseif (isset($started[$index])) {
                $times[$index] = Formats::seconds(($moment - $started[$index] + 86400) % 86400);
            }
        }

        return $times;
    }
}
