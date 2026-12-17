<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use App\Enums\Edition;
use App\Enums\ServerStatus;
use App\Jobs\RebootServer;
use App\Models\Application;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Models\Service;
use App\Models\User;
use App\Services\Moves\MoveSide;
use App\Services\Projects\AppTags;
use App\Services\Server\Audit\ServerAudit;
use App\Services\Server\HardwareFacts;
use App\Services\SSH\AuthorizedKeyCommand;
use App\Services\Teams\TeamAccess;
use Carbon\CarbonImmutable;

final class ServerPresenter
{
    private const INSTALLED_BEYOND_USABLE_MB = 512;

    public const PROVISIONING_PHASES = [
        ['name' => 'Operating system', 'desc' => 'detected and checked'],
        ['name' => 'Base system', 'desc' => 'packages and build tools'],
        ['name' => 'Runtimes', 'desc' => 'the languages your apps run on'],
        ['name' => 'Directories', 'desc' => 'folders for apps, releases and logs'],
        ['name' => 'Web server', 'desc' => 'routing and automatic HTTPS'],
        ['name' => 'Firewall', 'desc' => 'closed by default, SSH and web ports open'],
        ['name' => 'Hardening', 'desc' => 'key-only SSH, sign-in blocking, security updates'],
        ['name' => 'Verification', 'desc' => 'only Coresmith can change routing'],
    ];

    public function __construct(private readonly CloudPresenter $cloud, private readonly TeamAccess $access) {}

    /**
     * @return array<string, mixed>
     */
    public function header(Server $server, User $user): array
    {
        $server->loadMissing(['applications', 'team']);

        $fleet = new FleetSnapshot($server->team);
        $state = $fleet->state($server);
        $metrics = $this->metrics($server);
        $unreachable = $server->unreachable_since !== null && $server->pending_host_key_fingerprint === null;
        $canUpdate = $user->can('update', $server);

        return [
            'id' => $server->getKey(),
            'key' => (string) $server->getRouteKey(),
            'name' => $server->name,
            'region' => $server->region,
            'tags' => $server->tags,
            'tags_href' => $canUpdate ? route('servers.tags.update', $server) : null,
            'terminal_href' => $server->status === ServerStatus::Active && ($user->can('openTerminal', $server) || $user->can('openRootTerminal', $server)) ? route('servers.terminal', $server) : null,
            'tag_suggestions' => $canUpdate && $server->team !== null ? AppTags::serverSuggestions($user, $server->team) : [],
            'state' => $state,
            'meta' => $fleet->meta($server, long: true),
            'active' => $server->status === ServerStatus::Active,
            'this_machine' => (bool) $server->runs_coresmith,
            'metrics' => $metrics,
            'unreachable' => $unreachable ? [
                'last_answer' => Formats::when($server->last_connected_at),
                'reason' => (string) $server->last_connection_error,
                'can_reboot' => RebootServer::viaProvider($server),
            ] : null,
            'disk_warning' => $metrics['disk']['now'] !== null && $metrics['disk']['now'] >= FleetSnapshot::DISK_WARNING
                ? ['percent' => $metrics['disk']['now'], 'apps' => $this->access->applicationsOn($user, $server)->count()]
                : null,
            'host_key' => $server->pending_host_key_fingerprint === null ? null : [
                'expected' => $server->host_key_fingerprint,
                'observed' => $server->pending_host_key_fingerprint,
                'changed_at' => $server->host_key_changed_at?->toIso8601String(),
            ],
            'provisioning' => in_array($server->status, [ServerStatus::Active, ServerStatus::Moving], true) ? null : $this->provisioning($server),
            'move' => $server->status !== ServerStatus::Moving ? null : [
                'away' => $server->team?->moving_at !== null,
                'state' => (string) ($server->takeover['state'] ?? 'waiting'),
                'error' => $server->takeover['error'] ?? null,
                'can_retry' => $server->team?->moving_at === null && ($server->takeover['state'] ?? null) === 'failed' && $canUpdate,
                'other' => $server->team?->moving_at !== null
                    ? MoveSide::label(Edition::tryFrom((string) $server->team->moving_edition) ?? Edition::SelfHosted)
                    : (string) ($server->takeover['from'] ?? MoveSide::label(Edition::Cloud)),
            ],
            'cloud' => $this->cloud->server($server, $user),
            'tabs' => [
                'apps' => route('servers.show', $server),
                'databases' => route('servers.databases.index', $server),
                'services' => route('servers.services.index', $server),
                'network' => route('servers.network', $server),
                'hardening' => route('servers.hardening', $server),
                'activity' => route('servers.activity', $server),
            ],
            'can' => [
                'update' => $canUpdate,
                'delete' => $user->can('delete', $server),
                'manageFirewall' => $user->can('manageFirewall', $server),
                'createApplication' => $user->can('create', [Application::class, $server->team]),
                'createService' => $user->can('create', [Service::class, $server]),
            ],
        ];
    }

