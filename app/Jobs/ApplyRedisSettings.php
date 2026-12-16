<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\DatabaseType;
use App\Enums\RedisRole;
use App\Enums\ServerStatus;
use App\Exceptions\RedisSettingsRefused;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\RedisInstance;
use App\Services\Database\RedisMemory;
use App\Services\Server\ServerReachability;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

final class ApplyRedisSettings implements ShouldQueue
{
    use Queueable;

    public const CATCH_UP_BATCH = 20;

    public const CATCH_UP_WAIT_SECONDS = 3600;

    public const MEASURED_AFTER_MINUTES = 3;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 120;

    /**
     * @param  array{max_memory_mb: int|null, redis_role: string|null, redis_written_at: string|null}|null  $previous
     */
    public function __construct(public readonly ManagedDatabase $database, public readonly ?array $previous = null)
    {
        $this->onQueue('server-tasks');
    }

    public static function followSize(Server $server): void
    {
        ManagedDatabase::query()
            ->where('server_id', $server->getKey())
            ->where('type', DatabaseType::Redis->value)
            ->where('port', '!=', ManagedDatabase::SHARED_REDIS_PORT)
            ->where('status', ManagedDatabase::READY)
            ->whereNull('max_memory_mb')
            ->get()
            ->each(fn(ManagedDatabase $database) => self::dispatch($database)->delay(now()->addMinutes(self::MEASURED_AFTER_MINUTES)));
    }

    public static function catchUp(): void
    {
        $queued = 0;
        $due = ManagedDatabase::query()
            ->where('type', DatabaseType::Redis->value)
            ->where('port', '!=', ManagedDatabase::SHARED_REDIS_PORT)
            ->where('status', ManagedDatabase::READY)
            ->whereNull('redis_written_at')
            ->whereNull('redis_error')
            ->whereHas('server', fn($server) => $server
                ->where('status', ServerStatus::Active->value)
                ->where('connection_failures', '<', ServerReachability::FAILURES_BEFORE_UNREACHABLE)
                ->whereNull('pending_host_key_fingerprint'))
            ->orderBy('id')
            ->lazy();

        foreach ($due as $database) {
            if ($queued >= self::CATCH_UP_BATCH) {
                return;
            }

            if (Cache::add('redis-settings-catch-up:' . $database->getKey(), true, self::CATCH_UP_WAIT_SECONDS)) {
                self::dispatch($database);
                $queued++;
            }
        }
    }

    public function handle(SSHConnectionManager $connections, RedisInstance $redis): void
    {
        $database = $this->database->fresh();

        if (!$database instanceof ManagedDatabase || !$database->ownsRedis() || !is_string($database->db_password) || $database->server === null) {
            return;
        }

        $lock = $database->credentialsLock();

        if (!$lock->get()) {
            return;
        }

        $server = $database->server;
        $port = (int) $database->port;
        $password = $database->db_password;

        try {
            $connection = $connections->for($server);
            $used = $redis->usedMb($connection, $port, $password);
            $memory = $database->redisMemoryMb();

            if ($used !== null && $used > $memory && $database->max_memory_mb !== null && $database->redisRole() === RedisRole::Mixed) {
                $this->refuse($database, $used, $memory);

                return;
            }

            if ($database->max_memory_mb === null) {
                if ($used === null) {
                    return;
                }

                $memory = max($memory, RedisMemory::roomFor($used));
            }

            $redis->apply($connection, $port, $password, $memory, $database->redisRole());

            $database->forceFill([
                'max_memory_mb' => $database->max_memory_mb === null && $memory !== $database->redisMemoryMb() ? $memory : $database->max_memory_mb,
                'redis_written_at' => now(),
                'redis_error' => null,
            ])->save();
        } catch (RedisSettingsRefused $e) {
            $database->forceFill(['redis_error' => Str::limit("Coresmith couldn't change Redis on {$server->name}. " . $e->getMessage(), 490)])->save();
        } catch (RuntimeException) {
            return;
        } finally {
            $connections->disconnect($server);
            $lock->release();
        }
    }

    private function refuse(ManagedDatabase $database, int $used, int $chosen): void
    {
        $previous = $this->previous ?? ['max_memory_mb' => null, 'redis_role' => $database->redis_role?->value, 'redis_written_at' => null];

        $database->forceFill([
            'max_memory_mb' => $previous['max_memory_mb'],
            'redis_role' => $previous['redis_role'],
            'redis_written_at' => $previous['redis_written_at'],
        ]);

        $database->forceFill([
            'redis_error' => "Redis holds {$used} MB now, more than the {$chosen} MB you chose, so Coresmith kept its limit at {$database->redisMemoryMb()} MB. Choose a higher limit, or clear keys it no longer needs, then save again.",
        ])->save();
    }
}
