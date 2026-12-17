<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\ExtensionRefused;
use App\Models\ManagedDatabase;
use App\Services\Database\DatabaseHealth;
use App\Services\Database\ExtensionChange;
use App\Services\Database\PostgresExtensions;
use App\Services\Database\Replica\DatabaseReplicas;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class ChangeExtension implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 660;

    public int $uniqueFor = 700;

    public function __construct(public readonly ManagedDatabase $database, public readonly string $name, public readonly bool $on)
    {
        $this->onQueue('server-tasks');
    }

    public function uniqueId(): string
    {
        return (string) $this->database->getKey();
    }

    public function handle(SSHConnectionManager $connections, PostgresExtensions $extensions, ExtensionChange $change, DatabaseHealth $health): void
    {
        $server = $this->database->server;

        try {
            $connection = $connections->for($server);
            $this->on ? $extensions->turnOn($connection, $this->database, $this->name) : $extensions->turnOff($connection, $this->database, $this->name);
        } catch (ExtensionRefused $refused) {
            $change->failed($this->database, $this->name, $this->on, $refused->getMessage());

            return;
        } finally {
            $connections->disconnect($server);
        }

        $kept = array_values(array_diff((array) $this->database->fresh()?->extensions, [$this->name]));
        $kept = $this->on ? [...$kept, $this->name] : $kept;
        $this->database->forceFill(['extensions' => $kept === [] ? null : $kept])->save();
        $health->refresh($this->database);
        $change->done($this->database);
        $this->on && rescue(fn() => app(DatabaseReplicas::class)->bringExtensions($this->database->server, $this->database->type));
    }

    public function failed(?Throwable $exception): void
    {
        app(ExtensionChange::class)->failed($this->database, $this->name, $this->on, "Coresmith lost touch with {$this->database->server?->name}. Check it's online, then try again.");
    }
}