    /**
     * @return array<string, array{now: int|null, series: list<float>, detail: string|null}>
     */
    public function metrics(Server $server): array
    {
        $readings = $server->metrics()
            ->where('recorded_at', '>=', now()->subDay())
            ->orderBy('recorded_at')
            ->get(['cpu_percent', 'memory_percent', 'disk_percent', 'load_1m', 'memory_used_mb', 'memory_total_mb', 'disk_used_mb', 'disk_free_mb', 'disk_total_mb', 'recorded_at']);

        $latest = $readings->last();
        $buckets = $readings->groupBy(fn(ServerMetric $metric): int => (int) floor(now()->diffInMinutes($metric->recorded_at, true) / 60));

        $series = ['cpu' => [], 'memory' => [], 'disk' => []];

        foreach (range(23, 0) as $hour) {
            $bucket = $buckets->get($hour);

            if ($bucket === null) {
                continue;
            }

            $series['cpu'][] = round((float) $bucket->avg('cpu_percent'), 1);
            $series['memory'][] = round((float) $bucket->avg('memory_percent'), 1);
            $series['disk'][] = round((float) $bucket->avg('disk_percent'), 1);
        }

        $fresh = $latest !== null && $latest->recorded_at?->gte(now()->subMinutes(FleetSnapshot::FRESH_METRIC_MINUTES));
        $now = $fresh ? $latest : null;

        return [
            'cpu' => ['now' => $now === null ? null : (int) round((float) $now->cpu_percent), 'series' => $series['cpu'], 'detail' => $this->cpuDetail($server, $now)],
            'memory' => ['now' => $now === null ? null : (int) round((float) $now->memory_percent), 'series' => $series['memory'], 'detail' => $this->memoryDetail($server, $now)],
            'disk' => ['now' => $now === null ? null : (int) round((float) $now->disk_percent), 'series' => $series['disk'], 'detail' => $this->diskDetail($server, $now)],
        ];
    }

    private function cpuDetail(Server $server, ?ServerMetric $now): ?string
    {
        $meta = (array) $server->meta;
        $threads = (int) ($meta['cpu_cores'] ?? 0);
        $cores = (int) ($meta['cpu_physical_cores'] ?? 0);

        return $this->detail([
            HardwareFacts::reported($meta['cpu_model'] ?? null),
            match (true) {
                $cores > 0 && $threads > $cores => "{$cores}\u{00A0}cores, {$threads}\u{00A0}threads",
                $threads > 0 => $threads . "\u{00A0}" . ($threads === 1 ? 'core' : 'cores'),
                default => null,
            },
            $now === null ? null : "load\u{00A0}" . number_format((float) $now->load_1m, 2),
        ]);
    }

    private function memoryDetail(Server $server, ?ServerMetric $now): ?string
    {
        $meta = (array) $server->meta;
        $total = $now?->memory_total_mb ?? (isset($meta['memory_mb']) ? (int) $meta['memory_mb'] : 0);
        $installed = (int) ($meta['memory_installed_mb'] ?? 0);

        return $this->detail([
            $this->amount($now?->memory_used_mb, $total),
            $installed - $total >= self::INSTALLED_BEYOND_USABLE_MB ? Formats::size($installed) . ' installed' : null,
        ]);
    }

