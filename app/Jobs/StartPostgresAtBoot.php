<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\DatabaseType;
use App\Enums\ServerStatus;
use App\Models\DatabaseEngine;
use App\Models\DatabaseReplica;
use App\Models\Server;
use App\Services\Database\PostgresAtBoot;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

final class StartPostgresAtBoot implements ShouldQueue
{
    use Queueable;

    public const DONE = 'postgres_starts_at_boot';

    public const CATCH_UP_WAIT_SECONDS = 900;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public readonly Server $server)
    {
        $this->onQueue('server-tasks');
    }

    public static function catchUp(): void
    {
        Server::query()
            ->where('status', ServerStatus::Active->value)
            ->whereIn('os_name', ['ubuntu', 'debian'])
            ->whereNull('unreachable_since')
            ->whereNull('pending_host_key_fingerprint')
            ->whereNull('meta->' . self::DONE)
            ->where(fn($servers) => $servers
                ->whereIn('id', DatabaseEngine::query()->where('type', DatabaseType::Postgresql)->select('server_id'))
                ->orWhereIn('id', DatabaseReplica::query()->select('replica_server_id')))
            ->each(fn(Server $server) => Cache::add('postgres-at-boot-catch-up:' . $server->getKey(), true, self::CATCH_UP_WAIT_SECONDS) && self::dispatch($server));
    }

    public function handle(SSHConnectionManager $connections): void
    {
        try {
            $connections->for($this->server)->execute('bash -c ' . escapeshellarg(PostgresAtBoot::REPAIR), sudo: true, timeout: 120)->throw();
        } finally {
            $connections->disconnect($this->server);
        }

        $server = $this->server->fresh() ?? $this->server;
        $server->forceFill(['meta' => [...(array) $server->meta, self::DONE => true]])->save();
    }
}
