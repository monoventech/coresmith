<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Application;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Rows\Switches;
use App\Notifications\Mail\Tone;
use App\Services\Teams\TeamLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class ApplicationToggledNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Application $application,
        public readonly string $change,
        public readonly ?string $actor,
        public readonly bool $withoutDeployment = true,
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

        return (new CoresmithMail)
            ->subject("{$this->change} · {$application->name}")
            ->trail(Tone::Neutral, $application->team?->name, $application->server?->name, $application->name)
            ->headline($this->change)
            ->line(($this->actor ?? 'Someone') . ' made the change in Coresmith.' . ($this->withoutDeployment ? ' No deploy was needed.' : ''))
            ->steps(Switches::of($application))
            ->action("Open {$application->name}", app(TeamLinks::class)->application($application))
            ->becauseOf(Preferences::TOGGLE_CHANGES, $application->team);
    }
}
