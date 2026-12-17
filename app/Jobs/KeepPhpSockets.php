<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ApplicationType;
use App\Enums\ServerStatus;
use App\Models\Server;
use App\Services\Process\PhpSockets;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

final class KeepPhpSockets implements ShouldQueue
{
    use Queueable;

    public const KEPT = 'php_sockets_kept';

    public const CATCH_UP_WAIT_SECONDS = 900;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly Server $server)
    {
        $this->onQueue('server-tasks');
    }

    public static function catchUp(): void
    {
        Server::query()
            ->where('status', ServerStatus::Active->value)
            ->whereNull('unreachable_since')
            ->whereNull('pending_host_key_fingerprint')
            ->whereNull('meta->' . self::KEPT)
            ->whereHas('applications', fn($applications) => $applications->where('type', ApplicationType::Php->value)->whereNotNull('current_release'))
            ->each(fn(Server $server) => Cache::add('php-sockets-catch-up:' . $server->getKey(), true, self::CATCH_UP_WAIT_SECONDS) && self::dispatch($server));
    }

    public function handle(SSHConnectionManager $connections): void
    {
        try {
            $connections->for($this->server)->execute(PhpSockets::keep(), sudo: true)->throw();
        } finally {
            $connections->disconnect($this->server);
        }

        $server = $this->server->fresh() ?? $this->server;
        $server->forceFill(['meta' => [...(array) $server->meta, self::KEPT => true]])->save();
    }
}
