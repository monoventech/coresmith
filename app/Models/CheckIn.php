<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Casts\Vaulted;
use App\Models\Concerns\RecordsWhoAdded;
use Database\Factories\CheckInFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class CheckIn extends Model
{
    /** @use HasFactory<CheckInFactory> */
    use HasFactory, HasUlids, RecordsWhoAdded;

    public const TOKEN_LENGTH = 40;

    protected $guarded = ['id'];

    protected $hidden = ['token', 'token_hash'];

    /**
     * @return array{token: string, token_hash: string}
     */
    public static function freshToken(): array
    {
        $token = Str::random(self::TOKEN_LENGTH);

        return ['token' => $token, 'token_hash' => self::hash($token)];
    }

    public static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'token' => Vaulted::class,
            'quiet_after_minutes' => 'integer',
            'only_creator' => 'boolean',
            'paused' => 'boolean',
            'last_at' => 'datetime',
            'quiet_since' => 'datetime',
        ];
    }
}
