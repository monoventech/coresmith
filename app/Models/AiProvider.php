<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Casts\Vaulted;
use App\Enums\AiProviderType;
use App\Models\Concerns\IgnoresJsonKeyOrder;
use Database\Factories\AiProviderFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class AiProvider extends Model
{
    /** @use HasFactory<AiProviderFactory> */
    use HasFactory, HasUlids, IgnoresJsonKeyOrder, SoftDeletes;

    protected $guarded = ['id'];

    protected $hidden = ['api_key'];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function isRefused(): bool
    {
        return $this->refused_at !== null;
    }

    protected static function booted(): void
    {
        static::saving(function (AiProvider $provider): void {
            if ($provider->isDirty('api_key')) {
                $key = $provider->api_key;
                $provider->key_hint = $key === null || $key === '' ? null : substr($key, -4);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => AiProviderType::class,
            'api_key' => Vaulted::class,
            'models' => 'array',
            'checked_at' => 'datetime',
            'refused_at' => 'datetime',
        ];
    }
}
