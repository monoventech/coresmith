<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Casts\Vaulted;
use App\Models\Concerns\RecordsWhoAdded;
use Database\Factories\SavedQueryFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SavedQuery extends Model
{
    /** @use HasFactory<SavedQueryFactory> */
    use HasFactory, HasUlids, RecordsWhoAdded;

    public const MOST = 50;

    public const LONGEST_NAME = 80;

    public const LONGEST = 20_000;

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
        return ['sql' => Vaulted::class];
    }
}
