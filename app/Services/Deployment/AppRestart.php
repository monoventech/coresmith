<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Exceptions\ProcessDidNotStart;
use App\Exceptions\SettingsTurnedDown;
use App\Exceptions\SSHCommandFailedException;
use App\Jobs\KeepPool;
use App\Jobs\StopApplication;
use App\Models\Application;
use App\Models\ServerLink;
use App\Services\Links\ServerLinks;
use App\Services\Panel\SmartToggles;
use App\Services\Panel\SsrServer;
use App\Services\Process\CrashLoopWatch;
use App\Services\Process\ProcessManager;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use App\Stacks\Php;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class AppRestart
{
    private const ANSWERS_WITHIN_SECONDS = 60;

    private const ASK_AGAIN_SECONDS = 5;

    private const STARTING = [502, 503, 504];

    private const SAID_LENGTH = 300;

    public function __construct(
        private SSHConnectionManager $connections,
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
    public function with(Application $application, ?array $names): void
    {
        $application->refresh();

        if ($application->current_release === null || $application->server === null) {
            $application->forceFill(['renewing_at' => null])->save();

            return;
        }

        $next = $this->settings->wanted($application, $names);

        if ($application->running_env !== null && !$this->settings->unsure($application) && $this->settings->same($next, $application->running_env)) {
            $application->forceFill(['renewing_at' => null])->save();

            return;
        }

        $running = $application->running_env === null ? $next : $this->settings->running($application);
        $back = $this->settings->same($next, $running) ? null : $running;

        try {
            $this->link($application);
            $this->renew($application, $next, $back);
        } finally {
            $this->connections->disconnect($application->server);
        }

        $this->settings->started($application, $next);
        $application->forceFill(['renewing_at' => null])->save();
        activity()->performedOn($application)->withProperties(['started' => !AppSettings::idle($application)])->log('application_renewed');
        KeepPool::after($application);
    }

    private function link(Application $application): void
    {
        foreach ($this->links->needed($application)->where('state', '!=', ServerLink::LINKED) as $link) {
            $unlinked = $this->links->join($link);
            $unlinked === null || throw new RuntimeException($unlinked);
        }
    }

    private function renew(Application $application, string $next, ?string $back): void
    {
        $connection = $this->connections->for($application->server);
        $on = !$this->off($application);
        $steady = $on ? $this->watch->steady($connection, $this->units($application)) : [];
        $before = $on ? $this->live->ask($connection, $application) : null;
        $answered = $before !== null && $before->status < 500;
        $expects = $answered || ($on && $back === null && $application->answered_at !== null && $application->failed_checks === 0);

        try {
            $this->write($connection, $application, $next);

            if (!$this->off($application)) {
                $this->processes->refresh($connection, $application, restart: true);
                $this->confirm($connection, $application, $on ? array_values(array_intersect($this->units($application), $steady)) : $this->units($application), $expects);
            }
        } catch (RuntimeException $e) {
            if (!$this->off($application)) {
                $reason = $this->reason($application, $e);

                throw $back === null ? new RuntimeException($reason, previous: $e) : $this->turnedDown($application, $back, $reason);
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
        $loop = $this->watch->briefly($connection, $application, $steady);

        if ($loop !== null) {
            $process = $this->process($loop->unit);

            throw new RuntimeException($loop->outOfMemory ? "The {$process} process ran out of memory right after the restart." : "The {$process} process stopped again right after the restart." . $this->logged($application, $loop->output));
        }

        $expects && $this->expectAnswer($connection, $application);
        $ssr = $this->ssr->unit($application);
        $ssr === null || $this->ssr->confirm($connection, $application, $ssr);
    }

    private function expectAnswer(SSHConnection $connection, Application $application): void
    {
        for ($waited = 0; !$this->off($application); $waited += self::ASK_AGAIN_SECONDS) {
            $answer = $this->live->ask($connection, $application);
            $waited += $answer === null ? LiveCheck::SECONDS : 0;

            if ($answer !== null && $answer->status < 500) {
                return;
            }

            if ($waited >= self::ANSWERS_WITHIN_SECONDS || ($answer !== null && !in_array($answer->status, self::STARTING, true))) {
                throw new RuntimeException($answer === null ? "It didn't answer within a minute of the restart." : "It answered with error {$answer->status} after the restart." . ($answer->detail === null ? '' : " It logged: {$answer->detail}"));
            }

            Sleep::for(self::ASK_AGAIN_SECONDS)->seconds();
        }
    }

    private function turnedDown(Application $application, string $back, string $reason): SettingsTurnedDown
    {
        $connection = $this->connections->fresh($application->server);

        try {
            $this->write($connection, $application, $back);

            if (!$this->off($application)) {
                $this->processes->refresh($connection, $application, restart: true);
                $this->processes->verifyStarted($connection, $application, $this->units($application));
            }
        } catch (ProcessDidNotStart) {
            return new SettingsTurnedDown("{$reason} It doesn't start with the older ones either.", kept: false);
        } catch (RuntimeException $e) {
            report($e);
            $this->settings->doubt($application);

            return new SettingsTurnedDown("{$reason} Coresmith couldn't give it the older ones back either. Check {$application->server->name} is online, then try again.", kept: false);
        } finally {
            $connection->disconnect();
        }

        return new SettingsTurnedDown("{$reason} It runs with its older settings again.", kept: true);
    }

    private function halt(SSHConnection $connection, Application $application): void
    {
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
            $e instanceof ProcessDidNotStart => "The {$this->process($e->unit)} process didn't start." . $this->logged($application, $e->journal),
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

    private function process(string $unit): string
    {
        $process = Str::afterLast($unit, '-');

        return $process === 'fpm' ? 'PHP' : $process;
    }
}
