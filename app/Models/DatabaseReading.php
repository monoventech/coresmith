<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DatabaseReading extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $guarded = ['id'];

    public function database(): BelongsTo
    {
        return $this->belongsTo(ManagedDatabase::class, 'database_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'at' => 'datetime',
            'bytes' => 'integer',
            'connections' => 'integer',
            'keys' => 'integer',
            'per_second' => 'float',
            'hits' => 'integer',
            'misses' => 'integer',
        ];
    }
}
