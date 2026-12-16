<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;

final readonly class EngineSettings
{
    public const SMALLEST_MB = 128;

    public const MYSQL_STEP_MB = 128;

    public const FEWEST = 20;

    public const SUGGESTED_SHARE = 8;

    public const LARGEST_SHARE = 2;

    private const MARIADB_LEAVES_OUT = [
        'accounts_size', 'hosts_size', 'users_size', 'session_connect_attrs_size',
        'events_statements_history_size', 'events_statements_history_long_size', 'events_stages_history_size', 'events_stages_history_long_size',
        'events_transactions_history_size', 'events_transactions_history_long_size', 'events_waits_history_size', 'events_waits_history_long_size',
        'max_cond_classes', 'max_file_classes', 'max_memory_classes', 'max_mutex_classes', 'max_rwlock_classes', 'max_socket_classes', 'max_stage_classes',
        'max_index_stat', 'max_metadata_locks', 'max_prepared_statements_instances', 'max_program_instances', 'max_table_handles', 'max_table_instances', 'max_table_lock_stat',
    ];

    public function __construct(public int $memoryMb, public int $connections) {}

    public static function suggested(DatabaseType $type, int $serverMb): self
    {
        return new self(max(self::SMALLEST_MB, intdiv(self::wholeGb($serverMb) * 1024, self::SUGGESTED_SHARE)), self::usualConnections($type));
    }

    public static function largest(int $serverMb): int
    {
        return intdiv(self::wholeGb($serverMb) * 1024, self::LARGEST_SHARE);
    }

    public static function most(int $serverMb): int
    {
        return max(200, min(1000, self::wholeGb($serverMb) * 100));
    }

    public static function usualConnections(DatabaseType $type): int
    {
        return $type === DatabaseType::Postgresql ? 100 : 151;
    }

    private static function wholeGb(int $serverMb): int
    {
        return max(1, intdiv($serverMb + 1023, 1024));
    }

    public function fitting(int $serverMb): self
    {
        return new self(min($this->memoryMb, self::largest($serverMb)), $this->connections);
    }

    public function is(?self $other): bool
    {
        return $other !== null && $other->memoryMb === $this->memoryMb && $other->connections === $this->connections;
    }

    /**
     * @return array<string, string>
     */
    public function postgres(int $serverMb): array
    {
        return [
            'shared_buffers' => "{$this->memoryMb}MB",
            'max_connections' => (string) $this->connections,
            'effective_cache_size' => max($this->memoryMb, intdiv($serverMb, 2)) . 'MB',
            'work_mem' => max(4, min(64, intdiv($serverMb, 4 * $this->connections))) . 'MB',
            'maintenance_work_mem' => max(64, min(1024, intdiv($serverMb, 32))) . 'MB',
        ];
    }

    public function mysql(bool $mariaDb): string
    {
        $lean = $mariaDb ? implode('', array_map(fn(string $size): string => "loose-performance_schema_{$size} = 0\n", self::MARIADB_LEAVES_OUT)) : '';

        return "[mysqld]\ninnodb_buffer_pool_size = {$this->memoryMb}M\nmax_connections = {$this->connections}\nperformance_schema = ON\n{$lean}";
    }
}
