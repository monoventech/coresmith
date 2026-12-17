<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Models\DatabaseEngine;
use App\Services\Database\EngineUpgrade;
use App\Services\Database\PostgresUpgrade;
use App\Services\Database\PostgresVersions;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class RemoveOldEngine implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 240;

    public int $uniqueFor = 300;

    public function __construct(public readonly DatabaseEngine $engine)
    {
        $this->onQueue('server-tasks');
    }

    public function uniqueId(): string
    {
        return (string) $this->engine->getKey();
    }

    public function handle(SSHConnectionManager $connections, PostgresUpgrade $upgrade): void
    {
        $engine = $this->engine->fresh();
        $kept = ((array) $engine?->upgrade)['kept'] ?? null;

        if ($engine === null || !is_int($kept) || $engine->changing()) {
            return;
        }

        if (PostgresVersions::major($engine->version) === $kept) {
            (new EngineUpgrade($engine))->forgot();

            return;
        }

        try {
            $upgrade->forget($connections->for($engine->server), $kept);
            (new EngineUpgrade($engine))->forgot();
        } finally {
            $connections->disconnect($engine->server);
        }
    }
}
