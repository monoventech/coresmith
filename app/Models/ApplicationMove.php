<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\IgnoresJsonKeyOrder;
use Database\Factories\ApplicationMoveFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApplicationMove extends Model
{
    /** @use HasFactory<ApplicationMoveFactory> */
    use HasFactory, HasUlids, IgnoresJsonKeyOrder;

    public const COPYING = 'copying';

    public const DEPLOYING = 'deploying';

    public const CUT_OVER = 'cut_over';

    public const FINISHED = 'finished';

    public const CANCELLED = 'cancelled';

    public const FAILED = 'failed';

    public const BEFORE_CUT_OVER = [self::COPYING, self::DEPLOYING];

    public const ACTIVE = [self::COPYING, self::DEPLOYING, self::CUT_OVER];

    protected $fillable = ['application_id', 'team_id', 'from_server_id', 'to_server_id', 'user_id', 'deployment_id', 'state', 'snapshot', 'notes', 'failure', 'cut_over_at', 'finished_at'];

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class)->withTrashed();
    }

    public function fromServer(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'from_server_id')->withTrashed();
    }

    public function toServer(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'to_server_id')->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereIn('state', self::ACTIVE);
    }

    public function active(): bool
    {
        return in_array($this->state, self::ACTIVE, true);
    }

    public function deploying(): bool
    {
        return in_array($this->state, self::BEFORE_CUT_OVER, true);
    }

    public function copying(): bool
    {
        return $this->state === self::COPYING;
    }

    public function was(string $key): mixed
    {
        return ((array) $this->snapshot)[$key] ?? null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'notes' => 'array',
            'cut_over_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
