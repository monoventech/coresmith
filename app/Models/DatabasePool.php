<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Enums\PoolMode;
use Database\Factories\DatabasePoolFactory;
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

    protected $guarded = ['id'];

    public function database(): BelongsTo
    {
        return $this->belongsTo(ManagedDatabase::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['mode' => PoolMode::class, 'switched_at' => 'datetime'];
    }
}
