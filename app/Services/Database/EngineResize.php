<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Jobs\ApplyEngineSettings;
use App\Models\DatabaseEngine;
use App\Models\Server;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Collection;

final class EngineResize
{
    public function __construct(private readonly SSHConnectionManager $connections, private readonly EngineTuner $tuner) {}

    public function before(Server $server, ?int $memoryMb): void
    {
        if ($memoryMb === null) {
            return;
        }

        foreach ($this->tuned($server) as $engine) {
            $settings = $this->settled($engine, $memoryMb);

            if ($settings->memoryMb < $engine->memory_mb) {
                $this->tuner->prepare($this->connections->for($server), $engine->type, $settings, $memoryMb);
                $engine->took($settings, $engine->suggested);
            }
        }
    }

    public function after(Server $server): void
    {
        $memoryMb = (int) (((array) $server->fresh()?->meta)['memory_mb'] ?? 0);

        if ($memoryMb === 0) {
            return;
        }

        foreach ($this->tuned($server) as $engine) {
            $settings = $this->settled($engine, $memoryMb);

            if ($engine->suggested && $settings->memoryMb !== $engine->memory_mb) {
                $engine->ask($settings, true);
                ApplyEngineSettings::dispatch($engine, $memoryMb);
            }
        }
    }

    /**
     * @return Collection<int, DatabaseEngine>
     */
    private function tuned(Server $server): Collection
    {
        return DatabaseEngine::query()->where('server_id', $server->getKey())->whereNotNull('memory_mb')->whereNotNull('max_connections')->get()->toBase();
    }

    private function settled(DatabaseEngine $engine, int $memoryMb): EngineSettings
    {
        $settings = new EngineSettings((int) $engine->memory_mb, (int) $engine->max_connections);

        return $engine->suggested
            ? new EngineSettings(EngineSettings::suggested($engine->type, $memoryMb)->memoryMb, $settings->connections)
            : $settings->fitting($memoryMb);
    }
}
