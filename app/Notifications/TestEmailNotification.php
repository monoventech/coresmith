<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Tone;
use Illuminate\Notifications\Notification;

final class TestEmailNotification extends Notification
{
    public function __construct(public readonly ?string $server, public readonly string $from) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): CoresmithMail
    {
        return (new CoresmithMail)
            ->subject('Coresmith can send email')
            ->trail(Tone::Success, CoresmithMail::host())
            ->line('This is the test you asked for. Alerts, invitations and password resets go out the same way.')
            ->fact('Mail server', $this->server)
            ->fact('Sent from', $this->from)
            ->action('Open Settings', route('settings.general'))
            ->because('Coresmith sends this when an owner saves or tests its email settings.');
    }
}
