<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Enums\PowerState;
use App\Jobs\RenewApplication;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Process\ProcessManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class AppSettings
{
    public const OLDER = 'older';

    public const RESTARTING = 'restarting';

    public const FAILED = 'failed';

    public const UNSURE = 'unsure';

    public const AWAY = 'away';

    private const STALLED_MINUTES = 15;

    private const BUILT_IN = ['VITE_', 'NEXT_PUBLIC_', 'REACT_APP_', 'GATSBY_', 'EXPO_PUBLIC_', 'VUE_APP_', 'INERTIA_SSR'];

    public function __construct(private EnvironmentFile $environment, private StackDefaults $defaults, private ProcessManager $processes) {}

    /**
     * @return list<string>
     */
    public function change(Application $application, ?string $next): array
    {
        $changed = $this->differences((string) $application->env_variables, (string) $next);
        $application->forceFill(['env_variables' => $next, ...($changed === [] ? [] : ['settings_error' => null])])->save();

        return $changed;
    }

    /**
     * @param  array<string, string>  $variables
     */
    public function give(Application $application, array $variables, bool $dead = false): void
    {
        $changed = $this->change($application, $this->defaults->fill((string) $application->env_variables, $variables));

        if ($dead && $changed !== [] && $application->current_release !== null) {
            $application->forceFill(['dead_settings' => array_values(array_unique([...(array) $application->dead_settings, ...$changed]))])->save();
        }
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function builtIn(array $names): array
    {
        return array_values(array_filter($names, fn(string $name): bool => Str::startsWith($name, self::BUILT_IN)));
    }

    public function running(Application $application): string
    {
        return $application->running_env === null
            ? (string) $application->env_variables
            : $this->with($application, $application->running_env, (array) $application->dead_settings);
    }

    /**
     * @param  list<string>|null  $names
     */
    public function wanted(Application $application, ?array $names): string
    {
        return $names === null ? (string) $application->env_variables : $this->with($application, $this->running($application), $names);
    }

    public function as(Application $application, string $variables): Application
    {
        $copy = clone $application;
        $copy->env_variables = $variables;
        $copy->syncOriginal();

        return $copy;
    }

    public function started(Application $application, string $with): void
    {
        DB::transaction(function () use ($application, $with): void {
            $now = Application::query()->lockForUpdate()->find($application->getKey());

            if ($now === null) {
                return;
            }

            $ran = $this->environment->parse($with);
            $current = $this->environment->parse((string) $now->env_variables);
            $dead = array_values(array_filter((array) $now->dead_settings, fn(string $name): bool => ($ran[$name] ?? null) !== ($current[$name] ?? null)));
            $now->forceFill(['running_env' => $with, 'settings_at' => now(), 'dead_settings' => $dead === [] ? null : $dead, 'settings_error' => null])->save();
        });

        $application->refresh();
    }

    public function doubt(Application $application, ?string $with = null): void
    {
        $now = $application->fresh();

        if ($now?->running_env !== null && ($with === null || !$this->same($with, $this->running($now)))) {
            $now->forceFill(['settings_at' => null])->save();
        }
    }

    public function unsure(Application $application): bool
    {
        return $application->running_env !== null && $application->settings_at === null;
    }

    public function same(string $one, string $other): bool
    {
        return $this->differences($one, $other) === [];
    }

    /**
     * @param  list<string>  $names
     */
    public function lacks(Application $application, array $names): ?bool
    {
        return $application->running_env === null ? null : array_intersect($names, $this->differences($application->running_env, (string) $application->env_variables)) !== [];
    }

    public function outdated(Application $application): bool
    {
        if ($application->running_env === null || $this->unsure($application)) {
            return $application->running_env !== null || (array) $application->dead_settings !== [];
        }

        $changed = $this->differences($application->running_env, (string) $application->env_variables);

        return count(self::builtIn($changed)) < count($changed);
    }

    public function runs(Application $application): bool
    {
        return $application->current_release !== null && $application->server_id !== null && $this->processes->processNames($application) !== [];
    }

    public static function idle(Application $application): bool
    {
        return in_array($application->power_state, [PowerState::Stopped, PowerState::Sleeping], true);
    }

    public static function away(Application $application): bool
    {
        return $application->server?->unreachable_since !== null;
    }

    public function restarts(Application $application): bool
    {
        return $this->runs($application) && !self::idle($application);
    }

    /**
     * @param  list<string>|null  $names
     */
    public function renew(Application $application, ?array $names = null, ?ManagedDatabase $left = null): bool
    {
        if ($application->current_release === null || $application->server_id === null) {
            return false;
        }

        $application->forceFill(['renewing_at' => now()])->save();
        RenewApplication::dispatch($application, $names, $left);

        return $this->restarts($application);
    }

    /**
     * @param  iterable<Application>  $applications
     * @param  list<string>|null  $names
     * @return Collection<int, Application>
     */
    public function renewEach(iterable $applications, ?array $names = null): Collection
    {
        return collect($applications)->filter(fn(Application $application): bool => $this->renew($application, $names))->values();
    }

    public function catchUp(Server $server): void
    {
        $behind = Application::query()->where('server_id', $server->getKey())->whereNotNull('dead_settings')->get()
            ->filter(fn(Application $application): bool => $this->runs($application) && !$this->renewing($application) && $this->outdated($application));

        $this->renewEach($behind, []);
    }

    public function waiting(Application $application): bool
    {
        return $this->restarts($application) && !self::away($application) && !$this->renewing($application) && $this->outdated($application);
    }

    /**
     * @return array{state: string, error: string|null, server?: string, follows?: bool}|null
     */
    public function state(Application $application): ?array
    {
        return match (true) {
            !$this->restarts($application) => null,
            $this->renewing($application) => ['state' => self::RESTARTING, 'error' => null],
            !$this->outdated($application) => null,
            self::away($application) => ['state' => self::AWAY, 'error' => null, 'server' => (string) $application->server->name, 'follows' => (array) $application->dead_settings !== []],
            $application->settings_error === null && $this->unsure($application) => ['state' => self::UNSURE, 'error' => null],
            default => ['state' => $application->settings_error === null ? self::OLDER : self::FAILED, 'error' => $application->settings_error],
        };
    }

    private function renewing(Application $application): bool
    {
        return $application->renewing_at?->gt(now()->subMinutes(self::STALLED_MINUTES)) === true;
    }

    /**
     * @param  list<string>  $names
     */
    private function with(Application $application, string $variables, array $names): string
    {
        return $this->defaults->fill($variables, array_intersect_key($this->environment->parse((string) $application->env_variables), array_flip($names)));
    }

    /**
     * @return list<string>
     */
    private function differences(string $one, string $other): array
    {
        [$before, $after] = [$this->environment->parse($one), $this->environment->parse($other)];

        return array_keys([...array_diff_assoc($after, $before), ...array_diff_key($before, $after)]);
    }
}
