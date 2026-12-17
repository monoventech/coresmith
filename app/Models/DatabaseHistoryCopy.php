<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Enums\DatabaseType;
use App\Models\Concerns\IgnoresJsonKeyOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DatabaseHistoryCopy extends Model
{
    use HasFactory, HasUlids, IgnoresJsonKeyOrder;

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    protected $guarded = ['id'];

    public function history(): BelongsTo
    {
        return $this->belongsTo(DatabaseHistory::class, 'database_history_id');
    }

    public function scopeUsable(Builder $query): void
    {
        $query->where('state', self::DONE)->whereNotNull('covers_until')->whereColumn('covers_until', '>=', 'taken_at');
    }

    public function roomToRebuild(): int
    {
        return (int) ($this->data_bytes * 1.15) + 1024 ** 3 + ($this->history->type === DatabaseType::Mysql ? $this->log_bytes : 0);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'major' => 'integer',
            'sizes' => 'array',
            'bytes' => 'integer',
            'data_bytes' => 'integer',
            'log_bytes' => 'integer',
            'taken_at' => 'datetime',
            'covers_until' => 'datetime',
        ];
    }
}
