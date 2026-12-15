<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Casts\Vaulted;
use App\Enums\ServiceKind;
use App\Enums\ServiceStatus;
use App\Models\Concerns\IgnoresJsonKeyOrder;
use App\Models\Concerns\RecordsWhoAdded;
use App\Services\SafeName;
use Database\Factories\ServiceFactory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;

class Service extends Model
{
    /** @use HasFactory<ServiceFactory> */
    use HasFactory, HasUlids, IgnoresJsonKeyOrder, RecordsWhoAdded, SoftDeletes;

    public const USER_PREFIX = 'coresmith-svc-';

    public const MAX_SLUG_LENGTH = 32 - 14;

    public const LOCK_SECONDS = 900;

    public const DOWN = ['failed', 'inactive'];

    public const STUCK_MINUTES = 25;

    protected $guarded = ['id'];

    protected $hidden = ['variables'];

    protected static function booted(): void
    {
        static::creating(function (self $service): void {
            $service->marker ??= (string) $service->getKey();
        });

        static::saving(function (self $service): void {
            SafeName::assertSlug($service->slug);
            SafeName::assertSystemUser($service->system_user);

            if ($service->folder !== null) {
                SafeName::assertRelativePath($service->folder);
            }
        });
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function unit(): string
    {
        return self::USER_PREFIX . SafeName::assertSlug($this->slug);
    }

    public function home(): string
    {
        return '/home/' . SafeName::assertSystemUser($this->system_user);
    }

    public function restartsToday(): int
    {
        $since = now()->getTimestamp() - AppProcess::DAY_SECONDS;

        return count(array_filter((array) $this->restart_times, fn(mixed $time): bool => (int) $time > $since));
    }

    public function isDown(): bool
    {
        return in_array($this->active_state, self::DOWN, true);
    }

    public function isStuck(): bool
    {
        return in_array($this->status, [ServiceStatus::Installing, ServiceStatus::Removing], true) && $this->updated_at?->lt(now()->subMinutes(self::STUCK_MINUTES)) === true;
    }

    public function forgetTrouble(): self
    {
        return $this->forceFill(['restart_times' => [], 'trouble_since' => null]);
    }

    public function changeLock(): Lock
    {
        return Cache::lock('service-change:' . $this->getKey(), self::LOCK_SECONDS);
    }

    public function getRouteKey(): mixed
    {
        return $this->slug ?? $this->getKey();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ServiceKind::class,
            'status' => ServiceStatus::class,
            'variables' => Vaulted::class,
            'local_network' => 'boolean',
            'wanted' => 'boolean',
            'awaits_sign_in' => 'boolean',
            'memory_mb' => 'integer',
            'memory_bytes' => 'integer',
            'restarts' => 'integer',
            'restart_times' => 'array',
            'started_at' => 'datetime',
            'read_at' => 'datetime',
            'trouble_since' => 'datetime',
            'alerted_at' => 'datetime',
        ];
    }
}
