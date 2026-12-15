<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Application;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Rows\UptimeDays;
use App\Notifications\Mail\Tone;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class AppAnsweringNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly Application $application, public readonly int $minutes) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): CoresmithMail
    {
        $application = $this->application;
        $lasted = $this->minutes < 60 ? "{$this->minutes} minutes" : Formats::downFor($this->minutes * 60);

        return (new CoresmithMail)
            ->subject("{$application->name} is answering again")
            ->trail(Tone::Success, $application->team?->name, $application->server?->name, $application->name)
            ->line("It was failing checks for about {$lasted}.")
            ->bar(UptimeDays::of($application))
            ->action("Open {$application->name}", app(TeamLinks::class)->application($application))
            ->becauseOf(Preferences::SERVER_ALERTS, $application->team);
    }
}
