<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Server;

use App\Enums\AppSize;
use App\Enums\PowerState;
use App\Events\FleetChanged;
use App\Jobs\WakeApplication;
use App\Models\Application;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Notifications\ApplicationOomKilledNotification;
use App\Notifications\Preferences;
use App\Notifications\TeamNotifier;
use App\Services\Cron\CronRuns;
use App\Services\Monitors\AppAnswers;
use App\Services\Monitors\ReadingMonitor;
use App\Services\Services\ServiceTrouble;
use App\Services\SSH\SSHConnection;
use App\Services\Tunnel\EdgeRedirects;
use App\Stacks\EncoreWorkers;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Throwable;

final class MetricsCollector
{
    public const ACCESS_LOG = '/var/log/caddy/access.log';

    public const PROBE_SECONDS = 20;

    public const TRAFFIC_BYTES = 4194304;

    public const TRAFFIC_FIRST_BYTES = 65536;

    public function __construct(private readonly HardwareFacts $facts = new HardwareFacts) {}

    public function collect(SSHConnection $connection): ServerMetric
    {
        $output = $connection->execute($this->probe(), timeout: self::PROBE_SECONDS, record: false)->throw()->output;
        $values = $this->parse($output);
        $server = $connection->server();

        if ($values['uptime'] !== null) {
            $server->forceFill(['booted_at' => now()->subSeconds($values['uptime'])->startOfMinute()])->save();
        }

        if ($this->facts->due($server)) {
            $server->forceFill(['meta' => [...(array) ($server->fresh()?->meta ?? $server->meta), ...$this->facts->toMeta($this->facts->read($connection))]])->save();
        }

        $metric = ServerMetric::create([
            'server_id' => $connection->server()->getKey(),
            'cpu_percent' => $values['cpu'],
            'memory_percent' => $values['memory'],
            'disk_percent' => $values['disk'],
            'load_1m' => $values['load1'],
            'load_5m' => $values['load5'],
            'load_15m' => $values['load15'],
            'network_rx_bytes' => $values['rx'],
            'network_tx_bytes' => $values['tx'],
            'memory_used_mb' => $values['memory_used_mb'],
            'memory_total_mb' => $values['memory_total_mb'],
            'disk_used_mb' => $values['disk_used_mb'],
            'disk_free_mb' => $values['disk_free_mb'],
            'disk_total_mb' => $values['disk_total_mb'],
            'recorded_at' => now(),
        ]);

        try {
            app(ReadingMonitor::class)->evaluate($server, $metric);
        } catch (Throwable $e) {
            report($e);
        }

        return $metric;
    }

