<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Service;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Tone;
use App\Services\Teams\TeamLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class ServiceKeepsStoppingNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    /**
     * @param  list<string>  $lines
     */
    public function __construct(public readonly Service $service, public readonly array $lines) {}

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
        $mail = (new CoresmithMail)
            ->subject("{$service->name} keeps stopping")
            ->trail(Tone::Danger, $service->team?->name, $service->server?->name, $service->name)
            ->line("Coresmith starts it again each time, but it doesn't stay up. You'll get one more email when it does.");

        if ($this->lines !== []) {
            $mail->line('The last lines in its log:');

            foreach (array_slice($this->lines, -6) as $line) {
                $mail->line('> ' . $line);
            }
        }

        return $mail
            ->action("Open {$service->name}", app(TeamLinks::class)->service($service))
            ->becauseOf(Preferences::SERVER_ALERTS, $service->team);
    }
}
