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

final class CheckInCallingAgainNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly CheckIn $checkIn, public readonly CarbonImmutable $last, public readonly string $quietFor) {}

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
            ->subject("{$checkIn->name} is calling again")
            ->trail(Tone::Success, $checkIn->team?->name, $checkIn->name)
            ->preview("It called its link again after {$this->quietFor} without a call.")
            ->fact('Last call before that', Formats::moment($this->last))
            ->fact('Without a call', $this->quietFor, fill: Fill::Success)
            ->action('Open check-in links', app(TeamLinks::class)->checkIns($checkIn->team))
            ->becauseOf(Preferences::SERVER_ALERTS, $checkIn->team);
    }
}
