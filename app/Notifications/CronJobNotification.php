<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Application;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Tone;
use App\Services\Teams\TeamLinks;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class CronJobNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Application $application,
        public readonly string $job,
        public readonly string $reason,
        public readonly int $moment,
        public readonly ?int $exit,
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
        $when = CarbonImmutable::createFromTimestamp($this->moment, $this->timezone)->format('M j \a\t H:i T');
        $server = $application->server?->name ?? 'the server';

        $mail = (new CoresmithMail)->trail(Tone::Danger, $application->team?->name, $application->server?->name, $application->name);

        $mail = $this->reason === 'failed'
            ? $mail
                ->subject("{$application->name}: {$this->job} failed")
                ->headline("{$this->job} failed")
                ->line("It exited with code {$this->exit} on {$when}. What it printed is in the scheduler log on the app's page.")
                ->line("You'll get one more email when it runs without an error.")
            : $mail
                ->subject("{$application->name}: {$this->job} didn't run")
                ->headline("{$this->job} didn't run")
                ->line("It was due on {$when} and didn't start. Check that cron is running on {$server}.")
                ->line("You'll get one more email when it runs again.");

        return $mail
            ->action("Open {$application->name}", app(TeamLinks::class)->application($application))
            ->becauseOf(Preferences::SERVER_ALERTS, $application->team);
    }
}
