<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\EngineBusy;
use App\Exceptions\EngineSettingsRefused;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Services\Database\DatabaseHealth;
use App\Services\Database\EngineTuner;
use App\Services\Database\Replica\DatabaseReplicas;
use App\Services\Server\ServerMemory;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

final class ApplyEngineSettings implements ShouldQueue
{
    use Queueable;

    public const BUSY_DELAY_SECONDS = 60;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 30;

    public int $timeout = 360;

    public function __construct(public readonly DatabaseEngine $engine, public readonly ?int $memoryMb = null)
    {
        $this->onQueue('server-tasks');
    }

    public function handle(SSHConnectionManager $connections, EngineTuner $tuner, DatabaseHealth $health, DatabaseReplicas $replicas): void
    {
        $engine = $this->engine->fresh();
        $settings = $engine?->wantedSettings();
        $server = $engine?->server;

        if ($engine === null || $settings === null || $server === null) {
            return;
        }

        $databases = ManagedDatabase::query()->where('server_id', $server->getKey())->where('type', $engine->type)->get();

        try {
            if ($databases->contains(fn(ManagedDatabase $database): bool => $database->restoring())) {
                throw new EngineBusy;
            }

            $replicas->fit($server, $engine, $settings, fn() => $tuner->apply($connections->for($server), $engine->type, $settings, $this->memoryMb ?? ServerMemory::mb($server)));
            $engine->took($settings, (bool) ($engine->wanted['suggested'] ?? false));
            $databases->each(fn(ManagedDatabase $database) => $health->forget($database));
        } catch (EngineBusy) {
            if ($this->attempts() < $this->tries) {
                $this->release(self::BUSY_DELAY_SECONDS);

                return;
            }

            $engine->refused("A backup or a restore kept {$engine->name()} busy for half an hour, so nothing changed. Save again once it's done.");
        } catch (EngineSettingsRefused $refused) {
            $engine->refused($refused->getMessage());
        } catch (RuntimeException) {
            $engine->refused("Coresmith lost touch with {$server->name} while it changed {$engine->name()}. Check {$server->name} is online, then save again.");
        } finally {
            $connections->disconnect($server);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->engine->refresh()->refused("The change to {$this->engine->name()} stopped before it finished. Save again.");
    }
}
