<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Enums\PowerState;
use App\Jobs\RenewApplication;
use App\Models\Application;
use App\Services\Process\ProcessManager;
use App\Services\VaultEncryptor;
use Illuminate\Support\Str;

final readonly class AppSettings
{
    public const OLDER = 'older';

    public const RESTARTING = 'restarting';

    public const FAILED = 'failed';

    private const STALLED_MINUTES = 20;

    private const BUILT_IN = ['VITE_', 'NEXT_PUBLIC_', 'REACT_APP_', 'GATSBY_', 'EXPO_PUBLIC_', 'VUE_APP_'];

    public function __construct(private EnvironmentFile $environment, private ProcessManager $processes, private VaultEncryptor $vault) {}

    /**
     * @return list<string>
     */
    public function change(Application $application, ?string $next): array
    {
        $before = $this->environment->parse((string) $application->env_variables);
        $after = $this->environment->parse((string) $next);
        $changed = array_keys([...array_diff_assoc($after, $before), ...array_diff_key($before, $after)]);
        $runsWith = $application->settings_hash ?? ($application->current_release === null ? null : $this->fingerprint($application));
        $application->forceFill(['env_variables' => $next, ...($changed === [] ? [] : ['settings_hash' => $runsWith, 'settings_error' => null])])->save();

        return $changed;
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function builtIn(array $names): array
    {
        return array_values(array_filter($names, fn(string $name): bool => Str::startsWith($name, self::BUILT_IN)));
    }

    public function fingerprint(Application $application): string
    {
        $variables = $this->environment->parse((string) $application->env_variables);
        $variables = array_diff_key($variables, array_flip(self::builtIn(array_keys($variables))));
        ksort($variables, SORT_STRING);

        return $this->vault->fingerprint((string) json_encode($variables, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    public function runs(Application $application): bool
    {
        return $application->current_release !== null && $application->server_id !== null && $this->processes->processNames($application) !== [];
    }

    public static function idle(Application $application): bool
    {
        return in_array($application->power_state, [PowerState::Stopped, PowerState::Sleeping], true);
    }

    public function renew(Application $application, bool $fallBack = false): bool
    {
        if (!$this->runs($application)) {
            return false;
        }

        $application->forceFill(['renewing_at' => now()])->save();
        RenewApplication::dispatch($application, $fallBack);

        return true;
    }

    /**
     * @param  iterable<Application>  $applications
     * @return list<string>
     */
    public function renewEach(iterable $applications, bool $fallBack = false): array
    {
        $names = [];

        foreach ($applications as $application) {
            if ($this->renew($application, $fallBack)) {
                $names[] = (string) $application->name;
            }
        }

        return $names;
    }

    public function waiting(Application $application): bool
    {
        return $this->runs($application) && !$this->renewing($application) && $this->outdated($application);
    }

    /**
     * @return array{state: string, error: string|null}|null
     */
    public function state(Application $application): ?array
    {
        return match (true) {
            !$this->runs($application), self::idle($application) => null,
            $this->renewing($application) => ['state' => self::RESTARTING, 'error' => null],
            !$this->outdated($application) => null,
            default => ['state' => $application->settings_error === null ? self::OLDER : self::FAILED, 'error' => $application->settings_error],
        };
    }

    private function renewing(Application $application): bool
    {
        return $application->renewing_at?->gt(now()->subMinutes(self::STALLED_MINUTES)) === true;
    }

    private function outdated(Application $application): bool
    {
        return $application->settings_hash !== null && $application->settings_hash !== $this->fingerprint($application);
    }
}
