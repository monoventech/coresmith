<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Enums\PowerState;
use App\Exceptions\ProcessDidNotStart;
use App\Exceptions\SettingsTurnedDown;
use App\Exceptions\SSHCommandFailedException;
use App\Jobs\KeepPool;
use App\Jobs\StopApplication;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Services\Database\DatabaseConnections;
use App\Services\Links\ServerLinks;
use App\Services\Panel\SmartToggles;
use App\Services\Panel\SsrServer;
use App\Services\Process\CrashLoopWatch;
use App\Services\Process\ProcessManager;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use App\Stacks\EncoreWorkers;
use App\Stacks\Php;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class AppRestart
{
    private const ANSWERS_WITHIN_SECONDS = 60;

    private const ASK_AGAIN_SECONDS = 5;

    private const HANGS = 2;

    private const STARTING = [502, 503, 504];

    private const SAID_LENGTH = 300;

    public function __construct(
        private SSHConnectionManager $connections,
        private DatabaseConnections $databases,
        private StackDefaults $defaults,
        private ServerLinks $links,
        private EnvironmentFile $environment,
        private ProcessManager $processes,
        private AppShell $shell,
        private LiveCheck $live,
        private AppSettings $settings,
        private SmartToggles $toggles,
        private CrashLoopWatch $watch,
        private SsrServer $ssr,
        private LogSanitizer $sanitizer,
    ) {}

    /**
     * @param  list<string>|null  $names
     */
    public function with(Application $application, ?array $names, ?ManagedDatabase $left = null): void
    {
        $application->refresh();

        if ($application->current_release === null || $application->server === null) {
            $application->forceFill(['renewing_at' => null])->save();

            return;
        }

        $next = $this->settings->wanted($application, $names);
        $next = $left === null ? $next : $this->defaults->fill($next, $this->databases->variables($application, $left));

        if ($application->running_env !== null && !$this->settings->unsure($application) && $this->settings->same($next, $application->running_env)) {
            $application->forceFill(['renewing_at' => null])->save();

            return;
        }

        $goesBack = $application->running_env !== null && !$this->settings->same($next, $this->settings->running($application));

        try {
            $this->link($application);
            $this->renew($application, $next, $goesBack);
        } finally {
            $this->connections->disconnect($application->server);
        }

        $this->settings->started($application, $next);
        $application->forceFill(['renewing_at' => null])->save();
        activity()->performedOn($application)->withProperties(['started' => !AppSettings::idle($application)])->log('application_renewed');
        KeepPool::after($application);
        $this->databases->tidy($application);
        $this->links->tidy($application);
    }

    private function link(Application $application): void
    {
        foreach ($this->links->unready($application) as $link) {
            $unlinked = $this->links->join($link);
            $unlinked === null || throw new RuntimeException($unlinked);
        }
    }

    private function renew(Application $application, string $next, bool $goesBack): void
    {
        $connection = $this->connections->for($application->server);
        $on = !$this->off($application);
        $steady = $on ? $this->watch->steady($connection, $this->units($application)) : [];
        $before = $on && $goesBack ? $this->live->ask($connection, $application) : null;
        $expects = $goesBack ? $before !== null && $before->status < 500 : $on && $application->answered_at !== null && $application->failed_checks === 0;

        try {
            $this->write($connection, $application, $next);

            if (!$this->off($application)) {
                $this->processes->refresh($connection, $application, restart: true);
                $this->confirm($connection, $application, $on ? array_values(array_intersect($this->units($application), $steady)) : $this->units($application), $expects);
            }
        } catch (RuntimeException $e) {
            if (!$this->off($application)) {
                $reason = $this->reason($application, $e);

                throw $goesBack ? $this->turnedDown($application, $reason) : new RuntimeException($reason, previous: $e);
            }
        }

        if ($this->off($application)) {
            $this->halt($connection, $application);
        }
    }

    private function write(SSHConnection $connection, Application $application, string $variables): void
    {
        $as = $this->settings->as($application->refresh(), $variables);
        $this->environment->write($connection, $as);

        if ($this->toggles->syncQueue($as)) {
            $this->processes->install($connection, $as);
            $application->refresh();
        }

        if ($application->framework === 'laravel') {
            $paths = new ReleasePaths($application);
            $connection->execute($this->shell->run($application, Php::renewCaches(), $paths->appDirectory($paths->release((string) $application->current_release)), $application->runtimeVersions()), sudo: true)->throw();
        }
    }

    /**
     * @param  list<string>  $steady
     */
    private function confirm(SSHConnection $connection, Application $application, array $steady, bool $expects): void
    {
        $this->processes->verifyStarted($connection, $application, $this->units($application));
        $expects && $this->expectAnswer($connection, $application);
        $loop = $this->watch->briefly($connection, $application, $steady);

        if ($loop !== null) {
            $subject = $this->subject($application, $loop->unit);

            throw new RuntimeException($loop->outOfMemory ? "{$subject} ran out of memory right after the restart." : "{$subject} stopped again right after the restart." . $this->logged($application, $loop->output));
        }

        $ssr = $this->ssr->unit($application);
        $ssr === null || $this->ssr->confirm($connection, $application, $ssr);
    }

    private function expectAnswer(SSHConnection $connection, Application $application): void
    {
        for ($waited = $hangs = 0; !$this->off($application); $waited += self::ASK_AGAIN_SECONDS) {
            $answer = $this->live->ask($connection, $application);

            if ($answer !== null && $answer->status < 500) {
                return;
            }

            if ($answer === null && ++$hangs === self::HANGS) {
                throw new RuntimeException('It stopped answering after the restart.');
            }

            if ($answer !== null && ($waited >= self::ANSWERS_WITHIN_SECONDS || !in_array($answer->status, self::STARTING, true))) {
                throw new RuntimeException("It answered with error {$answer->status} after the restart." . ($answer->detail === null ? '' : " It logged: {$answer->detail}"));
            }

            Sleep::for(self::ASK_AGAIN_SECONDS)->seconds();
        }
    }

    private function turnedDown(Application $application, string $reason): SettingsTurnedDown
    {
        $connection = $this->connections->fresh($application->server);

        try {
            $this->write($connection, $application, $this->settings->running($application->refresh()));

            if (!$this->off($application)) {
                $this->processes->refresh($connection, $application, restart: true);
                $this->processes->verifyStarted($connection, $application, $this->units($application));
            }
        } catch (ProcessDidNotStart) {
            return new SettingsTurnedDown($reason, "It doesn't start with the older ones either.");
        } catch (RuntimeException $e) {
            report($e);
            $this->settings->doubt($application);

            return new SettingsTurnedDown($reason, "Coresmith couldn't give it the older ones back either. Check {$application->server->name} is online, then try again.", lost: true);
        } finally {
            $connection->disconnect();
        }

        return new SettingsTurnedDown($reason, 'It runs with its older settings again.', kept: true);
    }

    private function halt(SSHConnection $connection, Application $application): void
    {
        $current = $application->fresh() ?? $application;

        if ($current->power_state === PowerState::Sleeping) {
            rescue(fn() => $this->processes->rest($connection, $current));

            return;
        }

        foreach ($this->processes->unitNames($application) as $unit) {
            $connection->execute('systemctl stop ' . escapeshellarg($unit), sudo: true);
        }
    }

    private function off(Application $application): bool
    {
        return StopApplication::underWay($application) || AppSettings::idle($application->fresh() ?? $application);
    }

    /**
     * @return list<string>
     */
    private function units(Application $application): array
    {
        return array_values(array_diff($this->processes->unitNames($application), [$this->ssr->unit($application)]));
    }

    private function reason(Application $application, RuntimeException $e): string
    {
        $said = match (true) {
            $e instanceof ProcessDidNotStart => "{$this->subject($application, $e->unit)} didn't start." . $this->logged($application, $e->journal),
            $e instanceof SSHCommandFailedException && trim($e->output()) !== '' => $this->sanitizer->sanitize($e->output(), $application),
            default => $this->sanitizer->sanitize($e->getMessage(), $application),
        };

        return rtrim(Str::limit(Str::squish($said), self::SAID_LENGTH), '.') . '.';
    }

    private function logged(Application $application, string $output): string
    {
        $line = $this->processes->errorLine($this->sanitizer->sanitize($output, $application));

        return $line === null ? ' Its log says why.' : " It logged: {$line}";
    }

    private function subject(Application $application, string $unit): string
    {
        $process = Str::afterLast($unit, '-');
        $worker = EncoreWorkers::named($application, $process);

        return match (true) {
            $worker !== null => "The {$worker} worker",
            $process === 'fpm' => 'The PHP process',
            default => "The {$process} process",
        };
    }
}
