<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseAccess;
use App\Enums\DatabaseType;
use App\Exceptions\DatabaseUserTaken;
use App\Exceptions\SSHCommandFailedException;
use App\Models\DatabaseUser;
use App\Models\ManagedDatabase;
use App\Models\User;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Collection;

final class DatabaseUsers
{
    public function __construct(private readonly PostgresDriver $postgres = new PostgresDriver, private readonly MysqlDriver $mysql = new MysqlDriver, private readonly CoresmithDatabase $own = new CoresmithDatabase([])) {}

    public function belongOn(ManagedDatabase $database): bool
    {
        return $database->importsData() && !$this->own->holds($database);
    }

    /**
     * @return array{rows: list<array{id: string, name: string, access: string}>, accesses: list<array{value: string, label: string, description: string}>, full: bool, can_change: bool}|null
     */
    public function present(User $viewer, ManagedDatabase $database): ?array
    {
        $mayChange = $this->belongOn($database) && $viewer->can('configure', $database) && $viewer->can('viewCredentials', $database);
        $users = $this->belongOn($database) ? $database->extraUsers()->get() : new Collection;

        return !$mayChange && $users->isEmpty() ? null : [
            'rows' => $users->map(fn(DatabaseUser $user): array => ['id' => (string) $user->getKey(), 'name' => $user->name, 'access' => $user->access->label()])->values()->all(),
            'accesses' => array_map(fn(DatabaseAccess $access): array => ['value' => $access->value, 'label' => $access->label(), 'description' => $access->description()], DatabaseAccess::cases()),
            'full' => $users->count() >= DatabaseUser::MOST,
            'can_change' => $mayChange,
        ];
    }

    public function add(SSHConnection $connection, ManagedDatabase $database, DatabaseUser $user): void
    {
        $postgres = $database->type === DatabaseType::Postgresql;
        $password = (string) $user->password;

        $created = $connection->executeWithInput($postgres ? $this->postgres->client() : $this->mysql->client(), $postgres ? $this->postgres->createUser($user->name, $password) : $this->mysql->createUser($user->name, $password, true, $this->mysql->logsPasswords($connection)), sudo: true);

        if ($created->failed() && preg_match('/already exists|ERROR 1396/', $created->output) === 1) {
            throw new DatabaseUserTaken($user->name);
        }

        $created->throw();

        try {
            $this->admit($connection, $database, $user);
        } catch (SSHCommandFailedException $e) {
            rescue(fn() => $this->remove($connection, $database, $user), report: false);

            throw $e;
        }
    }

    public function admit(SSHConnection $connection, ManagedDatabase $database, DatabaseUser $user): void
    {
        $name = (string) $database->name;

        $database->type === DatabaseType::Postgresql
            ? $this->type($connection, $this->postgres->admit($name, (string) $database->db_user, $user->name, $user->access), PostgresDriver::ADMIT)
            : $connection->execute($this->mysql->command($this->mysql->admit($name, $user->name, $user->access)), sudo: true)->throw();
    }

    public function changePassword(SSHConnection $connection, ManagedDatabase $database, DatabaseUser $user, #[\SensitiveParameter] string $password): void
    {
        $database->type === DatabaseType::Postgresql
            ? $this->type($connection, $this->postgres->client(), $this->postgres->changePassword($user->name, $password))
            : $this->type($connection, $this->mysql->client(), $this->mysql->changePassword($user->name, $password, $this->mysql->logsPasswords($connection)));
    }

    public function remove(SSHConnection $connection, ManagedDatabase $database, DatabaseUser $user): void
    {
        foreach ($database->type === DatabaseType::Postgresql ? $this->postgres->sendAway((string) $database->name, $user->name) : [$this->mysql->command($this->mysql->dropUser($user->name))] as $command) {
            $connection->execute($command, sudo: true)->throw();
        }
    }

    private function type(SSHConnection $connection, string $client, #[\SensitiveParameter] string $statement): void
    {
        $connection->executeWithInput($client, $statement, sudo: true)->throw();
    }
}
