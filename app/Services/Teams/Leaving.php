<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Teams;

use App\Enums\SourceProviderType;
use App\Models\SourceProvider;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Services\Git\GitHub\OwnGitHub;
use App\Services\Git\TokenRevocations;
use App\Services\Panel\LiveConnections;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

final class Leaving
{
    public const PERSONAL_TOKENS = [SourceProviderType::GitLab->value, SourceProviderType::Bitbucket->value];

    public function __construct(
        private readonly OwnGitHub $github,
        private readonly TokenRevocations $revocations,
        private readonly LiveConnections $live,
    ) {}

    /**
     * @return array{git: list<string>, invitations: int}
     */
    public function cleanUp(User $user, ?Team $team = null, ?User $by = null): array
    {
        $this->live->close($user);
        $this->github->remove((string) $user->getKey(), $team);
        $git = $this->disconnect($user, $team, $by ?? $user);
        $invitations = $this->cancelInvitations($user, $team, $by ?? $user);

        return ['git' => $git, 'invitations' => $invitations];
    }

    /**
     * @param  array{git: list<string>, invitations: int}  $gone
     */
    public static function confirmation(string $done, array $gone): string
    {
        $parts = [$done];

        if ($gone['git'] !== []) {
            $parts[] = Arr::join($gone['git'], ', ', ' and ') . (count($gone['git']) === 1 ? ' is' : ' are') . ' disconnected.';
        }

        if ($gone['invitations'] > 0) {
            $parts[] = $gone['invitations'] === 1 ? 'The invitation they sent is cancelled.' : "The {$gone['invitations']} invitations they sent are cancelled.";
        }

        return implode(' ', $parts);
    }

    public function cancelInvitations(User $user, ?Team $team, User $by, bool $lapsedOnly = false): int
    {
        $invitations = TeamInvitation::query()
            ->pending()
            ->where('invited_by', $user->getKey())
            ->when($team !== null, fn(Builder $query): Builder => $query->where('team_id', $team?->getKey()))
            ->when($lapsedOnly, fn(Builder $query): Builder => $query->whereNotIn('id', TeamInvitation::query()->open()->select('id')))
            ->with('team')
            ->get();

        foreach ($invitations as $invitation) {
            $invitation->delete();

            if ($invitation->team instanceof Team) {
                activity()->performedOn($invitation->team)->causedBy($by)->withProperties(['email' => $invitation->email, 'sent_by' => $user->email])->log('invitation_cancelled');
            }
        }

        return $invitations->count();
    }

    /**
     * @return list<string>
     */
    private function disconnect(User $user, ?Team $team, User $by): array
    {
        $theirs = fn(Builder $query): Builder => $query
            ->where('connected_by', $user->getKey())
            ->whereNull('user_id')
            ->whereIn('type', self::PERSONAL_TOKENS)
            ->when($team !== null, fn(Builder $query): Builder => $query->where('team_id', $team?->getKey()));

        $this->revocations->afterCommit(SourceProvider::query()->tap($theirs)->get()->all());

        $labels = [];

        foreach (SourceProvider::query()->tap($theirs)->get() as $connection) {
            $connection->disconnect();
            $labels[] = $connection->type->label();

            activity()->performedOn($connection)->causedBy($by)->withProperties(['type' => $connection->type->label(), 'name' => $connection->name, 'connected_by' => $user->email])->log('source_provider_disconnected');
        }

        $labels = array_unique($labels);
        sort($labels);

        return $labels;
    }
}
