<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Events\FleetChanged;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Notifications\EngineRunningAgainNotification;
use App\Notifications\EngineTroubleNotification;
use App\Notifications\Preferences;
use App\Notifications\TeamNotifier;
use App\Services\SSH\SSHConnection;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class EngineWatch
{
    public const DOWN_CHECKS = 2;

    public const CROWDED_CHECKS = 3;

    public const CROWDED_PERCENT = 90;

    public const CALM_PERCENT = 80;

    public const SECONDS = 20;

    public const SETTLE_EVERY = 3600;

    public const KEY_EVERY = 86400;

    private const CLEAR = ['trouble' => null, 'trouble_since' => null, 'last_check' => null, 'bad_checks' => 0, 'start_error' => null];

    private const RESTARTS = "[Unit]\nStartLimitIntervalSec=60\nStartLimitBurst=5\n\n[Service]\nRestart=on-failure\nRestartSec=3\n";

    private const ASK = [
        'postgresql' => <<<'BASH'
            said=$(sudo -u postgres env PGCONNECT_TIMEOUT=5 PGOPTIONS='-c search_path=pg_catalog' psql -X -At -d postgres -c "SELECT 'engine postgresql up ' || count(*) || ' ' || current_setting('max_connections') || ' ' || split_part(current_setting('server_version'), ' ', 1) FROM pg_stat_activity WHERE backend_type = 'client backend'" 2>&1)
            case "$said" in
                *'engine postgresql up '*) printf '%s\n' "$said" | grep '^engine ' ;;
                *'too many clients'* | *'connection slots are reserved'*) echo 'engine postgresql full' ;;
                *) pg_isready -q -t 5; case $? in 1 | 2) echo 'engine postgresql down' ;; esac ;;
            esac
            BASH,
        'mysql' => <<<'BASH'
            mysql --protocol=socket --connect-timeout=5 -NBe "SHOW GLOBAL STATUS LIKE 'Threads_connected'; SELECT 'most', @@max_connections, VERSION()" 2>&1 | awk '
                $1 == "Threads_connected" { open = $2 }
                $1 == "most" { sub(/[^0-9.].*/, "", $3); print "engine mysql up " open " " $2 " " $3 }
                /Too many connections/ { print "engine mysql full" }
                /ERROR 200[23]/ { print "engine mysql down" }'
            BASH,
    ];

    public function __construct(private readonly TeamNotifier $notifier, private readonly DatabaseHealth $health, private readonly QueryStats $queries, private readonly DatabaseIsolation $isolation) {}

    public function check(SSHConnection $connection): void
    {
        $server = $connection->server();
        $types = ManagedDatabase::query()->where('server_id', $server->getKey())->where('status', ManagedDatabase::READY)->whereIn('type', [DatabaseType::Postgresql, DatabaseType::Mysql])->distinct()->pluck('type')->all();

        $this->forget($server, $types);

        if ($types === []) {
            return;
        }

        $output = $connection->execute("cd /\n" . implode("\n", array_map(fn(DatabaseType $type): string => self::ASK[$type->value], $types)), sudo: true, timeout: self::SECONDS, record: false)->output;

        foreach ($types as $type) {
            if (preg_match('/^engine ' . $type->value . ' (up|full|down)(?: (\d+) (\d+)(?: ([\d.]+)\S*)?)?\s*$/m', $output, $said) === 1) {
                $this->judge($server, $type, $said[1], (int) ($said[2] ?? 0), (int) ($said[3] ?? 0), $said[4] ?? null);

                if ($said[1] === 'up') {
                    $this->settle($connection, $type);
                }
            }
        }

        if (in_array(DatabaseType::Mysql, $types, true) && MysqlVersions::fromOracle($server) && Cache::add("oracle-key:{$server->getKey()}", true, self::KEY_EVERY)) {
            rescue(fn() => $connection->execute(MysqlOracle::refreshKey(), sudo: true, timeout: self::SECONDS), report: false);
        }
    }

    /**
     * @param  list<DatabaseType>  $types
     */
    private function forget(Server $server, array $types): void
    {
        if (DatabaseEngine::query()->where('server_id', $server->getKey())->whereNotIn('type', $types)->whereNotNull('trouble')->update(self::CLEAR) > 0) {
            FleetChanged::forServer($server);
        }
    }

    private function settle(SSHConnection $connection, DatabaseType $type): void
    {
        $server = $connection->server();
        $engine = DatabaseEngine::of($server, $type);
        $restarts = $type !== DatabaseType::Postgresql || $engine->restarts_itself;

        if (($engine->isolated && $restarts) || !ManagedDatabase::query()->where('server_id', $server->getKey())->where('type', $type)->where('is_external', false)->exists() || !Cache::add("engine-settles:{$engine->getKey()}", true, self::SETTLE_EVERY)) {
            return;
        }

        if (!$engine->isolated) {
            $this->isolation->putUp($connection, $type);
            $engine->forceFill(['isolated' => true])->save();
        }

        if (!$restarts) {
            $this->keepRunning($connection);
            $engine->forceFill(['restarts_itself' => true])->save();
        }
    }

    private function keepRunning(SSHConnection $connection): void
    {
        $server = $connection->server();
        $folder = '/etc/systemd/system/' . (in_array($server->os_name, ['ubuntu', 'debian'], true) ? 'postgresql@' : 'postgresql') . '.service.d';
        $connection->execute('mkdir -p ' . escapeshellarg($folder), sudo: true)->throw();
        $connection->uploadContent(self::RESTARTS, "{$folder}/coresmith.conf");
        $connection->execute('chmod 644 ' . escapeshellarg("{$folder}/coresmith.conf") . ' && systemctl daemon-reload', sudo: true)->throw();
    }

    public function judge(Server $server, DatabaseType $type, string $state, int $open = 0, int $most = 0, ?string $version = null): void
    {
        $engine = DatabaseEngine::of($server, $type);

        if ($engine->changing()) {
            return;
        }

        $share = $state === 'full' ? 100 : ($most > 0 ? intdiv($open * 100, $most) : 0);
        $trouble = match (true) {
            $state === 'down' => DatabaseEngine::DOWN,
            $share >= self::CROWDED_PERCENT => DatabaseEngine::CROWDED,
            default => null,
        };
        $engine->forceFill([
            'connections' => $state === 'up' ? $open : null,
            'bad_checks' => match ($trouble) {
                null => 0,
                $engine->last_check => min(200, $engine->bad_checks + 1),
                default => 1,
            },
            'last_check' => $trouble,
            ...($version === null ? [] : ['version' => $version]),
        ])->save();
        $version === null || (new EngineUpgrade($engine))->caughtUp($version);

        if ($trouble === null) {
            if ($engine->trouble === DatabaseEngine::DOWN || ($engine->trouble !== null && $share < self::CALM_PERCENT)) {
                $this->end($server, $engine);
            }

            return;
        }

        if ($engine->trouble === DatabaseEngine::DOWN && $trouble === DatabaseEngine::CROWDED) {
            $this->end($server, $engine);
        } elseif ($engine->trouble !== $trouble && $engine->bad_checks >= ($trouble === DatabaseEngine::DOWN ? self::DOWN_CHECKS : self::CROWDED_CHECKS)) {
            $this->begin($server, $engine, $trouble, $open, $most);
        }
    }

    private function begin(Server $server, DatabaseEngine $engine, string $trouble, int $open, int $most): void
    {
        $engine->forceFill(['trouble' => $trouble, 'trouble_since' => now()])->save();
        activity()->performedOn($server)->withProperties(['engine' => $engine->name(), ...($trouble === DatabaseEngine::CROWDED ? ['open' => $open ?: null, 'most' => $most ?: null] : [])])->log($trouble === DatabaseEngine::DOWN ? 'engine_not_running' : 'engine_crowded');

        $this->tell($server, new EngineTroubleNotification($engine, $trouble, $open ?: null, $most ?: null));
    }

    private function end(Server $server, DatabaseEngine $engine): void
    {
        $was = (string) $engine->trouble;
        $since = $engine->trouble_since;
        $engine->forceFill(self::CLEAR)->save();

        if ($was === DatabaseEngine::DOWN) {
            ManagedDatabase::query()->where('server_id', $server->getKey())->where('type', $engine->type)->get()->each(function (ManagedDatabase $database): void {
                $this->health->forget($database);
                $this->queries->forget($database);
            });
            activity()->performedOn($server)->withProperties(['engine' => $engine->name()])->log('engine_running_again');
            $this->tell($server, new EngineRunningAgainNotification($engine, $since?->toImmutable()));
        } else {
            FleetChanged::forServer($server);
        }
    }

    private function tell(Server $server, Notification $notification): void
    {
        FleetChanged::forServer($server);

        try {
            $this->notifier->send($server->team, Preferences::SERVER_ALERTS, $notification, about: $server);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
