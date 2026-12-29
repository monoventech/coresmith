<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use App\Enums\ApplicationType;
use App\Enums\PowerState;
use App\Jobs\SyncApplicationAddresses;
use App\Jobs\SyncApplicationProcesses;
use App\Jobs\SyncApplicationRoute;
use App\Jobs\WakeApplication;
use App\Models\Application;
use App\Models\User;
use App\Notifications\ApplicationToggledNotification;
use App\Notifications\Preferences;
use App\Notifications\TeamNotifier;
use App\Services\AutoDeploy\AutoDeployStatus;
use App\Services\Deployment\EnvironmentFile;
use App\Services\Deployment\ReleasePaths;
use App\Services\Process\ProcessManager;
use App\Services\Runtime\Stack;
use App\Services\Server\PortAllocator;
use App\Stacks\EncoreWorkers;
use App\Stacks\Go;
use App\Stacks\GoFrameworks;
use App\Stacks\GoTooling;
use App\Stacks\Python;
use App\Stacks\PythonTooling;
use App\Stacks\RustFrameworks;
use App\Stacks\RustTooling;
use InvalidArgumentException;
use Spatie\Activitylog\Models\Activity;

final class SmartToggles
{
    public const MAINTENANCE = 'maintenance_mode';

    public const SLEEP = 'sleep_when_idle';

    public const IDLE_MINUTES = 30;

    public const QUEUE = 'queue_worker';

    public const SCHEDULER = 'scheduler';

    public const SIDEKIQ = 'sidekiq';

    public const SOLID_QUEUE = 'solid_queue';

    public const CELERY = 'celery_worker';

    public const CELERY_BEAT = 'celery_beat';

    public const AUTO_DEPLOY = 'auto_deploy';

    public const REVERB = 'reverb';

    public const INERTIA_SSR = 'inertia_ssr';

    public const SSR_COMMAND = 'php artisan inertia:start-ssr';

    public const SSR_BUNDLE = 'bootstrap/ssr/app.js';

    public const SSR_NO_INERTIA = 'composer.json and package.json no longer include Inertia, so it does not start';

    public const SSR_NO_SCRIPT = 'package.json no longer has a build:ssr script, so it does not start';

    public const START_WINDOW_SECONDS = 180;

    private const LOG_CHARACTERS = 8000;

    public const CHANGED = 'toggle_changed';

    public const STARTED = 'toggle_started';

    public const START_FAILED = 'toggle_start_failed';

    public const SCHEDULE_COMMAND = 'php artisan schedule:run';

    public const QUEUE_COMMAND = 'php artisan queue:work --sleep=3 --tries=3 --max-time=3600';

    public const HORIZON_COMMAND = 'php artisan horizon';

    public const SIDEKIQ_COMMAND = 'bundle exec sidekiq';

    public const SOLID_QUEUE_COMMAND = 'bin/jobs';

    private const WORKERS = [
        self::QUEUE => ['queue', self::QUEUE_COMMAND],
        self::SIDEKIQ => ['sidekiq', self::SIDEKIQ_COMMAND],
        self::SOLID_QUEUE => ['jobs', self::SOLID_QUEUE_COMMAND],
        self::CELERY => ['celery', ''],
        self::CELERY_BEAT => ['beat', ''],
    ];

    private const GEMS = [
        self::SIDEKIQ => 'sidekiq',
        self::SOLID_QUEUE => 'solid_queue',
    ];

