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
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Notification;
use Spatie\Activitylog\Models\Activity;
use Throwable;

final class ServiceTrouble
{
    public const RESTARTS = 5;

    public const WINDOW_SECONDS = 600;

    public function __construct(private readonly TeamNotifier $notifier) {}

    public function judge(Service $service, bool $wasDown): void
    {
        if (!$service->wanted) {
            $this->clear($service, 'trouble_since');
            $this->clear($service, 'alerted_at');

            return;
        }

        $since = now()->getTimestamp() - self::WINDOW_SECONDS;
        $recent = count(array_filter((array) $service->restart_times, fn(mixed $time): bool => (int) $time > $since));

        if ($recent >= self::RESTARTS || ($wasDown && $service->isDown())) {
            $this->begin($service, $recent);
        } elseif ($recent === 0 && $service->active_state === 'active') {
            $this->end($service, $service->started_at?->lte(now()->subSeconds(self::WINDOW_SECONDS)) === true);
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

    private function begin(Service $service, int $restarts): void
    {
        $now = now();

        if (Service::query()->whereKey($service->getKey())->whereNull('trouble_since')->update(['trouble_since' => $now]) !== 1) {
            return;
        }

        $first = Service::query()->whereKey($service->getKey())->whereNull('alerted_at')->update(['alerted_at' => $now]) === 1;

        $service->forceFill(['trouble_since' => $now, ...($first ? ['alerted_at' => $now] : [])])->syncOriginal();
        activity()->performedOn($service)->log($service->isDown() ? 'service_not_running' : 'service_keeps_stopping');

        if ($first) {
            $this->send($service, new ServiceKeepsStoppingNotification($service, $service->isDown(), $restarts));
        } else {
            FleetChanged::forService($service);
        }
    }

    private function end(Service $service, bool $stayedUp): void
    {
        $alerted = $service->alerted_at;

        if ($service->trouble_since !== null && $this->clear($service, 'trouble_since')) {
            FleetChanged::forService($service);
        }

        if ($alerted !== null && $stayedUp && $this->clear($service, 'alerted_at')) {
            activity()->performedOn($service)->log('service_running_again');
            $this->send($service, new ServiceRunningAgainNotification($service, CarbonImmutable::instance($alerted), CarbonImmutable::instance($service->started_at ?? now())));
        }
    }

    private function clear(Service $service, string $column): bool
    {
        $cleared = Service::query()->whereKey($service->getKey())->whereNotNull($column)->update([$column => null]) === 1;

        $service->forceFill([$column => null])->syncOriginalAttribute($column);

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
