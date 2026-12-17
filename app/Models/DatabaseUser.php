<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Casts\Vaulted;
use App\Enums\DatabaseAccess;
use App\Models\Concerns\RecordsWhoAdded;
use Database\Factories\DatabaseUserFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DatabaseUser extends Model
{
    /** @use HasFactory<DatabaseUserFactory> */
    use HasFactory, HasUlids, RecordsWhoAdded;

    public const MOST = 10;

    public const RESERVED = ['postgres', 'root', 'mysql', 'mariadb', 'public', 'none', 'admin', 'coresmith', 'coresmith_pooler', 'current_user', 'session_user', 'current_role'];

    protected $guarded = ['id'];

    protected $hidden = ['password'];

    public function database(): BelongsTo
    {
        return $this->belongsTo(ManagedDatabase::class);
    }

    public static function takenOn(Server $server, string $name): bool
    {
        return self::query()->where('name', $name)->whereIn('database_id', ManagedDatabase::query()->where('server_id', $server->getKey())->select('id'))->exists()
            || ManagedDatabase::query()->where('server_id', $server->getKey())->where('db_user', $name)->exists();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access' => DatabaseAccess::class,
            'password' => Vaulted::class,
        ];
    }
}