    /**
     * @return list<string>
     */
    public function available(Application $application): array
    {
        $framework = strtolower((string) $application->framework);
        $rails = $application->type === ApplicationType::Ruby && $framework === 'rails';
        $laravel = $framework === 'laravel' || $this->laravelRust($application) || $this->laravelGo($application);

        return array_values(array_filter([
            ($framework === 'laravel' || $this->bundledSsr($application)) && ($this->ssrDetected($application) || ($this->ssrOn($application) && !$this->dropped($application, 'inertia'))) ? self::INERTIA_SSR : null,
            $laravel || $this->loco($application) ? self::QUEUE : null,
            $laravel ? self::SCHEDULER : null,
            $framework === 'laravel' && (($this->packages($application)['reverb'] ?? false) === true || (app(Reverb::class)->on($application) && !$this->dropped($application, 'reverb'))) ? self::REVERB : null,
            $rails && $this->offers($application, self::SIDEKIQ) ? self::SIDEKIQ : null,
            $rails && $this->offers($application, self::SOLID_QUEUE) ? self::SOLID_QUEUE : null,
            $this->offersCelery($application, self::CELERY) ? self::CELERY : null,
            $this->offersCelery($application, self::CELERY_BEAT) ? self::CELERY_BEAT : null,
            self::canSleep($application) ? self::SLEEP : null,
            self::MAINTENANCE,
            filled($application->repository_url) ? self::AUTO_DEPLOY : null,
        ]));
    }

    public function process(string $key): ?string
    {
        return match ($key) {
            self::INERTIA_SSR => 'ssr',
            self::REVERB => 'reverb',
            default => self::WORKERS[$key][0] ?? null,
        };
    }

