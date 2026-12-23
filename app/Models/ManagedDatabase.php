<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Casts\Vaulted;
use App\Enums\DatabaseType;
use App\Enums\RedisRole;
use App\Enums\ServerStatus;
use App\Jobs\KeepPool;
use App\Models\Concerns\IgnoresJsonKeyOrder;
use App\Models\Concerns\RecordsWhoAdded;
use App\Services\Database\MysqlVersions;
use App\Services\Database\PostgresVersions;
use App\Services\Database\RedisMemory;
use Database\Factories\ManagedDatabaseFactory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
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

    public const DOWN = 'down';

    public const AWAY = 'away';

    public const ENGINE_SCOPE = 'engine';

    protected $table = 'databases';

    protected $guarded = ['id'];

    protected $hidden = ['db_password'];

    protected $attributes = ['host' => '127.0.0.1'];

    protected static function booted(): void
    {
        static::deleted(fn(self $database) => $database->pool()->delete() > 0 && $database->server !== null && KeepPool::dispatch($database->server));
        static::addGlobalScope(self::ENGINE_SCOPE, fn(Builder $query) => $query->where($query->qualifyColumn('type'), '!=', DatabaseType::Sqlite->value));
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeBackedUp(Builder $query): void
    {
        $query->whereIn('type', [DatabaseType::Mysql, DatabaseType::Postgresql])
            ->where('status', self::READY)
            ->whereHas('server', fn(Builder $server) => $server->where('status', ServerStatus::Active));
    }

    public function backupExtension(): string
    {
        return $this->type === DatabaseType::Sqlite ? 'tar.gz' : 'sql.gz';
    }

    public function subject(): Model
    {
        return $this;
    }

    /**
     * @return Collection<int, Application>
     */
    public function usedBy(): Collection
    {
        return $this->applications()->with('team')->orderBy('name')->get();
    }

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
        return $this->belongsToMany(Application::class, 'application_database', 'database_id', 'application_id')->withTimestamps()->wherePivotNull('left_at');
    }

    public function leftBy(): BelongsToMany
    {
        return $this->belongsToMany(Application::class, 'application_database', 'database_id', 'application_id')->withTimestamps()->wherePivotNotNull('left_at');
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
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
        return $this->type !== DatabaseType::Sqlite && !$this->onSharedRedis();
    }

    public function takesBackups(): bool
    {
        return $this->type !== DatabaseType::Redis;
    }

    public function pool(): HasOne
    {
        return $this->hasOne(DatabasePool::class, 'database_id');
    }

    public function portForApps(): int
    {
        return $this->pool?->state === DatabasePool::ON ? DatabasePool::PORT : (int) $this->port;
    }

    public function savedQueries(): HasMany
    {
        return $this->hasMany(SavedQuery::class, 'database_id');
    }

    public function isTestCopy(): bool
    {
        return is_array($this->branch) && isset($this->branch['of']);
    }

    public function testCopySource(): ?self
    {
        return $this->isTestCopy() ? self::query()->where('team_id', $this->team_id)->find($this->branch['of']) : null;
    }

    /**
     * @return Collection<int, self>
     */
    public function testCopies(): Collection
    {
        return self::query()->where('team_id', $this->team_id)->where('branch->of', (string) $this->getKey())->orderBy('name')->get();
    }

    public function extraUsers(): HasMany
    {
        return $this->hasMany(DatabaseUser::class, 'database_id')->orderBy('name');
    }

    /**
     * @param  list<string>  $stopped
     * @param  list<string>  $away
     */
    public function standing(array $stopped, array $away = []): string
    {
        return match (true) {
            $this->status !== self::READY => (string) $this->status,
            in_array($this->server_id, $away, true) => self::AWAY,
            in_array(DatabaseEngine::keyOf((string) $this->server_id, $this->type), $stopped, true) => self::DOWN,
            default => self::READY,
        };
    }

    public function importsData(): bool
    {
        return in_array($this->type, [DatabaseType::Postgresql, DatabaseType::Mysql], true) && $this->status === self::READY;
    }

    public function tunable(): bool
    {
        return $this->importsData() && !$this->is_external;
    }

    public function replicates(): bool
    {
        return $this->versioned() || ($this->type === DatabaseType::Mysql && $this->tunable());
    }

    public function versioned(): bool
    {
        return $this->tunable() && $this->server !== null && match ($this->type) {
            DatabaseType::Postgresql => PostgresVersions::canChangeOn($this->server),
            DatabaseType::Mysql => MysqlVersions::canChangeOn($this->server),
            default => false,
        };
    }

    public function backupsInTrouble(): bool
    {
        $since = $this->backup_trouble_since;

        return $since !== null && ($this->last_backup_error !== null || $this->last_offsite_error !== null || $this->last_backup_at === null || $this->last_backup_at->lt($since));
    }

    public function restoring(): bool
    {
        return (((array) $this->restore)['state'] ?? null) === 'running' || (((array) $this->branch)['filling'] ?? false) === true;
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
            'branch' => 'array',
            'redis_role' => RedisRole::class,
            'redis_written_at' => 'datetime',
            'files' => 'array',
            'dropped_at' => 'datetime',
            'backups_kept_until' => 'datetime',
        ];
    }

    public function getRouteKey(): mixed
    {
        return $this->name ?? $this->getKey();
    }
}
