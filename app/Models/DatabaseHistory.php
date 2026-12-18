<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Enums\DatabaseType;
use App\Models\Concerns\IgnoresJsonKeyOrder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DatabaseHistory extends Model
{
    use HasFactory, HasUlids, IgnoresJsonKeyOrder;

    public const STARTING = 'starting';

    public const ON = 'on';

    public const STOPPING = 'stopping';

    public const FAILED = 'failed';

    public const DAYS = 7;

    protected $guarded = ['id'];

    public static function of(?Server $server, DatabaseType $type): ?self
    {
        return $server === null ? null : self::query()->where('server_id', $server->getKey())->where('type', $type)->first();
    }

    public function engine(): string
    {
        return DatabaseEngine::nameOn($this->server, $this->type);
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class)->withTrashed();
    }

    public function copies(): HasMany
    {
        return $this->hasMany(DatabaseHistoryCopy::class);
    }

    public function usable(): HasMany
    {
        return $this->copies()->usable()->where('bucket', $this->bucket);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => DatabaseType::class,
            'segment_bytes' => 'integer',
            'major' => 'integer',
            'trouble_since' => 'datetime',
            'told_at' => 'datetime',
            'checked_at' => 'datetime',
            'cleared_at' => 'datetime',
            'successors' => 'array',
        ];
    }
}
