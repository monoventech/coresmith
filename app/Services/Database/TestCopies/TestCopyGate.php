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
    public function __construct(private DatabaseManager $databases, private PostgresDriver $postgres, private MysqlDriver $mysql) {}

    public function close(SSHConnection $connection, ManagedDatabase $copy): string
    {
        $password = DatabaseManager::generatePassword();
        $this->databases->changePassword($connection, $copy, $password);
        $this->lock($connection, $copy, true);
        $connection->execute($copy->type === DatabaseType::Postgresql ? $this->postgres->command($this->postgres->endSessions((string) $copy->name)) : $this->mysql->endSessions((string) $copy->name), sudo: true)->throw();

        return $password;
    }

    public function open(SSHConnection $connection, ManagedDatabase $copy): void
    {
        $this->databases->changePassword($connection, $copy, (string) $copy->db_password);
        $this->lock($connection, $copy, false);
    }

    private function lock(SSHConnection $connection, ManagedDatabase $copy, bool $locked): void
    {
        $statements = $copy->extraUsers->map(fn(DatabaseUser $user): string => $copy->type === DatabaseType::Postgresql ? $this->postgres->lockUser($user->name, $locked) : $this->mysql->lockUser($user->name, $locked))->implode("\n");

        $statements === '' || $connection->executeWithInput($copy->type === DatabaseType::Postgresql ? $this->postgres->client() : $this->mysql->client(), $statements, sudo: true)->throw();
    }
}