    private function alert(Server $server, string $preference, Notification $notification): bool
    {
        try {
            app(TeamNotifier::class)->send($server->team, $preference, $notification, about: $server);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return true;
    }

    public function recordTraffic(SSHConnection $connection): void
    {
        $watched = $connection->server()->applications()
            ->where(fn(Builder $query): Builder => $query->where('power_state', PowerState::Sleeping->value)->orWhere(fn(Builder $query): Builder => $query->where('power_state', PowerState::Active->value)->where('idle_timeout_minutes', '>', 0)))
            ->get();

        if ($watched->isEmpty()) {
            return;
        }

        $hosts = $this->recentHosts($connection);
        $visited = $watched->filter(fn(Application $application): bool => $this->wasRequested($application, $hosts));

        foreach ($visited as $application) {
            if ($application->power_state === PowerState::Sleeping) {
                WakeApplication::dispatch($application);
            }
        }

        $awake = $visited->reject(fn(Application $application): bool => $application->power_state === PowerState::Sleeping)->modelKeys();

        if ($awake !== []) {
            Application::query()->whereKey($awake)->update(['last_request_at' => now()]);
        }
    }

    /**
     * @return list<string>
     */
    public function recentHosts(SSHConnection $connection): array
    {
        $key = 'traffic-cursor:' . $connection->server()->getKey();
        $cursor = explode(' ', (string) Cache::get($key, ''));
        $inode = isset($cursor[1]) ? (int) $cursor[0] : 0;
        $offset = isset($cursor[1]) ? (int) $cursor[1] : -1;
        $log = escapeshellarg(self::ACCESS_LOG);
        $first = self::TRAFFIC_FIRST_BYTES;
        $cap = self::TRAFFIC_BYTES;
        $result = $connection->execute(
            "test -f {$log} || exit 0; inode=\$(ls -i {$log} | awk '{print \$1}'); size=\$(wc -c < {$log} | tr -d ' '); start={$offset}; "
                . "if [ \"\$start\" -lt 0 ]; then start=\$(( size > {$first} ? size - {$first} : 0 )); elif [ \"\$inode\" != '{$inode}' ] || [ \"\$start\" -gt \"\$size\" ]; then start=0; fi; "
                . "if [ \$(( size - start )) -gt {$cap} ]; then start=\$(( size - {$cap} )); fi; "
                . 'echo "$inode $size"; '
                . "tail -c +\$(( start + 1 )) {$log} | head -c {$cap} | grep -vF -e " . escapeshellarg(EdgeRedirects::AGENT) . ' -e ' . escapeshellarg(AppAnswers::USER_AGENT) . " | grep -o '\"host\":\"[^\"]*\"' | cut -d'\"' -f4 | sort -u || true",
            sudo: true,
            timeout: self::PROBE_SECONDS,
            record: false,
        );
        $lines = array_values(array_filter(array_map(trim(...), preg_split('/\r\n|\n|\r/', $result->output) ?: [])));

        if ($lines !== [] && preg_match('/^(\d+) (\d+)$/', $lines[0], $read) === 1) {
            Cache::forever($key, $read[1] . ' ' . $read[2]);
            array_shift($lines);
        }

        return $lines;
    }

    /**
     * @param  list<string>  $hosts
     */
    private function wasRequested(Application $application, array $hosts): bool
    {
        $domains = $application->allDomains();
        $port = $application->tailnet || $application->preview ? ':' . $application->addressPort() : null;

        foreach ($hosts as $host) {
            if (in_array($host, $domains, true) || ($port !== null && str_ends_with($host, $port)) || $this->underWildcard($host, $domains)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $domains
     */
    private function underWildcard(string $host, array $domains): bool
    {
        foreach ($domains as $domain) {
            if (str_starts_with($domain, '*.') && str_ends_with($host, substr($domain, 1)) && !str_contains(substr($host, 0, -strlen($domain) + 1), '.')) {
                return true;
            }
        }

        return false;
    }

    public function recordCronRuns(SSHConnection $connection): void
    {
        try {
            app(CronRuns::class)->read($connection, $connection->server()->applications()->get());
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function recordOomKills(SSHConnection $connection): void
    {
        $server = $connection->server();
        $key = 'oom-since:' . $server->getKey();
        $lookback = now()->subSeconds(OomKillReader::LOOKBACK_SECONDS)->getTimestamp();
        $since = CarbonImmutable::createFromTimestamp(min((int) Cache::get($key, $lookback) ?: $lookback, $lookback));
        $kills = app(OomKillReader::class)->read($connection, $since, self::PROBE_SECONDS);

        Cache::put($key, now()->getTimestamp(), now()->addDay());

        if ($kills === []) {
            return;
        }

        app(ServiceTrouble::class)->outOfMemory($server, $kills);
        $applications = $server->applications()->get()->sortByDesc(fn(Application $application): int => strlen($application->slug))->values();

        foreach ($kills as $kill) {
            $application = $applications->first(fn(Application $candidate): bool => str_starts_with($kill['unit'], 'coresmith-app-' . $candidate->slug . '-'));

            if ($application === null) {
                continue;
            }

            $at = $kill['at']->toIso8601String();

            $seen = Activity::query()
                ->where('subject_type', $application->getMorphClass())
                ->where('subject_id', $application->getKey())
                ->where('description', 'app_oom_killed')
                ->where('properties->at', $at)
                ->exists();

            if ($seen) {
                continue;
            }

            $firstToday = !Activity::query()
                ->where('subject_type', $application->getMorphClass())
                ->where('subject_id', $application->getKey())
                ->where('description', 'app_oom_killed')
                ->where('created_at', '>=', now()->subDay())
                ->exists();

            $process = Str::after($kill['unit'], 'coresmith-app-' . $application->slug . '-');
            $process = EncoreWorkers::named($application, $process) ?? $process;
            $limitMb = (AppSize::tryFrom((string) $application->app_size) ?? AppSize::Small)->memoryMaxMb();

            if ($firstToday && !$this->alert($server, Preferences::SERVER_ALERTS, new ApplicationOomKilledNotification($application, $process, $limitMb, $kill['at']))) {
                continue;
            }

            activity()
                ->performedOn($application)
                ->withProperties(['process' => $process, 'at' => $at, 'limit_mb' => $limitMb])
                ->log('app_oom_killed');

            FleetChanged::forApplication($application);
        }
    }

    public function probe(): string
    {
        return implode(' ; ', [
            "top -bn1 | awk '/Cpu\\(s\\)/ {print \"cpu=\" 100 - \$8}'",
            "free -m | awk '/^Mem:/ {printf \"memory=%.1f\\n\", (\$3/\$2)*100}'",
            "df -P / | awk 'NR==2 {gsub(/%/,\"\",\$5); print \"disk=\" \$5}'",
            "awk '{print \"load=\" \$1 \",\" \$2 \",\" \$3}' /proc/loadavg",
            "awk '/^ *(eth|ens|enp|eno)[0-9]/ {rx+=\$2; tx+=\$10} END {print \"net=\" rx+0 \",\" tx+0}' /proc/net/dev",
            "awk '{print \"uptime=\" int(\$1)}' /proc/uptime",
            "free -m | awk '/^Mem:/ {print \"memory_mb=\" \$3 \",\" \$2}'",
            "df -Pk / | awk 'NR==2 {print \"disk_kb=\" \$2 \",\" \$3 \",\" \$4}'",
        ]);
    }

    /**
     * @return array{cpu: float, memory: float, disk: float, load1: float, load5: float, load15: float, rx: ?int, tx: ?int, uptime: ?int, memory_used_mb: ?int, memory_total_mb: ?int, disk_used_mb: ?int, disk_free_mb: ?int, disk_total_mb: ?int}
     */
    public function parse(string $output): array
    {
        $cpu = $this->match('/cpu=([0-9.]+)/', $output);
        $memory = $this->match('/memory=([0-9.]+)/', $output);
        $disk = $this->match('/disk=([0-9.]+)/', $output);

        $load = [0.0, 0.0, 0.0];

        if (preg_match('/load=([0-9.]+),([0-9.]+),([0-9.]+)/', $output, $matches) === 1) {
            $load = [(float) $matches[1], (float) $matches[2], (float) $matches[3]];
        }

        $rx = null;
        $tx = null;

        if (preg_match('/net=([0-9]+),([0-9]+)/', $output, $matches) === 1) {
            $rx = (int) $matches[1];
            $tx = (int) $matches[2];
        }

        $uptime = preg_match('/uptime=([0-9]+)/', $output, $matches) === 1 ? (int) $matches[1] : null;
        $memorySizes = preg_match('/memory_mb=([0-9]+),([0-9]+)/', $output, $matches) === 1 && (int) $matches[2] > 0 ? [(int) $matches[1], (int) $matches[2]] : [null, null];
        $diskSizes = preg_match('/disk_kb=([0-9]+),([0-9]+),([0-9]+)/', $output, $matches) === 1 && (int) $matches[1] > 0
            ? [intdiv((int) $matches[2], 1024), intdiv((int) $matches[3], 1024), intdiv((int) $matches[1], 1024)]
            : [null, null, null];

        return [
            'cpu' => $cpu,
            'memory' => $memory,
            'disk' => $disk,
            'load1' => $load[0],
            'load5' => $load[1],
            'load15' => $load[2],
            'rx' => $rx,
            'tx' => $tx,
            'uptime' => $uptime,
            'memory_used_mb' => $memorySizes[0],
            'memory_total_mb' => $memorySizes[1],
            'disk_used_mb' => $diskSizes[0],
            'disk_free_mb' => $diskSizes[1],
            'disk_total_mb' => $diskSizes[2],
        ];
    }

    private function match(string $pattern, string $output): float
    {
        return preg_match($pattern, $output, $matches) === 1 ? (float) $matches[1] : 0.0;
    }
}
