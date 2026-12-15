<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\CheckIns;

use App\Events\FleetChanged;
use App\Models\CheckIn;
use App\Models\User;
use App\Notifications\CheckInCallingAgainNotification;
use App\Notifications\CheckInQuietNotification;
use App\Notifications\Preferences;
use App\Notifications\TeamNotifier;
use App\Services\Panel\Formats;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification as Notifications;
use Throwable;

final class CheckInWatch
{
    public const GAP_SECONDS = 180;

    public const LATE_MINUTES = [60 => 10, 1440 => 120, 10080 => 240];

    private const LAST_LOOK = 'check-ins:looked-at';

    private const SINCE = 'check-ins:watching-since';

    public function __construct(private readonly TeamNotifier $notifier) {}

    public function heard(CheckIn $checkIn): void
    {
        CheckIn::query()->whereKey($checkIn->getKey())->toBase()->update(['last_at' => now()]);

        if (CheckIn::query()->whereKey($checkIn->getKey())->whereNotNull('quiet_since')->toBase()->update(['quiet_since' => null]) === 1 && !$checkIn->paused) {
            $last = CarbonImmutable::instance($checkIn->last_at ?? now());

            $this->tell($checkIn, new CheckInCallingAgainNotification($checkIn, $last, Formats::downFor((int) $last->diffInSeconds(now()))));
        }
    }

    public function look(): int
    {
        $since = $this->watchingSince();
        $quiet = 0;

        CheckIn::query()->where('paused', false)->whereNotNull('last_at')->whereNull('quiet_since')->with('team')->chunkById(200, function ($checkIns) use ($since, &$quiet): void {
            foreach ($checkIns as $checkIn) {
                $from = $checkIn->last_at->max($since);

                if ($from->gt(now()->subMinutes($checkIn->quiet_after_minutes + (self::LATE_MINUTES[$checkIn->quiet_after_minutes] ?? 0)))) {
                    continue;
                }

                $marked = CheckIn::query()->whereKey($checkIn->getKey())->whereNull('quiet_since')->where('last_at', $checkIn->last_at)->toBase()->update(['quiet_since' => now()]);

                if ($marked === 1) {
                    $quiet++;
                    $this->tell($checkIn, new CheckInQuietNotification($checkIn, CarbonImmutable::instance($checkIn->last_at)));
                }
            }
        });

        return $quiet;
    }

    private function watchingSince(): CarbonImmutable
    {
        $now = CarbonImmutable::now();
        $last = Cache::get(self::LAST_LOOK);
        $since = Cache::get(self::SINCE);

        if (!is_numeric($last) || !is_numeric($since) || $now->getTimestamp() - (int) $last > self::GAP_SECONDS) {
            $since = $now->getTimestamp();
            Cache::forever(self::SINCE, $since);
        }

        Cache::forever(self::LAST_LOOK, $now->getTimestamp());

        return CarbonImmutable::createFromTimestamp((int) $since);
    }

    private function tell(CheckIn $checkIn, Notification $notification): void
    {
        FleetChanged::forCheckIn($checkIn);

        try {
            $creator = $checkIn->creator;

            if ($checkIn->only_creator && $creator instanceof User && $checkIn->team?->members()->whereKey($creator->getKey())->exists()) {
                if (Preferences::wants($creator, Preferences::SERVER_ALERTS)) {
                    Notifications::send($creator, $notification);
                }

                return;
            }

            $this->notifier->send($checkIn->team, Preferences::SERVER_ALERTS, $notification, about: $checkIn);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
