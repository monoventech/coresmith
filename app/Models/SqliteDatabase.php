<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Enums\DatabaseType;
use App\Enums\ServerStatus;
use App\Policies\ManagedDatabasePolicy;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

#[UsePolicy(ManagedDatabasePolicy::class)]
final class SqliteDatabase extends ManagedDatabase
{
    protected $attributes = ['host' => '127.0.0.1', 'port' => 0, 'type' => 'sqlite', 'status' => self::READY];

    protected static function booted(): void
    {
        self::addGlobalScope(self::ENGINE_SCOPE, fn(Builder $query) => $query->where($query->qualifyColumn('type'), DatabaseType::Sqlite->value));
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeBackedUp(Builder $query): void
    {
        $query->whereHas('application')
            ->whereHas('server', fn(Builder $server) => $server->where('status', ServerStatus::Active));
    }

    public function subject(): Model
    {
        return $this->application ?? $this;
    }

    /**
     * @return Collection<int, Application>
     */
    public function usedBy(): Collection
    {
        return $this->application()->get();
    }

    public function addedBy(User $user): bool
    {
        return $this->application?->addedBy($user) ?? false;
    }
}
