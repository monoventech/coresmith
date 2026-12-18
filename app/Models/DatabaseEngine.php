<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Enums\DatabaseType;
use App\Models\Concerns\IgnoresJsonKeyOrder;
use App\Services\Database\EngineSettings;
use App\Services\Database\EngineUpgrade;
use App\Services\Database\MysqlDriver;
use App\Services\Database\MysqlVersions;
use App\Services\Database\PostgresVersions;
use Database\Factories\DatabaseEngineFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DatabaseEngine extends Model
{
    /** @use HasFactory<DatabaseEngineFactory> */
    use HasFactory, HasUlids, IgnoresJsonKeyOrder;

    public const GIVES_UP_MINUTES = 45;

    public const DOWN = 'down';

    public const CROWDED = 'crowded';

    protected $guarded = ['id'];

    protected $attributes = ['suggested' => true, 'bad_checks' => 0, 'restarts_itself' => false, 'isolated' => false];

    public static function of(Server $server, DatabaseType $type): self
    {
        return self::query()->firstOrCreate(['server_id' => $server->getKey(), 'type' => $type]);
    }

    /**
     * @param  iterable<string>  $servers
     * @return list<string>
     */
    public static function stoppedOn(iterable $servers): array
    {
        return self::query()->where('trouble', self::DOWN)->whereIn('server_id', $servers)->get()->map(fn(self $engine): string => $engine->key())->all();
    }

    public static function changingOn(Server $server, ?DatabaseType $type = null): ?self
    {
        return self::query()->where('server_id', $server->getKey())->when($type !== null, fn($query) => $query->where('type', $type))->get()->first(fn(self $engine): bool => $engine->changing());
    }

    public static function startOn(Server $server, ?int $major, DatabaseType $type = DatabaseType::Postgresql): void
    {
        if ($type === DatabaseType::Mysql) {
            if ($major !== null && MysqlVersions::canChangeOn($server)) {
                self::of($server, $type)->forceFill(['starts_on' => MysqlVersions::streamFor($server, $major) === null ? null : $major])->save();
            }

            return;
        }

        if ($major !== null && in_array($major, PostgresVersions::toStartOn($server), true)) {
            self::of($server, DatabaseType::Postgresql)->forceFill(['starts_on' => $major === PostgresVersions::usualOn($server) ? null : $major])->save();
        }
    }

    public static function nameOn(?Server $server, DatabaseType $type): string
    {
        return match (true) {
            $type === DatabaseType::Postgresql => 'PostgreSQL',
            MysqlDriver::isMariaDb($server?->os_name) => 'MariaDB',
            default => 'MySQL',
        };
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function name(): string
    {
        return self::nameOn($this->server, $this->type);
    }

    public function key(): string
    {
        return self::keyOf((string) $this->server_id, $this->type);
    }

    public static function keyOf(string $server, DatabaseType $type): string
    {
        return "{$server}:{$type->value}";
    }

    public function changing(): bool
    {
        return ($this->wanted !== null || $this->upgrading()) && $this->updated_at?->gt(now()->subMinutes(self::GIVES_UP_MINUTES)) === true;
    }

    public function upgrading(): bool
    {
        return (((array) $this->upgrade)['state'] ?? null) === EngineUpgrade::RUNNING;
    }

    public function settings(): ?EngineSettings
    {
        return $this->memory_mb === null || $this->max_connections === null ? null : new EngineSettings($this->memory_mb, $this->max_connections);
    }

    public function wantedSettings(): ?EngineSettings
    {
        return $this->wanted === null ? null : new EngineSettings((int) $this->wanted['memory_mb'], (int) $this->wanted['max_connections']);
    }

    public function ask(EngineSettings $settings, bool $suggested): void
    {
        $this->forceFill(['wanted' => ['memory_mb' => $settings->memoryMb, 'max_connections' => $settings->connections, 'suggested' => $suggested], 'error' => null])->save();
    }

    public function took(EngineSettings $settings, bool $suggested): void
    {
        $this->forceFill(['memory_mb' => $settings->memoryMb, 'max_connections' => $settings->connections, 'suggested' => $suggested, 'wanted' => null, 'error' => null])->save();
    }

    public function refused(string $error): void
    {
        $this->forceFill(['wanted' => null, 'error' => mb_substr($error, 0, 500)])->save();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => DatabaseType::class,
            'memory_mb' => 'integer',
            'max_connections' => 'integer',
            'suggested' => 'boolean',
            'wanted' => 'array',
            'connections' => 'integer',
            'bad_checks' => 'integer',
            'trouble_since' => 'datetime',
            'restarts_itself' => 'boolean',
            'isolated' => 'boolean',
            'starts_on' => 'integer',
            'upgrade' => 'array',
        ];
    }
}
