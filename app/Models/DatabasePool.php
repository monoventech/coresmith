<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Enums\PoolMode;
use Database\Factories\DatabasePoolFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DatabasePool extends Model
{
    /** @use HasFactory<DatabasePoolFactory> */
    use HasFactory, HasUlids;

    public const PORT = 6432;

    public const STARTING = 'starting';

    public const ON = 'on';

    public const FAILED = 'failed';

    public const ENDING = 'ending';

    public const RUNNING = [self::ON, self::ENDING];

    public const GIVES_UP_MINUTES = 45;

    protected $guarded = ['id'];

    protected $attributes = ['changing' => false, 'told' => false];

    /**
     * @return Builder<self>
     */
    public static function onServer(Server $server): Builder
    {
        return self::query()->with('database')->whereHas('database', fn(Builder $databases) => $databases->where('server_id', $server->getKey()))->orderBy('id');
    }

    public function running(): bool
    {
        return in_array($this->state, self::RUNNING, true);
    }

    public function busy(): bool
    {
        return ($this->changing || $this->state === self::STARTING) && $this->updated_at?->gt(now()->subMinutes(self::GIVES_UP_MINUTES)) === true;
    }

    public function stuck(): bool
    {
        return $this->state === self::STARTING && !$this->busy();
    }

    public function database(): BelongsTo
    {
        return $this->belongsTo(ManagedDatabase::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['mode' => PoolMode::class, 'switched_at' => 'datetime', 'down_since' => 'datetime', 'changing' => 'boolean', 'told' => 'boolean'];
    }
}
