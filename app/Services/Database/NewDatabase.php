<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Enums\PrivilegeLevel;
use App\Models\Application;
use App\Models\DatabaseEngine;
use App\Models\DatabaseReplica;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Links\ServerLinks;

final readonly class NewDatabase
{
    public function __construct(private AppDatabaseChoice $choice, private DatabaseConnections $connections, private ServerLinks $links) {}

    /**
     * @return array{field: string, message: string}|null
     */
    public function refusal(User $user, Server $server, ?Application $application, DatabaseType $type): ?array
    {
        if ($application === null || !$user->can('manageEnvironment', $application)) {
            return ['field' => 'application_id', 'message' => 'Pick an app you can change.'];
        }

        $held = DatabaseReplica::refusesNew($server, $type);

        if ($held !== null) {
            return ['field' => 'type', 'message' => $held];
        }

        $uses = AppDatabaseChoice::uses($user, $application)[$type === DatabaseType::Redis ? 'redis' : 'sql'];
        $refused = ($application->server === null ? null : $this->links->refusal($user, $server, $application->server)) ?? ($uses === null ? null : "{$application->name} already uses {$uses}.");

        return $refused === null ? null : ['field' => 'application_id', 'message' => $refused];
    }

    public function make(Application $application, Server $server, DatabaseType $type, PrivilegeLevel $privileges = PrivilegeLevel::Standard, ?int $version = null): ManagedDatabase
    {
        DatabaseEngine::startOn($server, $version);
        $database = $this->choice->create($application, $type, $privileges, $server);
        $this->connections->connect($application, $database);

        return $database;
    }
}
