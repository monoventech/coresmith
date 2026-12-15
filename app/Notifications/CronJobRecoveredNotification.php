<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Application;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Fill;
use App\Notifications\Mail\Tone;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamLinks;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class CronJobRecoveredNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Application $application,
        public readonly string $job,
        public readonly int $started,
        public readonly int $seconds,
        public readonly string $timezone,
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
        $application = $this->application;
        $started = CarbonImmutable::createFromTimestamp($this->started, $this->timezone);
        $took = Formats::took($this->seconds);

        return (new CoresmithMail)
            ->subject("{$application->name}: {$this->job} ran without an error")
            ->trail(Tone::Success, $application->team?->name, $application->server?->name, $application->name)
            ->headline("{$this->job} ran without an error")
            ->preview('It ran on ' . $started->format('M j \a\t H:i T') . " and took {$took}.")
            ->fact('Ran', Formats::moment($started), fill: Fill::Success)
            ->fact('Took', ucfirst($took))
            ->action("Open {$application->name}", app(TeamLinks::class)->application($application))
            ->becauseOf(Preferences::SERVER_ALERTS, $application->team);
    }
}
