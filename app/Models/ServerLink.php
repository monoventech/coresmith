<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServerLink extends Model
{
    use HasFactory, HasUlids;

    public const LINKING = 'linking';

    public const LINKED = 'linked';

    public const FAILED = 'failed';

    public const PORT = 51872;

    protected $fillable = ['database_server_id', 'app_server_id', 'state', 'error', 'linked_at', 'checked_at'];

    public function databaseServer(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'database_server_id');
    }

    public function appServer(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'app_server_id');
    }

    public function scopeOf(Builder $query, Server $server): void
    {
        $query->where(fn(Builder $either) => $either->where('database_server_id', $server->getKey())->orWhere('app_server_id', $server->getKey()));
    }

    public static function between(Server $databases, Server $apps): ?self
    {
        return self::query()->where('database_server_id', $databases->getKey())->where('app_server_id', $apps->getKey())->first();
    }

    public static function refusal(Server $server): ?string
    {
        $link = self::query()->where('database_server_id', $server->getKey())->whereHas('appServer')->with('appServer')->first();

        return $link === null ? null : "Apps on {$link->appServer->name} use a database on {$server->name}. Connect them to another one first.";
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['linked_at' => 'datetime', 'checked_at' => 'datetime'];
    }
}
