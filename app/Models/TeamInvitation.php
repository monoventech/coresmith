<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Enums\TeamRole;
use Database\Factories\TeamInvitationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;

class TeamInvitation extends Model
{
    /** @use HasFactory<TeamInvitationFactory> */
    use HasFactory, HasUlids;

    public const VALID_DAYS = 7;

    public const TOKEN_LENGTH = 20;

    protected $fillable = ['team_id', 'email', 'role', 'token_hash', 'link_offered', 'invited_by', 'expires_at', 'accepted_at', 'sees_everything'];

    protected $hidden = ['token_hash'];

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function usable(string $token): ?self
    {
        return self::query()->open()->where('token_hash', self::hash($token))->whereHas('team')->with(['team', 'inviter'])->first();
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function isFor(User $user): bool
    {
        return Str::lower(trim((string) $user->email)) === $this->email;
    }

    public function scopePending(Builder $query): void
    {
        $query->whereNull('accepted_at')->where('expires_at', '>', now());
    }

    public function scopeOpen(Builder $query): void
    {
        $query->pending()->whereExists(fn(QueryBuilder $sender) => $sender->selectRaw('1')
            ->from('team_user')
            ->whereColumn('team_user.team_id', $query->qualifyColumn('team_id'))
            ->whereColumn('team_user.user_id', $query->qualifyColumn('invited_by'))
            ->whereIn('team_user.role', TeamRole::inviting())
            ->where(fn(QueryBuilder $grants) => $grants
                ->where('team_user.role', TeamRole::Owner->value)
                ->orWhere(fn(QueryBuilder $admin) => $admin
                    ->where($query->qualifyColumn('role'), '!=', TeamRole::Owner->value)
                    ->where(fn(QueryBuilder $sees) => $sees->where($query->qualifyColumn('sees_everything'), false)->orWhere('team_user.sees_everything', true)))));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => TeamRole::class,
            'sees_everything' => 'boolean',
            'link_offered' => 'boolean',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }
}
