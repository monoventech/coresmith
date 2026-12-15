<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Services;

use App\Events\FleetChanged;
use App\Models\Server;
use App\Models\Service;
use App\Notifications\Preferences;
use App\Notifications\ServiceKeepsStoppingNotification;
use App\Notifications\ServiceOutOfMemoryNotification;
use App\Notifications\ServiceRunningAgainNotification;
use App\Notifications\TeamNotifier;
use App\Services\SSH\SSHConnection;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Notification;
use Spatie\Activitylog\Models\Activity;
use Throwable;

final class ServiceTrouble
{
    public const RESTARTS = 5;

    public const WINDOW_SECONDS = 600;

    public const LAST_LINES = 12;

    private const DOWN = ['failed', 'inactive'];

    public function __construct(private readonly ServiceLogs $logs, private readonly TeamNotifier $notifier) {}

    public function judge(SSHConnection $connection, Service $service, string $was): void
    {
        if (!$service->wanted) {
            $this->clear($service);

            return;
        }

        $since = now()->getTimestamp() - self::WINDOW_SECONDS;
        $recent = count(array_filter((array) $service->restart_times, fn(mixed $time): bool => (int) $time > $since));
        $down = in_array($service->active_state, self::DOWN, true);

        if ($recent >= self::RESTARTS || ($down && in_array($was, self::DOWN, true))) {
            $this->begin($connection, $service);
        } elseif ($recent === 0 && $service->active_state === 'active') {
            $this->end($service);
        }
    }

    /**
     * @param  list<array{unit: string, at: CarbonImmutable, message: string}>  $kills
     */
    public function outOfMemory(Server $server, array $kills): void
    {
        $services = $server->services()->get()->keyBy(fn(Service $service): string => $service->unit());

        foreach ($kills as $kill) {
            $service = $services->get($kill['unit']);

            if (!$service instanceof Service) {
                continue;
            }

            $at = $kill['at']->toIso8601String();
            $killed = fn() => Activity::query()->forSubject($service)->where('description', 'service_oom_killed');

            if ($killed()->where('properties->at', $at)->exists()) {
                continue;
            }

            $firstToday = !$killed()->where('created_at', '>=', now()->subDay())->exists();

            activity()->performedOn($service)->withProperties(['at' => $at, 'limit_mb' => $service->memory_mb])->log('service_oom_killed');

            if ($firstToday) {
                $this->send($service, new ServiceOutOfMemoryNotification($service, $service->memory_mb, $kill['at']));
            }
        }
    }

    private function begin(SSHConnection $connection, Service $service): void
    {
        $now = now();

        if (Service::query()->whereKey($service->getKey())->whereNull('trouble_since')->update(['trouble_since' => $now]) !== 1) {
            return;
        }

        $service->forceFill(['trouble_since' => $now])->syncOriginalAttribute('trouble_since');
        $lines = rescue(fn(): array => $this->logs->last($connection, $service, self::LAST_LINES), [], false);

        activity()->performedOn($service)->log('service_keeps_stopping');
        $this->send($service, new ServiceKeepsStoppingNotification($service, $lines));
    }

    private function end(Service $service): void
    {
        $since = $service->trouble_since;

        if ($since !== null && $this->clear($service)) {
            activity()->performedOn($service)->log('service_running_again');
            $this->send($service, new ServiceRunningAgainNotification($service, CarbonImmutable::instance($since)));
        }
    }

    private function clear(Service $service): bool
    {
        $cleared = Service::query()->whereKey($service->getKey())->whereNotNull('trouble_since')->update(['trouble_since' => null]) === 1;

        $service->forceFill(['trouble_since' => null])->syncOriginalAttribute('trouble_since');

        return $cleared;
    }

    private function send(Service $service, Notification $notification): void
    {
        FleetChanged::forService($service);

        try {
            $this->notifier->send($service->team, Preferences::SERVER_ALERTS, $notification, about: $service);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
