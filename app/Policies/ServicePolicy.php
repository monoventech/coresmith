<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Ability;
use App\Enums\TeamRole;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use App\Services\Teams\TeamAccess;
use Illuminate\Auth\Access\Response;

final class ServicePolicy
{
    public function view(User $user, Service $service): Response|bool
    {
        return $this->within($user, $service, Ability::ViewApplication);
    }

    public function create(User $user, Server|Team|null $place): Response|bool
    {
        if (!$place instanceof Server) {
            return $user->hasTeamAbility($place, Ability::CreateApplication);
        }

        return app(TeamAccess::class)->hidesServer($user, $place) ? Response::denyAsNotFound() : $user->hasTeamAbility($place->team, Ability::CreateApplication);
    }

    public function update(User $user, Service $service): Response|bool
    {
        return $this->added($user, $service, Ability::UpdateApplication);
    }

    public function delete(User $user, Service $service): Response|bool
    {
        return $this->added($user, $service, Ability::DeleteApplication);
    }

    public function viewLogs(User $user, Service $service): Response|bool
    {
        return $this->within($user, $service, Ability::ViewApplicationLogs);
    }

    public function openTerminal(User $user, Service $service): Response|bool
    {
        $allowed = $this->added($user, $service, Ability::OpenTerminal);

        return $allowed === true ? $service->server !== null && app(TeamAccess::class)->canSeeServer($user, $service->server) : $allowed;
    }

    public function changeLocalNetwork(User $user, Service $service): Response|bool
    {
        $allowed = $this->update($user, $service);

        return $allowed === true ? $user->can('update', $service->server) : $allowed;
    }

    private function added(User $user, Service $service, Ability $ability): Response|bool
    {
        $allowed = $this->within($user, $service, $ability);

        if ($allowed !== true) {
            return $allowed;
        }

        return $user->roleIn($service->team) !== TeamRole::Developer || $service->addedBy($user);
    }

    private function within(User $user, Service $service, Ability $ability): Response|bool
    {
        return app(TeamAccess::class)->hidesService($user, $service) ? Response::denyAsNotFound() : $user->hasTeamAbility($service->team, $ability);
    }
}
