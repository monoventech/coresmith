<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Casts\Vaulted;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApplicationBucket extends Model
{
    use HasUlids;

    protected $guarded = ['id'];

    protected $hidden = ['access_key_id', 'secret_access_key'];

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public static function defaultFolder(Application $application): string
    {
        return $application->slug . '-' . strtolower(substr((string) $application->getKey(), -6));
    }

    public function folder(Application $application, string $declared): string
    {
        $prefix = trim((string) $this->prefix, '/');

        return ($prefix === '' ? self::defaultFolder($application) : $prefix) . "/{$declared}/";
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_key_id' => Vaulted::class,
            'secret_access_key' => Vaulted::class,
        ];
    }
}
