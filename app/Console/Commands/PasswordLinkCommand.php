<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\Edition;
use App\Models\Team;
use App\Models\User;
use App\Services\Teams\PasswordLinks;
use Illuminate\Console\Command;

final class PasswordLinkCommand extends Command
{
    protected $signature = 'coresmith:password-link {email : The address they sign in with}';

    protected $description = 'Create a link that lets someone choose a new password';

    public function handle(PasswordLinks $links): int
    {
        if (Edition::current()->isCloud()) {
            $this->error('Coresmith Cloud emails these links. Use "Forgot it?" on the sign-in page.');

            return self::FAILURE;
        }

        $email = trim((string) $this->argument('email'));
        $user = User::findByEmail($email);

        if (!$user instanceof User) {
            $this->error("No account here uses {$email}. Check the address and run this again.");

            return self::FAILURE;
        }

        $user->teams()->get()->each(fn(Team $team) => activity()->performedOn($team)->withProperties(['email' => $user->email])->log(PasswordLinks::CREATED));

        $this->line("Open this link to choose a new password for {$user->email}. It works once, for " . PasswordLinks::minutes() . ' minutes:');
        $this->line($links->create($user));

        return self::SUCCESS;
    }
}
