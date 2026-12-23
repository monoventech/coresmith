<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Models\DatabaseHistory;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Database\History\DatabaseHistories;
use Illuminate\Http\Request;
use Spatie\Activitylog\Models\Activity;

final readonly class DeletedDatabasePresenter
{
    public function __construct(private DeletedDatabases $deleted, private DatabaseHistories $histories, private RestorePlaces $places, private BackupRows $rows, private OffsiteBackups $offsite) {}

    /**
     * @return array<string, mixed>
     */
    public function page(Request $request, User $user, Server $server, ManagedDatabase $database): array
    {
        $moment = $this->deleted->moment($database);
        $history = isset($moment['at']) ? DatabaseHistory::of($server, $database->type) : null;
        $deletedBy = Activity::query()->where('subject_type', $database->getMorphClass())->where('subject_id', $database->getKey())->where('description', 'database_deleted')->latest('id')->first()?->causer;

        return [
            'server' => ['id' => $server->id, 'key' => $server->getRouteKey(), 'name' => (string) $server->name, 'href' => route('servers.databases.index', $server)],
            'database' => [
                'id' => $database->id,
                'name' => (string) $database->name,
                'type' => $database->type?->value,
                'deleted_on' => $database->deleted_at?->format('M j, H:i'),
                'deleted_by' => $deletedBy instanceof User ? (string) $deletedBy->name : null,
                'kept_until' => $database->backups_kept_until?->format('M j'),
                's3' => $this->offsite->covers($database),
            ],
            'backups' => $this->rows->listed($request, $database),
            'moment' => $moment,
            'restore_places' => $this->places->for($user, $database),
            'moment_places' => $history === null ? [] : $this->places->for($user, $database, $this->histories->majors($history)),
            'can' => ['forget' => $user->can('delete', $database), 'download' => $user->can('viewCredentials', $database)],
        ];
    }
}
