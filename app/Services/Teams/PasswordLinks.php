<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Teams;

use App\Enums\Edition;
use App\Models\User;
use App\Support\Mailer;
use Illuminate\Support\Facades\Password;

final class PasswordLinks
{
    public const CREATED = 'password_reset_link_created';

    public function __construct(private readonly TeamUrls $urls) {}

    public static function offers(): bool
    {
        return Edition::current()->isSelfHosted() && !Mailer::delivers();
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
