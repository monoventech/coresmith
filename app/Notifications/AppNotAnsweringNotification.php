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
use App\Services\Teams\TeamLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class AppNotAnsweringNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly Application $application, public readonly string $domain, public readonly ?int $status, public readonly int $checks) {}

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
        $times = match ($this->checks) {
            2 => 'two',
            3 => 'three',
            default => (string) $this->checks,
        };
        $what = $this->status === null ? "didn't answer" : "answered with {$this->status}";

        return (new CoresmithMail)
            ->subject("{$application->name} isn't answering")
            ->trail(Tone::Danger, $application->team?->name, $application->server?->name, $application->name)
            ->line("{$this->domain} {$what} {$times} checks in a row, 5 minutes apart.")
            ->line("The live log on the app's page shows what it printed. You'll get one more email when it answers again.")
            ->bar(UptimeDays::of($application))
            ->action("Open {$application->name}", app(TeamLinks::class)->application($application))
            ->becauseOf(Preferences::SERVER_ALERTS, $application->team);
    }
}
