<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Models\DatabaseReading;
use App\Models\ManagedDatabase;
use App\Services\SafeName;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

final class DatabaseNumbers
{
    public const EVERY_SECONDS = 300;

    public const READ_SECONDS = 20;

    public const SIZES_MINUTES = 59;

    public const DAYS = 7;

    public const LONGEST_GAP_SECONDS = 900;

    public const PRUNES_AT_ONCE = 5000;

    private const REDIS = <<<'BASH'
        cd /
        while read -r port password; do
            if [ -n "$password" ]; then export REDISCLI_AUTH="$password"; else unset REDISCLI_AUTH; fi
            timeout 5 redis-cli -p "$port" INFO 2>/dev/null < /dev/null | tr -d '\r' | awk -F: -v port="$port" '
                /^(used_memory|connected_clients|total_commands_processed|keyspace_hits|keyspace_misses):/ { print "numbers", port, $1, $2 }
                /^db[0-9]+:/ { split($2, part, /[=,]/); keys += part[2] }
                END { print "numbers", port, "keys", keys + 0 }'
        done
        BASH;

    public function __construct(private readonly PostgresDriver $postgres, private readonly MysqlDriver $mysql) {}

    public function take(SSHConnection $connection): void
    {
        $server = $connection->server();

        $key = "database-numbers:{$server->getKey()}";
        $slot = intdiv(now()->getTimestamp(), self::EVERY_SECONDS);

        if ((int) Cache::get($key) === $slot) {
            return;
        }

        Cache::put($key, $slot, self::EVERY_SECONDS * 2);

        $databases = ManagedDatabase::query()->where('server_id', $server->getKey())->where('status', ManagedDatabase::READY)->orderBy('id')->get();
        $rows = [];

        foreach ($databases->groupBy(fn(ManagedDatabase $database): string => $database->type->value) as $type => $group) {
            try {
                $read = match (DatabaseType::from((string) $type)) {
                    DatabaseType::Postgresql => $this->postgres($connection, $group),
                    DatabaseType::Mysql => $this->mysql($connection, $group),
                    DatabaseType::Redis => $this->redis($connection, $group),
                    default => [],
                };
            } catch (Throwable $e) {
                $e instanceof RuntimeException || report($e);

                continue;
            }

            foreach ($group as $database) {
                $counters = $read[(string) $database->getKey()] ?? null;

                if ($counters !== null) {
                    $rows[] = $this->row($database, $counters);
                }
            }
        }

        DatabaseReading::query()->insert($rows);
    }

    public function prune(): int
    {
        $cutoff = now()->subDays(self::DAYS);
        $deleted = 0;

        do {
            $batch = DatabaseReading::query()->where('at', '<', $cutoff)->limit(self::PRUNES_AT_ONCE)->delete();
            $deleted += $batch;
        } while ($batch > 0);

        return $deleted;
    }

    /**
     * @param  array{bytes: int|null, connections: int|null, keys: int|null, count: int, hits: int, misses: int}  $counters
     * @return array<string, mixed>
     */
    private function row(ManagedDatabase $database, array $counters): array
    {
        $key = 'database-counters:' . $database->getKey();
        $now = now();
        $before = Cache::get($key);
        Cache::put($key, ['at' => $now->getTimestamp(), 'count' => $counters['count'], 'hits' => $counters['hits'], 'misses' => $counters['misses']], self::LONGEST_GAP_SECONDS);
        $seconds = is_array($before) ? $now->getTimestamp() - (int) $before['at'] : 0;
        $counted = $seconds > 0 && $seconds <= self::LONGEST_GAP_SECONDS && $counters['count'] >= (int) $before['count'];
        $hits = $counted ? $counters['hits'] - (int) $before['hits'] : -1;
        $misses = $counted ? $counters['misses'] - (int) $before['misses'] : -1;
        $read = $hits >= 0 && $misses >= 0;

        return [
            'database_id' => $database->getKey(),
            'at' => $now->toDateTimeString(),
            'bytes' => $counters['bytes'],
            'connections' => $counters['connections'],
            'keys' => $counters['keys'],
            'per_second' => $counted ? round(($counters['count'] - (int) $before['count']) / $seconds, 2) : null,
            'hits' => $read ? $hits : null,
            'misses' => $read ? $misses : null,
        ];
    }

    /**
     * @param  Collection<int, ManagedDatabase>  $databases
     * @return array<string, array{bytes: int|null, connections: int|null, keys: int|null, count: int, hits: int, misses: int}>
     */
    private function postgres(SSHConnection $connection, Collection $databases): array
    {
        $names = $this->names($databases);
        $query = <<<SQL
            SELECT 'numbers ' || json_build_object('name', d.datname, 'bytes', pg_database_size(d.oid), 'open', s.numbackends, 'count', s.xact_commit + s.xact_rollback, 'hits', s.blks_hit, 'misses', s.blks_read)
            FROM pg_database d JOIN pg_stat_database s ON s.datid = d.oid WHERE d.datname IN ({$names})
            SQL;
        $output = $connection->execute($this->postgres->reader() . ' -Atq -c ' . escapeshellarg("SET statement_timeout = '15s'") . ' -c ' . escapeshellarg($query), sudo: true, timeout: self::READ_SECONDS, record: false)->output;
        preg_match_all('/^numbers (\{.+\})$/m', $output, $lines);
        $read = collect($lines[1])->map(fn(string $line): mixed => json_decode($line, true))->filter(fn(mixed $row): bool => is_array($row) && isset($row['name']))->keyBy('name');

        return $databases->filter(fn(ManagedDatabase $database): bool => $read->has((string) $database->name))->mapWithKeys(fn(ManagedDatabase $database): array => [(string) $database->getKey() => [
            'bytes' => (int) $read[$database->name]['bytes'],
            'connections' => (int) $read[$database->name]['open'],
            'keys' => null,
            'count' => (int) $read[$database->name]['count'],
            'hits' => (int) $read[$database->name]['hits'],
            'misses' => (int) $read[$database->name]['misses'],
        ]])->all();
    }

