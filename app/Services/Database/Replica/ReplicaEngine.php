<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

use App\Services\SSH\SSHConnection;

abstract class ReplicaEngine
{
    public const LOOK_SECONDS = 30;

    public const INSTALL_SECONDS = 900;

    public const SWITCH_SECONDS = 360;

    public const STEP_SECONDS = 150;

    public const COPY_SECONDS = 43200;

    public const TAKEOVER_SECONDS = 1500;

    abstract public function facts(SSHConnection $connection): EngineFacts;

    public function keepHistoryReady(SSHConnection $connection, bool $on, ?int $major = null, bool $fresh = false): void {}

    abstract public function refusal(EngineFacts $facts, string $server, string $engine): ?string;

    abstract public function restarts(EngineFacts $facts): bool;

    abstract public function allow(SSHConnection $connection, EngineFacts $facts, #[\SensitiveParameter] string $password, string $word): void;

    abstract public function prepare(SSHConnection $connection, EngineFacts $facts, bool $clear = true): void;

    abstract public function copy(SSHConnection $connection, EngineFacts $facts, string $from, int $serverMb, #[\SensitiveParameter] string $password, string $word, bool $aside, bool $tight): void;

    abstract public function watch(SSHConnection $connection, int $major, string $other): void;

    abstract public function look(SSHConnection $connection): ReplicaReading;

    abstract public function lookAtReplica(SSHConnection $connection, int $major): CopyReading;

    abstract public function stop(SSHConnection $connection, int $major): string;

    abstract public function promote(SSHConnection $connection, int $major, ?string $upTo, int $diskMb, ?string $events = null): TakeOver;

    abstract public function startAgain(SSHConnection $connection, int $major): void;

    abstract public function follow(SSHConnection $connection, int $major, string $from, ?string $at): void;

    abstract public function fence(SSHConnection $connection, int $major): void;

    abstract public function release(SSHConnection $connection): void;

    abstract public function forbid(SSHConnection $connection, int $major): void;

    abstract public function forget(SSHConnection $connection, int $major, bool $left): void;

    abstract public function sweep(SSHConnection $connection, int $major, int $days = PostgresReplicaScripts::ASIDE_DAYS): void;
}
