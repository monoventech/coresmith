<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\CheckIn;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Fill;
use App\Notifications\Mail\Tone;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamLinks;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class CheckInQuietNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly CheckIn $checkIn, public readonly CarbonImmutable $last) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): CoresmithMail
    {
        $checkIn = $this->checkIn;

        return (new CoresmithMail)
            ->subject("{$checkIn->name} has gone quiet")
            ->trail(Tone::Danger, $checkIn->team?->name, $checkIn->name)
            ->line('Nothing has called its link for a while, so the machine or the program behind it is probably down.')
            ->fact('Last call', Formats::moment($this->last))
            ->fact('Without a call', Formats::downFor((int) $this->last->diffInSeconds(now())), fill: Fill::Danger)
            ->line("You'll get one more email when it calls again.")
            ->action('Open check-in links', app(TeamLinks::class)->checkIns($checkIn->team))
            ->becauseOf(Preferences::SERVER_ALERTS, $checkIn->team);
    }
}
