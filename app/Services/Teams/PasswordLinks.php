<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Teams;

use App\Enums\Edition;
use App\Enums\TeamRole;
use App\Models\User;
use App\Services\Updates\UpdatePaths;
use App\Support\Mailer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Password;

final class PasswordLinks
{
    public const CREATED = 'password_reset_link_created';

    public function __construct(private readonly TeamUrls $urls) {}

    public static function offers(): bool
    {
        return Edition::current()->isSelfHosted() && !Mailer::delivers();
    }

    public static function command(string $email): string
    {
        $address = preg_match('/^[A-Za-z0-9.@_+-]+$/', $email) === 1 && !str_starts_with($email, '-') ? $email : escapeshellarg($email);

        return 'cd ' . app(UpdatePaths::class)->current() . " && sudo -u coresmith php artisan coresmith:password-link {$address}";
    }

    public static function ownsEveryTeamOf(User $owner, User $person): bool
    {
        return self::inTeamsOutside($owner, [$person->getKey()]) === [];
    }

    /**
     * @param  list<string>  $people
     * @return list<string>
     */
    public static function inTeamsOutside(User $owner, array $people): array
    {
        $owned = $owner->teams()->wherePivot('role', TeamRole::Owner->value)->pluck('teams.id')->all();

        return User::query()->whereKey($people)->whereHas('teams', fn(Builder $teams) => $teams->whereNotIn('teams.id', $owned))->pluck('id')->all();
    }

    public static function minutes(): int
    {
        return (int) config('auth.passwords.' . config('auth.defaults.passwords') . '.expire');
    }

    public function create(User $user): string
    {
        return $this->urls->canonical(route('password.reset', [
            'token' => Password::broker()->createToken($user),
            'email' => $user->getEmailForPasswordReset(),
        ], false));
    }
}
