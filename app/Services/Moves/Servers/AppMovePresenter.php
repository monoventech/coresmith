<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Moves\Servers;

use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\Server;
use App\Models\User;
use App\Services\Panel\Formats;

final class AppMovePresenter
{
    public const FAILED_HOURS = 24;

    public const LEFT_DAYS = 7;

    /**
     * @return array{state: string, from: string|null, to: string|null, failure: string|null, release: string|null, cancelling: bool, paused: bool, away: bool, deploy_href: string|null, cancel_href: string|null, finish_href: string|null, waiting: list<string>, notes: list<string>}|null
     */
    public function present(User $user, Server $server, Application $application): ?array
    {
        $move = $application->moves()->with(['fromServer', 'toServer', 'deployment'])->latest('id')->first();

        if ($move === null || !self::shown($move)) {
            return null;
        }

        $notes = (array) $move->notes;
        $reach = (array) $application->domain_reach;
        $mayMove = $user->can('move', $application);
        $from = $move->fromServer?->name;

        return [
            'state' => $move->state,
            'from' => $from,
            'to' => $move->toServer?->name,
            'failure' => $move->failure,
            'release' => Formats::release($move->was('current_release')),
            'deploy_href' => $move->deployment === null ? null : route('servers.applications.deployments.show', [$server, $application, $move->deployment]),
            'cancel_href' => $mayMove && $move->deploying() ? route('servers.applications.move.destroy', [$server, $application]) : null,
            'finish_href' => $mayMove && $move->state === ApplicationMove::CUT_OVER ? route('servers.applications.move.finish', [$server, $application]) : null,
            'cancelling' => (bool) ($notes['cancel'] ?? false),
            'paused' => $move->copying() || (bool) ($notes['paused'] ?? false),
            'away' => $move->fromServer?->unreachable_since !== null,
            'waiting' => $move->state === ApplicationMove::CUT_OVER ? array_values(array_filter($application->allDomains(), fn(string $domain): bool => (((array) ($reach[$domain] ?? []))['ready'] ?? false) !== true)) : [],
            'notes' => array_values(array_filter([
                $notes['check'] ?? null,
                $notes['certificates'] ?? null,
                $notes['quiet'] ?? null,
                ($notes['clear'] ?? null) === MoveSnapshot::FROM ? "{$from} didn't answer, so Coresmith couldn't remove the old copy yet. It tries again every hour." : null,
                $notes['left'] ?? null,
            ], is_string(...))),
        ];
    }

    private static function shown(ApplicationMove $move): bool
    {
        return match ($move->state) {
            ApplicationMove::COPYING, ApplicationMove::DEPLOYING, ApplicationMove::CUT_OVER => true,
            ApplicationMove::FAILED => $move->finished_at?->gt(now()->subHours(self::FAILED_HOURS)) === true,
            ApplicationMove::FINISHED => isset(((array) $move->notes)['left']) && $move->finished_at?->gt(now()->subDays(self::LEFT_DAYS)) === true,
            default => false,
        };
    }
}
