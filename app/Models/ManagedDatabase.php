<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Casts\Vaulted;
use App\Enums\DatabaseType;
use App\Enums\RedisRole;
use App\Models\Concerns\IgnoresJsonKeyOrder;
use App\Models\Concerns\RecordsWhoAdded;
use App\Services\Database\RedisMemory;
use Database\Factories\ManagedDatabaseFactory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;

class ManagedDatabase extends Model
{
    /** @use HasFactory<ManagedDatabaseFactory> */
    use HasFactory, HasUlids, IgnoresJsonKeyOrder, RecordsWhoAdded, SoftDeletes;

    public const CREDENTIALS_LOCK_SECONDS = 1320;

    public const SHARED_REDIS_PORT = 6379;

    public const READY = 'active';

    public const CREATING = 'creating';

    public const FAILED = 'failed';

    protected $table = 'databases';

    protected $guarded = ['id'];

    protected $hidden = ['db_password'];

    protected $attributes = ['host' => '127.0.0.1'];

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function applications(): BelongsToMany
    {
        return $this->belongsToMany(Application::class, 'application_database', 'database_id', 'application_id')->withTimestamps();
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function onSharedRedis(): bool
    {
        return $this->type === DatabaseType::Redis && (int) $this->port === self::SHARED_REDIS_PORT;
    }

    public function ownsRedis(): bool
    {
        return $this->type === DatabaseType::Redis && !$this->onSharedRedis();
    }

    public function redisRole(): RedisRole
    {
        return $this->redis_role instanceof RedisRole ? $this->redis_role : RedisRole::Mixed;
    }

    public function redisMemoryMb(): int
    {
        return $this->max_memory_mb === null ? RedisMemory::defaultFor($this->server) : (int) $this->max_memory_mb;
    }

    public function hasPassword(): bool
    {
        return !$this->onSharedRedis();
    }

    public function takesBackups(): bool
    {
        return $this->type !== DatabaseType::Redis;
    }

    public function backupsInTrouble(): bool
    {
        $since = $this->backup_trouble_since;

        return $since !== null && ($this->last_backup_error !== null || $this->last_offsite_error !== null || $this->last_backup_at === null || $this->last_backup_at->lt($since));
    }

    public function restoring(): bool
    {
        return (((array) $this->restore)['state'] ?? null) === 'running';
    }

    public function credentialsLock(): Lock
    {
        return Cache::lock('database-credentials:' . $this->getKey(), self::CREDENTIALS_LOCK_SECONDS);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'db_password' => Vaulted::class,
            'type' => DatabaseType::class,
            'extensions' => 'array',
            'is_external' => 'boolean',
            'last_offsite_at' => 'datetime',
            'last_backup_at' => 'datetime',
            'backup_trouble_since' => 'datetime',
            'credentials_shown_at' => 'datetime',
            'restore' => 'array',
            'redis_role' => RedisRole::class,
            'redis_written_at' => 'datetime',
        ];
    }

    public function getRouteKey(): mixed
    {
        return $this->name ?? $this->getKey();
    }
}
