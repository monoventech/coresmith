<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\TestCopies;

use App\Enums\DatabaseType;
use App\Models\DatabaseUser;
use App\Models\ManagedDatabase;
use App\Services\Database\DatabaseManager;
use App\Services\Database\MysqlDriver;
use App\Services\Database\PostgresDriver;
use App\Services\SSH\SSHConnection;

final readonly class TestCopyGate
{
    public const LOCK_WAIT_SECONDS = 60;

    public function __construct(private DatabaseManager $databases, private PostgresDriver $postgres, private MysqlDriver $mysql) {}

    public function close(SSHConnection $connection, ManagedDatabase $copy): string
    {
        $password = DatabaseManager::generatePassword();

        $copy->credentialsLock()->block(self::LOCK_WAIT_SECONDS, function () use ($connection, $copy, $password): void {
            $this->databases->changePassword($connection, $copy, $password);
            $this->lock($connection, $copy, true);
        });

        $this->end($connection, $copy);

        return $password;
    }

    public function open(SSHConnection $connection, ManagedDatabase $copy): void
    {
        $copy->credentialsLock()->block(self::LOCK_WAIT_SECONDS, function () use ($connection, $copy): void {
            $this->databases->changePassword($connection, $copy, (string) ($copy->fresh()?->db_password ?? $copy->db_password));
            $this->lock($connection, $copy, false);
        });
    }

    public function end(SSHConnection $connection, ManagedDatabase $copy): void
    {
        $name = (string) $copy->name;

        $connection->execute($copy->type === DatabaseType::Postgresql
            ? $this->postgres->command($this->postgres->endSessions($name))
            : $this->mysql->endSessions($name, [(string) $copy->db_user, ...$copy->extraUsers->map(fn(DatabaseUser $user): string => $user->name)->all()]), sudo: true)->throw();
    }

    private function lock(SSHConnection $connection, ManagedDatabase $copy, bool $locked): void
    {
        $statements = $copy->extraUsers->map(fn(DatabaseUser $user): string => $copy->type === DatabaseType::Postgresql ? $this->postgres->lockUser($user->name, $locked) : $this->mysql->lockUser($user->name, $locked))->implode("\n");

        $statements === '' || $connection->executeWithInput($copy->type === DatabaseType::Postgresql ? $this->postgres->client() : $this->mysql->client(), $statements, sudo: true)->throw();
    }
}
