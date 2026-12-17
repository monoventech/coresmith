<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Casts\Vaulted;
use App\Enums\DatabaseType;
use App\Models\Concerns\IgnoresJsonKeyOrder;
use Database\Factories\DatabaseReplicaFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DatabaseReplica extends Model
{
    /** @use HasFactory<DatabaseReplicaFactory> */
    use HasFactory, HasUlids, IgnoresJsonKeyOrder;

    public const STARTING = 'starting';

    public const COPYING = 'copying';

    public const FOLLOWING = 'following';

    public const SWITCHING = 'switching';

    public const RETURNING = 'returning';

    public const STOPPING = 'stopping';

    public const FAILED = 'failed';

    public const LEFT = 'left';

    public const CHANGING = [self::STARTING, self::COPYING, self::SWITCHING, self::STOPPING];

    public const PASSWORD = '/^[A-Za-z0-9]{20,64}$/D';

    public const GIVES_UP_MINUTES = 50;

    protected $guarded = ['id'];

    protected $hidden = ['password'];

    public static function of(?Server $server, DatabaseType $type): ?self
    {
        return $server === null ? null : self::query()->where('server_id', $server->getKey())->where('type', $type)->where('state', '!=', self::LEFT)->first();
    }

    public static function heldBy(?Server $server, DatabaseType $type): ?self
    {
        return $server === null ? null : self::query()->where('replica_server_id', $server->getKey())->where('type', $type)->first();
    }

    public static function refusesNew(?Server $server, DatabaseType $type): ?string
    {
        $held = self::heldBy($server, $type);

        return match (true) {
            $held === null => null,
            $held->state === self::LEFT => "{$server?->name} {$held->holding()}. Try again in a few minutes.",
            default => "{$server?->name} {$held->holding()}. Create the database on {$held->server?->name} instead.",
        };
    }

    public static function waitsFor(Server $server, ?DatabaseType $type = null): ?string
    {
        $servers = self::query()->where('server_id', $server->getKey())->where('state', self::FOLLOWING)->when($type !== null, fn(Builder $query) => $query->where('type', $type))->with(['server', 'replicaServer'])->orderBy('type')->get()->groupBy('replica_server_id');

        return $servers->isEmpty() ? null : $servers->map(fn(Collection $held): string => "{$held->first()->replicaServer?->name} has a replica of its " . $held->map(fn(self $replica): string => $replica->engine())->join(' and ') . ' databases.')->join(' ') . ' Open one of them to switch to it.';
    }

    public function scopeTouching(Builder $query, Server $server): void
    {
        $query->where(fn(Builder $either) => $either->where('server_id', $server->getKey())->orWhere('replica_server_id', $server->getKey()));
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class)->withTrashed();
    }

    public function replicaServer(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'replica_server_id')->withTrashed();
    }

    public function engine(): string
    {
        return DatabaseEngine::nameOn($this->server, $this->type);
    }

    public function holding(): string
    {
        return $this->state === self::LEFT
            ? "still has an old copy of {$this->server?->name}'s databases, which Coresmith clears once it answers"
            : "holds the replica of {$this->engine()} on {$this->server?->name}";
    }

    public function down(): bool
    {
        return $this->server?->unreachable_since !== null
            || DatabaseEngine::query()->where('server_id', $this->server_id)->where('type', $this->type)->where('trouble', DatabaseEngine::DOWN)->exists();
    }

    public function leftBehind(): bool
    {
        return $this->switched_at !== null && ($this->copied_at === null || $this->copied_at->lt($this->switched_at));
    }

    public function busy(): bool
    {
        return in_array($this->state, [self::STARTING, self::SWITCHING, self::STOPPING], true) && $this->updated_at?->gt(now()->subMinutes(self::GIVES_UP_MINUTES)) === true;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => DatabaseType::class,
            'password' => Vaulted::class,
            'major' => 'integer',
            'bytes' => 'integer',
            'copied' => 'integer',
            'behind' => 'integer',
            'current_until' => 'datetime',
            'copied_at' => 'datetime',
            'checked_at' => 'datetime',
            'trouble_since' => 'datetime',
            'told_at' => 'datetime',
            'switch' => 'array',
            'switched_at' => 'datetime',
        ];
    }
}
