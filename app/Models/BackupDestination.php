<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Casts\Vaulted;
use App\Enums\PlanFeature;
use App\Services\Billing\BillingStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BackupDestination extends Model
{
    public const DAILY = 'daily';

    public const HOURLY = 'hourly';

    use HasFactory, HasUlids;

    protected $guarded = ['id'];

    protected $hidden = ['access_key_id', 'secret_access_key'];

    public static function forCoresmith(): ?self
    {
        return self::query()->whereNull('team_id')->first();
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function runsHourly(BillingStatus $status): bool
    {
        return $this->frequency === self::HOURLY && $status->allows(PlanFeature::HourlyBackups);
    }

    protected function casts(): array
    {
        return [
            'access_key_id' => Vaulted::class,
            'secret_access_key' => Vaulted::class,
            'path_style' => 'boolean',
            'keep_days' => 'integer',
            'last_run_at' => 'datetime',
        ];
    }
}
