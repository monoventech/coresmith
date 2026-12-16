<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Enums\AiRequestStatus;
use App\Enums\AiTask;
use App\Models\Concerns\IgnoresJsonKeyOrder;
use Database\Factories\AiRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class AiRequest extends Model
{
    /** @use HasFactory<AiRequestFactory> */
    use HasFactory, HasUlids, IgnoresJsonKeyOrder, MassPrunable;

    protected $guarded = ['id'];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeForSubject(Builder $query, Model $subject, AiTask $task): void
    {
        $query->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey())
            ->where('task', $task->value);
    }

    /**
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->where('created_at', '<', now()->subMonths(13))
            ->orWhereDoesntHaveMorph('subject', [Deployment::class, Application::class, Server::class, ManagedDatabase::class]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'task' => AiTask::class,
            'status' => AiRequestStatus::class,
            'input' => 'array',
            'answer' => 'array',
            'attempts' => 'array',
        ];
    }
}
