<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\TeamRole;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Tone;
use App\Services\Panel\Formats;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class TeamInvitationNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $team,
        public readonly string $inviter,
        private readonly string $url,
        public readonly ?TeamRole $role = null,
        public readonly ?CarbonImmutable $expires = null,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): CoresmithMail
    {
        return (new CoresmithMail)
            ->subject("{$this->inviter} invited you to {$this->team} on Coresmith")
            ->trail(Tone::Neutral, $this->team)
            ->headline("Join {$this->team} on Coresmith")
            ->line("{$this->inviter} invited you to {$this->team}.")
            ->fact('Your role', ($this->role ?? null)?->label())
            ->fact('Link works until', Formats::moment($this->expires ?? null))
            ->action("Join {$this->team}", $this->url)
            ->line("If you weren't expecting it, you can ignore this email.");
    }
}
