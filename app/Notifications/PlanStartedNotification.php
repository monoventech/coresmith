<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\Plan;
use App\Models\Team;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Fill;
use App\Notifications\Mail\Tone;
use App\Services\Teams\TeamUrls;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class PlanStartedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Team $team,
        public readonly Plan $plan,
        public readonly ?string $price = null,
        public readonly ?CarbonImmutable $renewsAt = null,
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
        $renews = ($this->renewsAt ?? null)?->setTimezone((string) config('app.timezone', 'UTC'));

        return (new CoresmithMail)
            ->subject("{$this->team->name} is on {$this->plan->label()}")
            ->trail(Tone::Success, $this->team->name)
            ->line('Thanks for choosing Coresmith Cloud.')
            ->fact('Plan', $this->plan->label(), fill: Fill::Success)
            ->fact('Price', $this->price ?? null)
            ->fact('Next payment', $renews?->format($renews->isCurrentYear() ? 'M j' : 'M j, Y'))
            ->line('Receipts come from Stripe and are listed on the Billing tab.')
            ->action('Open billing', app(TeamUrls::class)->billing($this->team))
            ->becauseOwner($this->team);
    }
}