    /**
     * @param  Collection<int, ManagedDatabase>  $databases
     * @return array<string, array{bytes: int|null, connections: int|null, keys: int|null, count: int, hits: int, misses: int}>
     */
    private function mysql(SSHConnection $connection, Collection $databases): array
    {
        $names = $this->names($databases);
        $kept = 'database-sizes:' . $connection->server()->getKey();
        $sizes = Cache::get($kept);
        $measure = is_array($sizes) ? '' : <<<SQL
            /*!80000 SET SESSION information_schema_stats_expiry = 0 */;
            /*M!100100 SET STATEMENT max_statement_time = 15 FOR */ SELECT /*+ MAX_EXECUTION_TIME(15000) */ 'bytes', table_schema, COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema IN ({$names}) GROUP BY table_schema;
            SELECT 'read', 'all', 1;
            SQL;
        $query = <<<SQL
            SHOW GLOBAL STATUS WHERE Variable_name IN ('Questions', 'Innodb_buffer_pool_read_requests', 'Innodb_buffer_pool_reads');
            SELECT 'open', db, COUNT(*) FROM information_schema.processlist WHERE db IN ({$names}) GROUP BY db;
            {$measure}
            SQL;
        $output = $connection->execute($this->mysql->client() . ' -NB -e ' . escapeshellarg($query), sudo: true, timeout: self::READ_SECONDS, record: false)->output;
        $engine = [];
        $read = ['open' => [], 'bytes' => []];

        foreach (preg_split('/\r\n|\n|\r/', trim($output)) ?: [] as $line) {
            $cells = explode("\t", $line);
            count($cells) === 2 && $engine[strtolower($cells[0])] = (int) $cells[1];
            count($cells) === 3 && $read[$cells[0]][$cells[1]] = (int) $cells[2];
        }

        if (!isset($engine['questions'])) {
            return [];
        }

        if (!is_array($sizes)) {
            $sizes = isset($read['read']) ? $databases->mapWithKeys(fn(ManagedDatabase $database): array => [(string) $database->name => $read['bytes'][$database->name] ?? 0])->all() : [];
            Cache::put($kept, $sizes, now()->addMinutes(self::SIZES_MINUTES));
        }

        return $databases->mapWithKeys(fn(ManagedDatabase $database): array => [(string) $database->getKey() => [
            'bytes' => $sizes[$database->name] ?? null,
            'connections' => $read['open'][$database->name] ?? 0,
            'keys' => null,
            'count' => $engine['questions'],
            'hits' => max(0, ($engine['innodb_buffer_pool_read_requests'] ?? 0) - ($engine['innodb_buffer_pool_reads'] ?? 0)),
            'misses' => $engine['innodb_buffer_pool_reads'] ?? 0,
        ]])->all();
    }

    /**
     * @param  Collection<int, ManagedDatabase>  $databases
     * @return array<string, array{bytes: int|null, connections: int|null, keys: int|null, count: int, hits: int, misses: int}>
     */
    private function redis(SSHConnection $connection, Collection $databases): array
    {
        $asked = $databases->unique('port')->map(fn(ManagedDatabase $database): string => (int) $database->port . ' ' . ($database->onSharedRedis() ? '' : (string) $database->db_password))->implode("\n") . "\n";
        $output = $connection->executeWithInput('bash -c ' . escapeshellarg(self::REDIS), $asked, self::READ_SECONDS, sudo: true, record: false)->output;
        preg_match_all('/^numbers (\d+) (\w+) (\d+)$/m', $output, $lines, PREG_SET_ORDER);
        $read = [];

        foreach ($lines as [, $port, $name, $value]) {
            $read[(int) $port][$name] = (int) $value;
        }

        return $databases->filter(fn(ManagedDatabase $database): bool => isset($read[(int) $database->port]['used_memory'], $read[(int) $database->port]['total_commands_processed']))->mapWithKeys(fn(ManagedDatabase $database): array => [(string) $database->getKey() => [
            'bytes' => $read[(int) $database->port]['used_memory'],
            'connections' => max(0, ($read[(int) $database->port]['connected_clients'] ?? 1) - 1),
            'keys' => $read[(int) $database->port]['keys'] ?? 0,
            'count' => $read[(int) $database->port]['total_commands_processed'],
            'hits' => $read[(int) $database->port]['keyspace_hits'] ?? 0,
            'misses' => $read[(int) $database->port]['keyspace_misses'] ?? 0,
        ]])->all();
    }

    /**
     * @param  Collection<int, ManagedDatabase>  $databases
     */
    private function names(Collection $databases): string
    {
        return $databases->map(fn(ManagedDatabase $database): string => "'" . SafeName::assertDatabaseIdentifier((string) $database->name) . "'")->implode(', ');
    }
}
