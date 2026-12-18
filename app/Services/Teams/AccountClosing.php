<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Teams;

use App\Enums\Edition;
use App\Jobs\SyncStripeCustomerEmail;
use App\Models\Deployment;
use App\Models\Team;
use App\Models\User;
use App\Services\Git\GitHub\OwnGitHub;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

final class AccountClosing
{
    public function __construct(private readonly OwnGitHub $ownGitHub) {}

    public function delete(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $this->handOver($user);
            $this->ownGitHub->remove((string) $user->getKey());
            Deployment::query()->where('triggered_by', $user->getKey())->update(['triggered_by' => null]);
            $user->tokens()->delete();
            $user->sshKeys()->delete();
            $this->signOutEverywhere($user);
            Password::broker()->deleteToken($user);
            $user->delete();
        });
    }

    /**
     * @param  list<string>  $people
     * @return list<string>
     */
    public function deletedOnRemoval(Team $team, array $people, User $remover): array
    {
        if (!Edition::current()->isSelfHosted()) {
            return [];
        }

        return User::query()
            ->whereKey($people)
            ->whereKeyNot($remover->getKey())
            ->whereDoesntHave('teams', fn(Builder $teams) => $teams->whereKeyNot($team->getKey()))
            ->pluck('id')
            ->all();
    }

    public function refusal(User $user): ?string
    {
        foreach ($this->teams($user) as $team) {
            if ($this->successor($team, $user) !== null) {
                continue;
            }

            return match (true) {
                Edition::current()->isSelfHosted() => "Make someone else an owner of {$team->name} first.",
                $team->members()->whereKeyNot($user->getKey())->exists() => "Make someone else an owner of {$team->name} first, remove the other members, or delete the team.",
                default => "Delete {$team->name} from Settings, General first, then close your account.",
            };
        }

        return null;
    }

    public function hidden(User $user): bool
    {
        if (!Edition::current()->isSelfHosted()) {
            return false;
        }

        foreach ($this->teams($user) as $team) {
            if ($this->successor($team, $user) === null && !$team->members()->whereKeyNot($user->getKey())->exists()) {
                return true;
            }
        }

        return false;
    }

    private function handOver(User $user): void
    {
        foreach (Team::query()->where('owner_id', $user->getKey())->get() as $team) {
            $successor = $this->successor($team, $user);

            if ($successor === null) {
                continue;
            }

            $team->forceFill(['owner_id' => $successor->getKey()])->save();

            if (Edition::current()->isCloud() && $team->hasStripeId()) {
                SyncStripeCustomerEmail::dispatch($team)->afterCommit();
            }
        }
    }

    private function signOutEverywhere(User $user): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        DB::connection(config('session.connection'))->table((string) config('session.table'))->where('user_id', $user->getKey())->delete();
    }

    /**
     * @return Collection<int, Team>
     */
    private function teams(User $user): Collection
    {
        return Team::query()
            ->where(fn(Builder $query) => $query
                ->where('owner_id', $user->getKey())
                ->orWhereHas('owners', fn(Builder $owners) => $owners->whereKey($user->getKey())))
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    private function successor(Team $team, User $user): ?User
    {
        return $team->owners()
            ->whereKeyNot($user->getKey())
            ->orderBy('team_user.created_at')
            ->orderBy('users.id')
            ->first();
    }
}
