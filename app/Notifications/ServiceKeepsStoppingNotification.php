<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Service;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Fill;
use App\Notifications\Mail\Tone;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class ServiceKeepsStoppingNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly Service $service, public readonly bool $down, public readonly int $restarts) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): CoresmithMail
    {
        $service = $this->service;
        $server = $service->server?->name ?? 'its server';
        $mail = (new CoresmithMail)
            ->trail(Tone::Danger, $service->team?->name, $service->server?->name, $service->name)
            ->becauseOf(Preferences::SERVER_ALERTS, $service->team);

        if ($this->down) {
            return $mail
                ->subject("{$service->name} isn't running")
                ->line("It should be running, and it's stopped on {$server}. Start it again from its page.")
                ->fact('Found stopped', Formats::moment($service->trouble_since), fill: Fill::Danger)
                ->line("You'll get one more email when it's running.")
                ->action("Open {$service->name}", app(TeamLinks::class)->service($service));
        }

        return $mail
            ->subject("{$service->name} keeps stopping")
            ->line("Coresmith starts it again each time, but it doesn't stay up. Its log shows what it printed last.")
            ->count('Restarts in 10 minutes', $this->restarts, Fill::Danger)
            ->fact('Last start', Formats::moment($service->started_at))
            ->line("You'll get one more email when it stays up.")
            ->action('Read the log', app(TeamLinks::class)->serviceLogs($service));
    }
}
