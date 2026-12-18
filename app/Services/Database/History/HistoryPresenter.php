<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\History;

use App\Enums\Ability;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\DatabaseHistoryCopy;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Database\RestorePlaces;
use App\Services\Panel\Formats;
use Carbon\CarbonImmutable;

final readonly class HistoryPresenter
{
    public function __construct(private DatabaseHistories $histories, private HistoryEngines $engines, private RestorePlaces $places) {}

    /**
     * @return array{engine: string, restarts: bool, state: string, error: string|null, plan_note: string|null, needs_bucket: bool, windows: list<array{from: string, until: string}>, starting_up: bool, room: string|null, can_change: bool, can_turn_off: bool, can_go_back: bool, test_copy: bool, places: list<array{id: string, name: string, reason: string|null}>}|null
     */
    public function for(User $user, Server $server, ManagedDatabase $database): ?array
    {
        if (!$database->tunable()) {
            return null;
        }

        $history = DatabaseHistory::of($server, $database->type);
        $mayChange = $user->can('update', $server);

        if ($history === null && !$mayChange) {
            return null;
        }

        $refusal = $this->histories->refusal($server);
        $planNote = $this->histories->planNote($server);
        $windows = $history === null ? [] : $this->histories->windows($history, $database->created_at);
        $canGoBack = $windows !== [] && $refusal === null && !$database->isTestCopy() && $user->can('restore', $database) && $user->hasTeamAbility($server->team, Ability::CreateDatabase);
        $largest = $history?->copies()->where('bucket', $history->bucket)->where('state', DatabaseHistoryCopy::DONE)->latest('taken_at')->first();

        return [
            'engine' => DatabaseEngine::nameOn($server, $database->type),
            'restarts' => $this->engines->for($database->type)->restartsOn($server),
            'state' => $history->state ?? 'off',
            'error' => $history?->error === $refusal ? null : $history?->error,
            'plan_note' => $planNote,
            'needs_bucket' => $planNote === null && $server->team?->backupDestination === null,
            'windows' => array_map(fn(array $window): array => array_map(fn(CarbonImmutable $at): string => $at->utc()->format('Y-m-d\TH:i:s'), $window), $windows),
            'starting_up' => $history !== null && $largest === null,
            'room' => $largest === null ? null : Formats::bytes($largest->roomToRebuild()),
            'can_change' => $mayChange,
            'can_turn_off' => $mayChange && $history?->line !== null,
            'can_go_back' => $canGoBack,
            'test_copy' => $database->isTestCopy(),
            'places' => $canGoBack ? $this->places->for($user, $database, $this->histories->majors($history)) : [],
        ];
    }
}
