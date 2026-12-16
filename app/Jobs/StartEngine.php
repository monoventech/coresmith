<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\EngineSettingsRefused;
use App\Models\DatabaseEngine;
use App\Services\Database\EngineTuner;
use App\Services\Database\EngineWatch;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

final class StartEngine implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 180;

    public function __construct(public readonly DatabaseEngine $engine)
    {
        $this->onQueue('server-tasks');
    }

    public function uniqueId(): string
    {
        return (string) $this->engine->getKey();
    }

    public function handle(SSHConnectionManager $connections, EngineTuner $tuner, EngineWatch $watch): void
    {
        $server = $this->engine->server;
        $error = null;

        try {
            $connection = $connections->for($server);
            $tuner->start($connection, $this->engine->type);
            $watch->check($connection);
        } catch (EngineSettingsRefused $refused) {
            $error = $refused->getMessage();
        } catch (RuntimeException) {
            $error = "Coresmith couldn't reach {$server->name} to start {$this->engine->name()}. Check {$server->name} is online, then try again.";
        } finally {
            $connections->disconnect($server);
        }

        $this->engine->refresh()->forceFill(['start_error' => $error === null ? null : mb_substr($error, 0, 500)])->save();
    }
}
