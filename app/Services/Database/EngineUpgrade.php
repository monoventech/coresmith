<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Models\DatabaseEngine;
use App\Models\User;
use App\Notifications\EngineUpgradeNotification;
use App\Notifications\Mail\Rows\EngineSteps;
use App\Notifications\Preferences;
use App\Notifications\TeamNotifier;

final readonly class EngineUpgrade
{
    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const KEEP_DAYS = 7;

    public function __construct(private DatabaseEngine $engine) {}

    public static function claim(DatabaseEngine $engine, int $from, int $to, bool $back, string $by): bool
    {
        $kept = array_intersect_key((array) $engine->upgrade, ['kept' => true, 'kept_until' => true]);

        return DatabaseEngine::query()
            ->whereKey($engine->getKey())
            ->whereNull('wanted')
            ->where(fn($query) => $query->whereNull('upgrade')->orWhere('upgrade->state', '!=', self::RUNNING)->orWhere('updated_at', '<', now()->subMinutes(DatabaseEngine::GIVES_UP_MINUTES)))
            ->update(['updated_at' => now(), 'upgrade' => json_encode(['kept' => null, 'kept_until' => null, ...$kept, 'state' => self::RUNNING, 'back' => $back, 'from' => $from, 'to' => $to, 'step' => 'queued', 'steps' => [], 'error' => null, 'by' => $by, 'started_at' => now()->toIso8601String(), 'finished_at' => null])]) === 1;
    }

    public function step(string $step): void
    {
        $now = (array) $this->engine->fresh()?->upgrade;

        $this->save([...$now, 'step' => $step, 'steps' => [...self::settled($now, EngineSteps::DONE), $step => EngineSteps::RUNNING]]);
    }

    public function end(string $step, string $state): void
    {
        $now = (array) $this->engine->fresh()?->upgrade;

        $this->save([...$now, 'steps' => [...(array) ($now['steps'] ?? []), $step => $state]]);
    }

    public function finish(?string $error, ?string $version = null): void
    {
        $now = (array) $this->engine->fresh()?->upgrade;
        $worked = $error === null;

        $this->save([
            ...$now,
            ...($worked ? ['kept' => $now['from'] ?? null, 'kept_until' => now()->addDays(self::KEEP_DAYS)->toIso8601String()] : []),
            'state' => $worked ? self::DONE : self::FAILED,
            'step' => null,
            'steps' => self::settled($now, $worked ? EngineSteps::DONE : EngineSteps::FAILED),
            'error' => $error,
            'finished_at' => now()->toIso8601String(),
        ], $version);

        $engine = $this->engine->refresh();
        $back = (bool) ($now['back'] ?? false);

        activity()->performedOn($engine->server)->causedBy(User::query()->find($now['by'] ?? null))->withProperties(['engine' => $engine->name(), 'type' => $engine->type->value, 'from' => $now['from'] ?? null, 'to' => $now['to'] ?? null])->log(match (true) {
            $worked => $back ? 'engine_went_back' : 'engine_upgraded',
            default => $back ? 'engine_return_failed' : 'engine_upgrade_failed',
        });

        rescue(fn() => app(TeamNotifier::class)->send($engine->server?->team, Preferences::SERVER_ALERTS, new EngineUpgradeNotification($engine, (array) $engine->upgrade), about: $engine->server), report: true);
    }

    public function caughtUp(string $version): void
    {
        $now = (array) $this->engine->upgrade;
        $began = isset($now['steps']['switching'], $now['started_at']) && now()->subDay()->lt((string) $now['started_at']);

        if (!$began || !in_array($now['state'] ?? null, [self::RUNNING, self::FAILED], true) || EngineUpgraders::major($this->engine->type, $version) !== ($now['to'] ?? 0)) {
            return;
        }

        $this->save([
            ...$now,
            'kept' => $now['from'] ?? null,
            'kept_until' => now()->addDays(self::KEEP_DAYS)->toIso8601String(),
            'state' => self::DONE,
            'step' => null,
            'steps' => self::settled($now, EngineSteps::DONE),
            'error' => null,
            'finished_at' => now()->toIso8601String(),
        ]);
    }

    public function forgot(): void
    {
        $this->save([...(array) $this->engine->fresh()?->upgrade, 'kept' => null, 'kept_until' => null]);
    }

    /**
     * @param  array<string, mixed>  $upgrade
     */
    private function save(array $upgrade, ?string $version = null): void
    {
        $this->engine->forceFill(['upgrade' => $upgrade, ...($version === null ? [] : ['version' => $version])])->save();
    }

    /**
     * @param  array<string, mixed>  $upgrade
     * @return array<string, string>
     */
    private static function settled(array $upgrade, string $as): array
    {
        return array_map(fn(string $state): string => $state === EngineSteps::RUNNING ? $as : $state, (array) ($upgrade['steps'] ?? []));
    }
}
