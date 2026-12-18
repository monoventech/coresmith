<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Models;

use App\Casts\Vaulted;
use App\Enums\ServerStatus;
use App\Models\Concerns\HasHandle;
use App\Models\Concerns\IgnoresJsonKeyOrder;
use App\Models\Concerns\RecordsWhoAdded;
use App\Services\Cloud\Tasks\CloudTask;
use App\Services\Runtime\AsdfManager;
use App\Services\Server\SecurityHardening;
use Database\Factories\ServerFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Server extends Model
{
    /** @use HasFactory<ServerFactory> */
    use HasFactory, HasHandle, HasUlids, IgnoresJsonKeyOrder, RecordsWhoAdded, SoftDeletes {
        HasHandle::resolveRouteBindingQuery insteadof HasUlids;
    }

    protected $guarded = ['id'];

    protected $hidden = ['ssh_private_key'];

    protected static function booted(): void
    {
        static::deleted(fn(self $server) => MonitorAlert::closeAllFor($server));
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function cloudProvider(): BelongsTo
    {
        return $this->belongsTo(CloudProvider::class)->withTrashed();
    }

    public function fromProvider(): bool
    {
        return $this->cloud_provider_id !== null;
    }

    public function hasAddress(string $ip): bool
    {
        return self::normalAddress((string) $this->ip_address) === self::normalAddress($ip);
    }

    private static function normalAddress(string $ip): string
    {
        $ip = trim($ip, '[] ');
        $packed = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);

        return $packed === false ? strtolower($ip) : (string) inet_ntop($packed);
    }

    public function sshAddress(): ?string
    {
        if ($this->ip_address === null) {
            return null;
        }

        return "{$this->ssh_user}@{$this->ip_address}:{$this->ssh_port}";
    }

    public function caddyAdminOnSocket(): bool
    {
        return (((array) $this->meta)['caddy_admin'] ?? null) === 'socket';
    }

    public function sshHardened(): bool
    {
        return (((array) $this->meta)['ssh_hardening'] ?? null) === 'verified';
    }

    public function sshSettled(): bool
    {
        return $this->runs_coresmith ? $this->sshLeftToOwner() : $this->sshHardened();
    }

    public function sshForwards(): bool
    {
        return $this->runs_coresmith || (((array) $this->meta)['ssh_forwarding'] ?? null) === SecurityHardening::FORWARDING;
    }

    public function sshLeftToOwner(): bool
    {
        return $this->runs_coresmith && (((array) $this->meta)['ssh_hardening'] ?? null) === SecurityHardening::LEFT_TO_OWNER;
    }

    public function sshPasswordsOff(): bool
    {
        return (((array) $this->meta)['ssh_passwords'] ?? null) === SecurityHardening::PASSWORDS_OFF;
    }

    public function sshPasswordsOn(): bool
    {
        return (((array) $this->meta)['ssh_passwords'] ?? null) === SecurityHardening::PASSWORDS_ON;
    }

    public function systemdVersion(): ?int
    {
        $version = ((array) $this->meta)['systemd'] ?? null;

        return is_int($version) ? $version : null;
    }

    public function unknownHostsClosed(): bool
    {
        return !$this->runs_coresmith && (((array) $this->meta)['caddy_unknown_hosts'] ?? null) === 'closed';
    }

    public function installedByCoresmith(): bool
    {
        return $this->runs_coresmith || (((array) $this->meta)['runtime_user'] ?? null) === AsdfManager::CORESMITH_HOST_USER;
    }

    public function runtimeUser(): string
    {
        return $this->installedByCoresmith() ? AsdfManager::CORESMITH_HOST_USER : AsdfManager::SYSTEM_USER;
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    public function databases(): HasMany
    {
        return $this->hasMany(ManagedDatabase::class);
    }

    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    public function tunnel(): HasOne
    {
        return $this->hasOne(ServerTunnel::class);
    }

    public function frontDoor(): HasOne
    {
        return $this->hasOne(ServerFrontDoor::class);
    }

    public function frontDoorHomes(): HasMany
    {
        return $this->hasMany(ServerFrontDoor::class, 'door_server_id');
    }

    public function terminals(): HasMany
    {
        return $this->hasMany(TerminalSession::class);
    }

    public function metrics(): HasMany
    {
        return $this->hasMany(ServerMetric::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeReadyForNew(Builder $query): void
    {
        $query->where('status', ServerStatus::Active)
            ->where(fn(Builder $task) => $task->whereNull('provider_task')->orWhereNot(fn(Builder $destroying) => $destroying->where('provider_task->type', CloudTask::DESTROY)->where('provider_task->state', CloudTask::RUNNING)));
    }

    protected function ipAddress(): Attribute
    {
        return Attribute::make(
            get: fn(?string $value): ?string => $value === null || $value === '' ? null : $value,
            set: fn(?string $value): string => $value ?? '',
        );
    }

    /**
     * @return Attribute<list<string>, list<string>>
     */
    protected function tags(): Attribute
    {
        return Attribute::make(
            get: fn(?string $value): array => array_values(array_filter((array) json_decode((string) $value, true), 'is_string')),
            set: fn(array $tags): array => ['tags' => $tags === [] ? null : json_encode(array_values($tags))],
        );
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ssh_private_key' => Vaulted::class,
            'status' => ServerStatus::class,
            'ssh_port' => 'integer',
            'installed_runtimes' => 'array',
            'meta' => 'array',
            'audit' => 'array',
            'takeover' => 'array',
            'audit_logging_enabled' => 'boolean',
            'runs_coresmith' => 'boolean',
            'last_connected_at' => 'datetime',
            'unreachable_since' => 'datetime',
            'unreachable_alerted_at' => 'datetime',
            'unalerted_outages' => 'integer',
            'connection_failures' => 'integer',
            'connection_answers' => 'integer',
            'host_key_changed_at' => 'datetime',
            'booted_at' => 'datetime',
            'provider_task' => 'array',
            'provider_monthly_cost' => 'decimal:2',
            'public_addresses' => 'array',
        ];
    }

    protected function handleFallback(): string
    {
        return 'server';
    }
}
