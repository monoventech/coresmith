<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Ability;
use App\Enums\TeamRole;
use App\Models\CheckIn;
use App\Models\Team;
use App\Models\User;
use App\Services\Teams\TeamAccess;
use Illuminate\Auth\Access\Response;

final class CheckInPolicy
{
    public function create(User $user, Team $team): bool
    {
        return $user->hasTeamAbility($team, Ability::CreateServer);
    }

    public function update(User $user, CheckIn $checkIn): Response|bool
    {
        if (!app(TeamAccess::class)->canSeeCheckIn($user, $checkIn)) {
            return Response::denyAsNotFound();
        }

        return $user->hasTeamAbility($checkIn->team, Ability::UpdateServer) && ($user->roleIn($checkIn->team) !== TeamRole::Developer || $checkIn->addedBy($user));
    }
}
