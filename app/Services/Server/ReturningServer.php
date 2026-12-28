<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Server;

use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Service;
use App\Services\Server\Audit\ServerAudit;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ReturningServer
{
    /** @var array<string, array<string, list<string>|null>> */
    public const FOLLOWS = [
        'applications' => ['server_id' => ['slug']],
        'databases' => ['server_id' => ['type', 'name']],
        'database_engines' => ['server_id' => ['type']],
        'encore_brokers' => ['server_id' => [['port'], ['repository', 'branch']]],
        'database_histories' => ['server_id' => []],
        'database_replicas' => ['server_id' => ['type'], 'replica_server_id' => ['type']],
        'services' => ['server_id' => ['slug']],
        'access_grants' => ['server_id' => ['user_id']],
        'server_monitors' => ['server_id' => ['kind']],
        'server_tunnels' => ['server_id' => []],
        'server_front_doors' => ['server_id' => [], 'door_server_id' => null],
        'server_links' => ['database_server_id' => ['app_server_id'], 'app_server_id' => ['database_server_id']],
        'application_moves' => ['from_server_id' => null, 'to_server_id' => null],
        'deployments' => ['server_id' => null],
        'monitor_alerts' => ['server_id' => null],
        'server_metrics' => ['server_id' => null],
        'terminal_sessions' => ['server_id' => null],
    ];

    private const KINDS = [
        'applications' => [Application::class, 'app'],
        'databases' => [ManagedDatabase::class, 'database'],
        'services' => [Service::class, 'service'],
    ];

    /**
     * @return Collection<int, Server>
     */
    public function earlier(Server $server): Collection
    {
        return Server::onlyTrashed()
            ->where('team_id', $server->team_id)
            ->where('runs_coresmith', (bool) $server->runs_coresmith)
            ->latest('deleted_at')
            ->get()
            ->filter(fn(Server $earlier): bool => $this->sameMachine($earlier, $server))
            ->values();
    }

    /**
     * @param  Collection<int, Server>  $servers
     * @return array<string, int>
     */
    public function holds(Collection $servers): array
    {
        $counts = [];

        foreach (self::KINDS as $table => [$model]) {
            $counts[$table] = $model::query()->whereIn('server_id', $servers->modelKeys())->get(['id', ...self::FOLLOWS[$table]['server_id']])->unique(self::FOLLOWS[$table]['server_id'])->count();
        }

        return $counts;
    }

    /**
     * @return array<string, int>
     */
    public function bringBack(Server $server): array
    {
        $ids = ServerAudit::returning($server);
        $earlier = $ids === [] ? new Collection : Server::onlyTrashed()->where('team_id', $server->team_id)->whereKey($ids)->latest('deleted_at')->get();

        if ($earlier->isEmpty()) {
            return [];
        }

        $here = new Collection([$server]);
        $before = $this->holds($here);

        DB::transaction(function () use ($earlier, $server): void {
            foreach ($earlier as $each) {
                foreach (self::FOLLOWS as $table => $columns) {
                    foreach ($columns as $column => $once) {
                        $this->follow($table, $column, $once, (string) $each->getKey(), (string) $server->getKey());
                    }
                }

                if ($server->link_address === null && $each->link_address !== null) {
                    $link = $each->only(['link_address', 'link_key']);
                    $each->forceFill(array_fill_keys(array_keys($link), null))->save();
                    $server->forceFill($link);
                }

                $server->fill([
                    'tags' => $server->tags === [] ? $each->tags : $server->tags,
                    'region' => $server->region ?? $each->region,
                    'installed_runtimes' => $server->installed_runtimes ?: $each->installed_runtimes,
                    'meta' => [...Arr::only((array) $each->meta, ['installed_databases']), ...(array) $server->meta],
                ]);
            }

            $server->save();
        });

        $back = [];

        foreach ($this->holds($here) as $kind => $count) {
            $back[$kind] = $count - $before[$kind];
        }

        activity()->performedOn($server)->withProperties($back)->log('server_returned');

        return $back;
    }

    /**
     * @param  array<string, int>  $counts
     */
    public static function describe(array $counts): ?string
    {
        $parts = [];

        foreach (self::KINDS as $kind => [, $word]) {
            if (($counts[$kind] ?? 0) > 0) {
                $parts[] = $counts[$kind] . ' ' . Str::plural($word, $counts[$kind]);
            }
        }

        return $parts === [] ? null : Arr::join($parts, ', ', ' and ');
    }

    private function sameMachine(Server $earlier, Server $server): bool
    {
        $key = (string) $server->host_key_fingerprint;

        return ($key !== '' && $key === $earlier->host_key_fingerprint)
            || ($earlier->ssh_port === $server->ssh_port && $earlier->hasAddress((string) $server->ip_address));
    }

    /**
     * @param  list<string>|null  $once
     */
    /**
     * @param  list<string>|list<list<string>>|null  $once
     */
    private function follow(string $table, string $column, ?array $once, string $from, string $to): void
    {
        if ($once === null) {
            DB::table($table)->where($column, $from)->update([$column => $to]);

            return;
        }

        $keys = is_array($once[0] ?? null) ? $once : [$once];
        $columns = array_values(array_unique(array_merge(...$keys)));
        $names = fn(object $row): array => array_map(fn(array $key): string => implode('|', array_map(fn(string $each): string => (string) $row->{$each}, $key)), $keys);
        $held = DB::table($table)->where($column, $to)->get(['id', ...$columns])->flatMap($names);
        $free = DB::table($table)->where($column, $from)->get(['id', ...$columns])->unique(fn(object $row): string => implode('#', $names($row)))->reject(fn(object $row): bool => array_intersect($names($row), $held->all()) !== []);

        DB::table($table)->whereIn('id', $free->pluck('id'))->update([$column => $to]);
    }
}