    private function diskDetail(Server $server, ?ServerMetric $now): ?string
    {
        $meta = (array) $server->meta;

        return $this->detail([
            $this->amount($now?->disk_used_mb, $now?->disk_total_mb ?? (int) ($meta['disk_gb'] ?? 0) * 1024),
            $now?->disk_free_mb === null ? null : Formats::size($now->disk_free_mb) . ' free',
        ]);
    }

    private function amount(?int $used, int $total): ?string
    {
        return match (true) {
            $total <= 0 => null,
            $used === null => Formats::size($total) . ' total',
            default => Formats::size($used) . ' of ' . Formats::size($total) . ' used',
        };
    }

    /**
     * @param  list<string|null>  $parts
     */
    private function detail(array $parts): ?string
    {
        $kept = array_values(array_filter($parts, fn(?string $part): bool => $part !== null && $part !== ''));

        return $kept === [] ? null : implode(' · ', $kept);
    }

    /**
     * @return array<string, mixed>
     */
    private function provisioning(Server $server): array
    {
        $completed = (int) ($server->provisioning_phase ?? 0);
        $running = $server->status === ServerStatus::Provisioning;
        $failed = $server->status === ServerStatus::Failed;

        return [
            'status' => $server->status?->value,
            'completed' => $completed,
            'phases' => array_map(fn(array $phase, int $index): array => [
                ...$phase,
                'state' => match (true) {
                    $index < $completed => 'done',
                    $index === $completed && $running => 'running',
                    $index === $completed && $failed => 'failed',
                    default => 'pending',
                },
            ], self::PROVISIONING_PHASES, array_keys(self::PROVISIONING_PHASES)),
            'error' => $failed ? $server->provisioning_error : null,
            'failed_phase' => $failed ? $completed + 1 : null,
            'log' => $server->provisioning_log,
            'public_key' => $server->ssh_public_key,
            'connect_command' => AuthorizedKeyCommand::forPerson($server->ssh_user, (string) $server->ssh_public_key),
            'connect_error' => $server->last_connection_error,
            'connected' => $server->last_connected_at !== null && $server->last_connection_error === null,
            'ssh' => $server->sshAddress(),
            'ssh_user' => $server->ssh_user,
            'audit' => $this->audit($server),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function audit(Server $server): ?array
    {
        $audit = (array) $server->audit;

        if ($audit === []) {
            return null;
        }

        $report = ServerAudit::report($server);
        $findings = $report?->toArray() ?? [];
        $count = fn(string $severity): int => count(array_filter($findings, fn(array $finding): bool => $finding['severity'] === $severity));
        $ran = is_string($audit['ran_at'] ?? null) ? CarbonImmutable::parse($audit['ran_at']) : null;
        $state = (string) ($audit['state'] ?? 'done');
        $shown = match (true) {
            ServerAudit::isRunning($server) => 'running',
            ServerAudit::isWaiting($server) => 'waiting',
            $state === 'running' => 'failed',
            default => $state,
        };

        return [
            'state' => $shown,
            'ran' => $ran === null ? null : ($ran->isToday() ? 'at ' . $ran->format('H:i') : 'on ' . $ran->format('M j')),
            'error' => match (true) {
                $shown === 'waiting' => self::waiting(),
                $shown === 'failed' && $state === 'running' => "The check started but didn't finish within " . ServerAudit::RUNNING_MINUTES . ' minutes. Check again, and if it keeps happening, check the server.',
                default => $audit['error'] ?? null,
            },
            'findings' => $findings,
            'blockers' => $count('blocker'),
            'warnings' => $count('warning'),
            'fresh' => ServerAudit::isFresh($server),
            'can_proceed' => ServerAudit::isFresh($server) && !ServerAudit::blocks($server),
        ];
    }

    private static function waiting(): string
    {
        return match (true) {
            app(QueueHeartbeat::class)->alive() => 'Coresmith is busy with other work, so the check is waiting for a free worker. It starts on its own.',
            Edition::current()->isCloud() => "Coresmith Cloud's background jobs aren't running. Check again in a few minutes.",
            default => "Coresmith's background jobs aren't running. On Coresmith's server, run sudo -u coresmith php artisan coresmith:health to see why, then check again.",
        };
    }
}