    public function failedWorker(Application $application, string $unit): ?string
    {
        $processes = app(ProcessManager::class);

        if ($processes->serves($application, $unit)) {
            return null;
        }

        $process = $processes->process($application, $unit);

        foreach ([...array_keys(self::WORKERS), self::REVERB, self::INERTIA_SSR] as $key) {
            if ($this->process($key) === $process) {
                return $this->label($key);
            }
        }

        return EncoreWorkers::named($application, $process) ?? ucfirst($process);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function describe(Application $application): array
    {
        $slug = $application->slug;
        $stopped = $application->power_state === PowerState::Stopped;

        return array_map(fn(string $key): array => [...match ($key) {
            self::QUEUE => [
                'key' => $key,
                'label' => 'Queue worker',
                'description' => match (true) {
                    $this->laravelRust($application), $this->laravelGo($application), $this->loco($application) => $this->queueCommand($application),
                    $this->horizon($application) => 'Detected: laravel/horizon',
                    $this->horizonInstalled($application) => 'php artisan queue:work · Horizon runs once QUEUE_CONNECTION is redis',
                    default => 'php artisan queue:work',
                },
                'busy_on' => $this->horizon($application) ? 'Starting Horizon…' : 'Starting the worker…',
                'busy_off' => 'Stopping the unit and removing it…',
                'on' => $this->isOn($application, $key),
                'disabled' => false,
            ],
            self::SCHEDULER => [
                'key' => $key,
                'label' => 'Scheduler',
                'description' => ($this->laravelRust($application) || $this->laravelGo($application) ? $this->scheduleCommand($application) : 'artisan schedule:run') . ' ' . $this->schedulerPhrase($application) . ' · cron',
                'busy_on' => 'Adding the scheduler to the cron file…',
                'busy_off' => 'Taking the scheduler out of the cron file…',
                'on' => $this->isOn($application, $key),
                'disabled' => false,
            ],
            self::SIDEKIQ => [
                'key' => $key,
                'label' => 'Sidekiq',
                'description' => 'bundle exec sidekiq',
                'busy_on' => 'Starting Sidekiq…',
                'busy_off' => 'Stopping the unit and removing it…',
                'on' => $this->isOn($application, $key),
                'disabled' => false,
            ],
            self::SOLID_QUEUE => [
                'key' => $key,
                'label' => 'Solid Queue',
                'description' => 'bin/jobs',
                'busy_on' => 'Starting Solid Queue…',
                'busy_off' => 'Stopping the unit and removing it…',
                'on' => $this->isOn($application, $key),
                'disabled' => false,
            ],
            self::CELERY, self::CELERY_BEAT => [
                'key' => $key,
                'label' => $this->label($key),
                'description' => 'celery -A ' . ($this->celeryApp($application) ?? '…') . ($key === self::CELERY ? ' worker' : ' beat'),
                'busy_on' => $key === self::CELERY ? 'Starting the Celery worker…' : 'Starting Celery beat…',
                'busy_off' => 'Stopping the unit and removing it…',
                'on' => $this->isOn($application, $key),
                'disabled' => false,
            ],
            self::INERTIA_SSR => [
                'key' => $key,
                'label' => 'Inertia SSR',
                'description' => $this->ssrDescription($application),
                'busy_on' => 'Saving, it starts with the next deploy…',
                'busy_off' => 'Stopping the unit and keeping its port…',
                'on' => $this->isOn($application, $key),
                'disabled' => false,
            ],
            self::REVERB => [
                'key' => $key,
                'label' => 'Reverb websockets',
                'description' => $this->reverbDescription($application),
                'busy_on' => 'Saving, it starts with the next deploy…',
                'busy_off' => 'Stopping the unit and removing the route…',
                'on' => $this->isOn($application, $key),
                'disabled' => !$this->isOn($application, $key) && app(Reverb::class)->problem($application) !== null,
            ],
            self::SLEEP => [
                'key' => $key,
                'label' => 'Sleep when idle',
                'description' => 'Stops the app and its workers after ' . self::IDLE_MINUTES . ' minutes without a visit. The next visit starts it again, and visitors see a starting page for about a minute.',
                'busy_on' => 'Turning on sleep when idle…',
                'busy_off' => 'Keeping the app awake…',
                'on' => $this->isOn($application, $key),
                'disabled' => false,
            ],
            self::AUTO_DEPLOY => [
                'key' => $key,
                'label' => 'Auto deploy',
                'description' => app(AutoDeployStatus::class)->describe($application),
                'busy_on' => 'Turning on auto deploy…',
                'busy_off' => 'Turning off auto deploy…',
                'on' => $this->isOn($application, $key),
                'disabled' => false,
            ],
            default => [
                'key' => $key,
                'label' => 'Maintenance page',
                'description' => $stopped ? 'The app is stopped, so visitors already see one.' : 'Visitors see a holding page, and the app keeps running',
                'busy_on' => 'Putting up the maintenance page…',
                'busy_off' => 'Routing traffic back to the app…',
                'on' => $this->isOn($application, $key),
                'disabled' => $stopped,
            ],
        }, ...$this->outcome($application, $key)], $this->available($application));
    }

    public function isOn(Application $application, string $key): bool
    {
        return match ($key) {
            self::MAINTENANCE => (bool) (((array) $application->toggles)[self::MAINTENANCE] ?? false),
            self::QUEUE, self::SIDEKIQ, self::SOLID_QUEUE, self::CELERY, self::CELERY_BEAT => $this->hasProcess($application, self::WORKERS[$key][0]),
            self::SCHEDULER => app(CronJobs::class)->hasScheduler($application),
            self::AUTO_DEPLOY => (bool) $application->quick_deploy,
            self::SLEEP => (int) $application->idle_timeout_minutes > 0,
            self::REVERB => app(Reverb::class)->on($application),
            self::INERTIA_SSR => $this->ssrOn($application),
            default => false,
        };
    }

    public function label(string $key): string
    {
        return match ($key) {
            self::QUEUE => 'Queue worker',
            self::SCHEDULER => 'Scheduler',
            self::SIDEKIQ => 'Sidekiq',
            self::SOLID_QUEUE => 'Solid Queue',
            self::CELERY => 'Celery worker',
            self::CELERY_BEAT => 'Celery beat',
            self::AUTO_DEPLOY => 'Auto deploy',
            self::SLEEP => 'Sleep when idle',
            self::REVERB => 'Reverb websockets',
            self::INERTIA_SSR => 'Inertia SSR',
            default => 'Maintenance page',
        };
    }

    /**
     * @return array<string, bool>
     */
    public function packages(Application $application): array
    {
        return array_filter((array) (((array) $application->stack)['packages'] ?? []), 'is_bool');
    }

    public function queueCommand(Application $application): string
    {
        return match (true) {
            $this->laravelRust($application) => $application->main_package . ' queue:work',
            $this->laravelGo($application) => $this->goBinary($application) . ' queue:work',
            $this->loco($application) => $application->main_package . ' start --worker --environment production',
            $this->horizon($application) => self::HORIZON_COMMAND,
            default => self::QUEUE_COMMAND,
        };
    }

    public function interruptCommand(Application $application): ?string
    {
        return match (true) {
            $this->laravelRust($application) => $application->main_package . ' schedule:interrupt',
            $this->laravelGo($application) => $this->goBinary($application) . ' schedule:interrupt',
            $application->type === ApplicationType::Php && strtolower((string) $application->framework) === 'laravel' => 'php artisan schedule:interrupt',
            default => null,
        };
    }

    public function scheduleCommand(Application $application): string
    {
        return match (true) {
            $this->laravelRust($application) => $application->main_package . ' schedule:run',
            $this->laravelGo($application) => $this->goBinary($application) . ' schedule:run',
            default => self::SCHEDULE_COMMAND,
        };
    }

    private function laravelRust(Application $application): bool
    {
        return $this->rustBinary($application, 'laravel-rust');
    }

    private function laravelGo(Application $application): bool
    {
        return $application->type === ApplicationType::Go && $application->framework === GoFrameworks::LARAVEL && $this->goBinary($application) !== null;
    }

    private function goBinary(Application $application): ?string
    {
        $tooling = ((array) $application->stack)['language_tooling'] ?? null;

        return GoTooling::fromArray(is_array($tooling) ? $tooling : null)?->webBinary();
    }

    private function loco(Application $application): bool
    {
        return $this->rustBinary($application, 'loco');
    }

    private function rustBinary(Application $application, string $framework): bool
    {
        return $application->type === ApplicationType::Rust && $application->framework === $framework && preg_match(RustTooling::NAME, (string) $application->main_package) === 1;
    }

    public function syncQueue(Application $application): bool
    {
        $queue = collect((array) $application->processes)->first(fn(mixed $process): bool => is_array($process) && ($process['name'] ?? null) === 'queue');

        if ($queue === null || ($queue['command'] ?? null) === $this->queueCommand($application)) {
            return false;
        }

        $this->replaceProcess($application, 'queue', ['name' => 'queue', 'command' => $this->queueCommand($application)]);

        return true;
    }

    /**
     * @return list<string>
     */
    public function syncDeployTimeProcesses(Application $application): array
    {
        $dropped = [];
        $this->syncQueue($application);

        $reverb = app(Reverb::class);
        $wanted = $reverb->ready($application) ? Reverb::COMMAND . $reverb->port($application) : null;
        $current = collect((array) $application->processes)->first(fn(mixed $process): bool => is_array($process) && ($process['name'] ?? null) === 'reverb');

        if (($current['command'] ?? null) !== $wanted) {
            $this->replaceProcess($application, 'reverb', $wanted === null ? null : ['name' => 'reverb', 'command' => $wanted]);
            $dropped = $wanted === null ? [...$dropped, 'reverb'] : $dropped;
        }

        $dropped = [...$dropped, ...$this->syncEncoreWorkers($application)];

        foreach ([self::CELERY, self::CELERY_BEAT] as $key) {
            $name = self::WORKERS[$key][0];
            $wanted = $this->celeryCommand($application, $key);
            $running = collect((array) $application->processes)->first(fn(mixed $process): bool => is_array($process) && ($process['name'] ?? null) === $name);

            if ($running !== null && $wanted !== null && ($running['command'] ?? null) !== $wanted) {
                $this->replaceProcess($application, $name, ['name' => $name, 'command' => $wanted]);
            }
        }

        $ssr = $this->ssrOn($application) && $application->ssr_port !== null && $this->ssrBuilt((array) $application->stack) ? $this->ssrCommand($application) : null;
        $running = collect((array) $application->processes)->first(fn(mixed $process): bool => is_array($process) && ($process['name'] ?? null) === 'ssr');

        if (($running['command'] ?? null) !== $ssr) {
            $this->replaceProcess($application, 'ssr', $ssr === null ? null : ['name' => 'ssr', 'command' => $ssr]);
            $dropped = $ssr === null ? [...$dropped, 'ssr'] : $dropped;
        }

        return $dropped;
    }

    /**
     * @return list<string>
     */
    public function leftOutOfRelease(Application $application): array
    {
        $stack = (array) $application->stack;
        $reverb = app(Reverb::class);

        return array_values(array_filter([
            $reverb->on($application) && !$reverb->installed($stack) ? 'reverb: ' . Reverb::NOT_INSTALLED : null,
            $this->ssrOn($application) && !$this->ssrBuilt($stack) ? 'ssr: ' . $this->ssrMissing($stack) : null,
        ]));
    }

    /**
     * @param  array<string, mixed>  $stack
     */
    public function ssrBuilt(array $stack): bool
    {
        return $this->hasInertia($stack) && (((array) ($stack['tooling'] ?? []))['ssr'] ?? false) === true;
    }

    public function ssrBuilds(Application $application, Stack $stack): bool
    {
        return $this->ssrOn($application) && $this->ssrBuilt($stack->toArray());
    }

    /**
     * @param  array<string, mixed>  $stack
     */
    public function hasInertia(array $stack): bool
    {
        return (((array) ($stack['packages'] ?? []))['inertia'] ?? false) === true;
    }

    public function laravelRustSsr(Application $application): bool
    {
        return $application->type === ApplicationType::Rust && $application->framework === RustFrameworks::LARAVEL;
    }

    public function bundledSsr(Application $application): bool
    {
        return $this->laravelRustSsr($application) || ($application->type === ApplicationType::Go && $application->framework === GoFrameworks::LARAVEL);
    }

    public function ssrOn(Application $application): bool
    {
        return (((array) $application->toggles)[self::INERTIA_SSR] ?? false) === true;
    }

    public function apply(Application $application, string $key, bool $on): void
    {
        if (!in_array($key, $this->available($application), true)) {
            throw new InvalidArgumentException("[{$key}] is not a toggle for {$application->name}.");
        }

        activity()
            ->performedOn($application)
            ->withProperties(['toggle' => $key, 'label' => $this->label($key), 'on' => $on])
            ->log(self::CHANGED);

        match ($key) {
            self::MAINTENANCE => $this->maintenance($application, $on),
            self::QUEUE, self::SIDEKIQ, self::SOLID_QUEUE, self::CELERY, self::CELERY_BEAT => $this->worker($application, $key, $on),
            self::SCHEDULER => $this->scheduler($application, $on),
            self::AUTO_DEPLOY => $this->autoDeploy($application, $on),
            self::SLEEP => $this->sleep($application, $on),
            self::REVERB => $this->reverb($application, $on),
            self::INERTIA_SSR => $this->ssr($application, $on),
        };

        $actor = auth()->user();

        app(TeamNotifier::class)->send(
            $application->team,
            Preferences::TOGGLE_CHANGES,
            new ApplicationToggledNotification($application, $this->label($key) . ' turned ' . ($on ? 'on' : 'off'), $actor?->name, withoutDeployment: $key !== self::AUTO_DEPLOY && !($on && in_array($key, [self::REVERB, self::INERTIA_SSR], true))),
            $actor instanceof User ? $actor : null,
            $application,
        );
    }

    public static function canSleep(Application $application): bool
    {
        return $application->type !== ApplicationType::Static
            && $application->framework !== GoFrameworks::ENCORE
            && ($application->allDomains() !== [] || $application->tailnet || $application->preview)
            && app(ProcessManager::class)->servesRequests($application);
    }

    private function sleep(Application $application, bool $on): void
    {
        $application->forceFill(['idle_timeout_minutes' => $on ? self::IDLE_MINUTES : 0, ...($on ? ['last_request_at' => now()] : [])])->save();

        if ($on && ($application->tailnet || $application->preview)) {
            SyncApplicationAddresses::dispatch($application);
        }

        if (!$on && $application->power_state === PowerState::Sleeping) {
            WakeApplication::dispatch($application);
        }
    }

    public function preset(Application $application, string $key): void
    {
        if (!in_array($key, $this->available($application), true)) {
            return;
        }

        match ($key) {
            self::QUEUE => $this->replaceProcess($application, self::WORKERS[$key][0], ['name' => self::WORKERS[$key][0], 'command' => $this->queueCommand($application)]),
            self::SCHEDULER => app(CronJobs::class)->presetScheduler($application),
            default => null,
        };
    }

    public function started(Application $application, string $key): void
    {
        activity()
            ->performedOn($application)
            ->withProperties(['toggle' => $key, 'label' => $this->label($key)])
            ->log(self::STARTED);
    }

    public function failedToStart(Application $application, string $key, string $process, string $error, string $log = ''): void
    {
        $this->replaceProcess($application, $process);

        activity()
            ->performedOn($application)
            ->withProperties(['toggle' => $key, 'label' => $this->label($key), 'error' => $error, 'log' => mb_substr(trim($log), -self::LOG_CHARACTERS)])
            ->log(self::START_FAILED);
    }

    private function maintenance(Application $application, bool $on): void
    {
        $toggles = (array) $application->toggles;
        $toggles[self::MAINTENANCE] = $on;

        $application->forceFill(['toggles' => $toggles])->save();

        SyncApplicationRoute::dispatch($application);
    }

    private function worker(Application $application, string $key, bool $on): void
    {
        [$name, $command] = self::WORKERS[$key];
        $command = match ($key) {
            self::QUEUE => $this->queueCommand($application),
            self::CELERY, self::CELERY_BEAT => $this->celeryCommand($application, $key),
            default => $command,
        };
        $on = $on && $command !== null;

        $this->replaceProcess($application, $name, $on ? ['name' => $name, 'command' => $command] : null);

        SyncApplicationProcesses::dispatch($application, $on ? [] : [$name], $on ? $key : null);
    }

    /**
     * @return list<string>
     */
    private function syncEncoreWorkers(Application $application): array
    {
        $workers = $application->framework === GoFrameworks::ENCORE ? GoTooling::fromArray(((array) $application->stack)['language_tooling'] ?? null)?->encore['workers'] ?? [] : [];
        $paths = new ReleasePaths($application);
        $wanted = [];

        foreach ($workers as $worker) {
            $process = EncoreWorkers::process($worker['name']);
            $wanted[$process] = ['name' => $process, 'command' => trim($paths->appDirectory($paths->current()) . '/' . Go::BIN . '/' . $worker['binary'] . ' ' . implode(' ', $worker['args'])), 'encore_worker' => $worker['name']];
        }

        $dropped = [];

        foreach ((array) $application->processes as $process) {
            if (is_array($process) && isset($process['encore_worker']) && !isset($wanted[$process['name'] ?? ''])) {
                $this->replaceProcess($application, (string) $process['name']);
                $dropped[] = (string) $process['name'];
            }
        }

        foreach ($wanted as $name => $definition) {
            $running = collect((array) $application->processes)->first(fn(mixed $process): bool => is_array($process) && ($process['name'] ?? null) === $name);

            if ($running !== $definition) {
                $this->replaceProcess($application, $name, $definition);
            }
        }

        return $dropped;
    }

    /**
     * @param  array{name: string, command: string, encore_worker?: string}|null  $replacement
     */
    private function replaceProcess(Application $application, string $name, ?array $replacement = null): void
    {
        $processes = array_values(array_filter((array) $application->processes, fn(mixed $process): bool => is_array($process) && ($process['name'] ?? null) !== $name));

        if ($replacement !== null) {
            $processes[] = $replacement;
        }

        $application->forceFill(['processes' => $processes === [] ? null : $processes])->save();
    }

    private function ssr(Application $application, bool $on): void
    {
        $ports = app(PortAllocator::class);

        $ports->lock($application->server)->block(PortAllocator::LOCK_SECONDS, function () use ($application, $on, $ports): void {
            $port = $application->ssr_port ?? ($on ? $ports->allocateSsrPort($application->server) : null);
            $variables = $this->bundledSsr($application) ? app(EnvironmentFile::class)->assign((string) $application->env_variables, 'INERTIA_SSR', $on ? 'true' : 'false') : null;

            $application->forceFill(['toggles' => [...(array) $application->toggles, self::INERTIA_SSR => $on], 'ssr_port' => $port, ...($variables === null ? [] : ['env_variables' => $variables])])->save();
        });

        if ($on) {
            return;
        }

        $this->replaceProcess($application, 'ssr');

        SyncApplicationProcesses::dispatch($application, ['ssr']);
    }

    private function ssrDetected(Application $application): bool
    {
        return $this->ssrBuilt((array) $application->stack);
    }

    /**
     * @param  array<string, mixed>  $stack
     */
    private function ssrMissing(array $stack): string
    {
        return $this->hasInertia($stack) ? self::SSR_NO_SCRIPT : self::SSR_NO_INERTIA;
    }

    private function ssrCommand(Application $application): string
    {
        $runtime = $this->ssrRuntime($application);

        if ($this->bundledSsr($application)) {
            return 'INERTIA_SSR_PORT=' . $application->ssr_port . ' ' . $runtime . ($runtime === 'bun' ? ' --preload ' : ' --require ') . SsrServer::PRELOAD . ' ' . self::SSR_BUNDLE;
        }

        return 'INERTIA_SSR_PORT=' . $application->ssr_port . ' ' . self::SSR_COMMAND . ' --runtime=' . $runtime;
    }

    private function ssrDescription(Application $application): string
    {
        $port = $application->ssr_port;
        $live = collect((array) $application->processes)->contains(fn(mixed $process): bool => is_array($process) && ($process['name'] ?? null) === 'ssr');
        $bundled = $this->bundledSsr($application);

        return match (true) {
            $this->ssrOn($application) && !$this->ssrDetected($application) => $this->ssrMissing((array) $application->stack),
            $this->ssrOn($application) && $live && $bundled => $this->ssrRuntime($application) . ' ' . self::SSR_BUNDLE . " · port {$port} auto-allocated",
            $this->ssrOn($application) && $live => self::SSR_COMMAND . " · port {$port} auto-allocated" . ($port === PortAllocator::SSR_DEFAULT_PORT ? '' : ' · your SSR server must listen on INERTIA_SSR_PORT'),
            $this->ssrOn($application) => "Starts with the next deploy, which builds the SSR bundle · port {$port}",
            $bundled => 'Detected from package.json · turning it on gives it a port from the next deploy',
            default => 'Detected from composer.json and package.json · turning it on gives it a port from the next deploy',
        };
    }

    private function ssrRuntime(Application $application): string
    {
        return (((array) $application->stack)['tooling']['manager'] ?? null) === 'bun' ? 'bun' : 'node';
    }

    private function reverb(Application $application, bool $on): void
    {
        $application->forceFill(['toggles' => [...(array) $application->toggles, self::REVERB => $on]])->save();

        if ($on) {
            return;
        }

        $this->replaceProcess($application, 'reverb');

        SyncApplicationProcesses::dispatch($application, ['reverb']);
        SyncApplicationRoute::dispatch($application);
    }

    private function reverbDescription(Application $application): string
    {
        $reverb = app(Reverb::class);
        $port = $reverb->port($application);
        $socket = 'wss://' . $application->openableDomain() . '/app';
        $problem = $reverb->problem($application);

        return match (true) {
            $reverb->on($application) && !$reverb->installed((array) $application->stack) => Reverb::NOT_INSTALLED,
            $problem !== null => $problem,
            $reverb->live($application) => "php artisan reverb:start · port {$port} · {$socket}",
            $reverb->on($application) => "Starts with the next deploy, on port {$port} behind {$socket}",
            default => "Available. Turning it on gives it port {$port} from the next deploy",
        };
    }

    private function horizon(Application $application): bool
    {
        return $this->horizonInstalled($application) && $this->queueConnection($application) === 'redis';
    }

    private function horizonInstalled(Application $application): bool
    {
        return ($this->packages($application)['horizon'] ?? false) === true;
    }

    private function queueConnection(Application $application): string
    {
        return strtolower(trim((string) (app(EnvironmentFile::class)->parse((string) $application->env_variables)['QUEUE_CONNECTION'] ?? '')));
    }

    private function dropped(Application $application, string $package): bool
    {
        return ($this->packages($application)[$package] ?? null) === false;
    }

    public function celeryCommand(Application $application, string $key): ?string
    {
        $celery = $this->celeryApp($application);

        if ($celery === null) {
            return null;
        }

        return $key === self::CELERY
            ? "celery -A {$celery} worker --loglevel=INFO --concurrency=" . Python::workers($application)
            : "celery -A {$celery} beat --loglevel=INFO --schedule=/tmp/celerybeat-schedule";
    }

    private function celeryApp(Application $application): ?string
    {
        if ($application->type !== ApplicationType::Python) {
            return null;
        }

        $celery = ((array) (((array) $application->stack)['language_tooling'] ?? []))['celery'] ?? null;

        return is_string($celery) && preg_match(PythonTooling::MODULE, $celery) === 1 ? $celery : null;
    }

    private function offersCelery(Application $application, string $key): bool
    {
        return $application->type === ApplicationType::Python && ($this->celeryApp($application) !== null || $this->isOn($application, $key));
    }

    private function offers(Application $application, string $key): bool
    {
        return (((array) $application->stack)['gems'][self::GEMS[$key]] ?? false) === true || $this->isOn($application, $key);
    }

    /**
     * @return array{starting: bool, failure: string|null, failure_log: string|null}
     */
    private function outcome(Application $application, string $key): array
    {
        if ($this->process($key) === null || !$application->exists) {
            return ['starting' => false, 'failure' => null, 'failure_log' => null];
        }

        $latest = Activity::query()
            ->where('subject_type', $application->getMorphClass())
            ->where('subject_id', $application->getKey())
            ->whereIn('description', [self::CHANGED, self::STARTED, self::START_FAILED])
            ->where('properties->toggle', $key)
            ->latest('created_at')
            ->latest('id')
            ->first();

        $running = !in_array($application->power_state, [PowerState::Stopped, PowerState::Sleeping], true);
        $failed = $latest?->description === self::START_FAILED && $latest->created_at?->greaterThanOrEqualTo(now()->subDay()) === true;
        $log = $failed ? trim((string) ($latest->properties['log'] ?? '')) : '';

        return [
            'starting' => !in_array($key, [self::INERTIA_SSR, self::REVERB], true)
                && $latest?->description === self::CHANGED
                && ($latest->properties['on'] ?? false) === true
                && $latest->created_at?->greaterThanOrEqualTo(now()->subSeconds(self::START_WINDOW_SECONDS)) === true
                && $running
                && $this->isOn($application, $key),
            'failure' => $failed ? (string) ($latest->properties['error'] ?? '') : null,
            'failure_log' => $log === '' ? null : $log,
        ];
    }

    private function scheduler(Application $application, bool $on): void
    {
        $on ? app(CronJobs::class)->enableScheduler($application) : app(CronJobs::class)->disableScheduler($application);
    }

    private function schedulerPhrase(Application $application): string
    {
        $cron = app(CronJobs::class);
        $entry = collect($cron->entries($application))->first(fn(array $entry): bool => $cron->isScheduler($entry));

        return $entry === null ? 'every minute' : CronSchedule::phrase($entry['schedule'], CronJobs::timezone($application));
    }

    private function autoDeploy(Application $application, bool $on): void
    {
        $application->forceFill(['quick_deploy' => $on, 'polled_at' => null, 'poll_error' => null])->save();
    }

    private function hasProcess(Application $application, string $name): bool
    {
        return collect((array) $application->processes)->contains(fn(mixed $process): bool => is_array($process) && ($process['name'] ?? null) === $name);
    }
}
