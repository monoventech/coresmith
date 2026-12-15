<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Team;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Fill;
use App\Notifications\Mail\Tone;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class BackupsWorkingNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    /**
     * @param  list<array{id: string, name: string, server: string, last: string|null, problem: string|null}>  $databases
     */
    public function __construct(public readonly Team $team, public readonly array $databases) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): CoresmithMail
    {
        $count = count($this->databases);
        $first = $this->databases[0];
        $one = $count === 1;

        $mail = (new CoresmithMail)
            ->subject($one ? "{$first['name']} is backed up again" : "{$count} databases are backed up again")
            ->trail(Tone::Success, $this->team->name, $one ? $first['server'] : null, $one ? $first['name'] : null)
            ->preview($one ? "{$first['name']} has a new backup." : 'Each of them has a new backup.');

        foreach (array_slice($this->databases, 0, BackupsFailedNotification::LISTED) as $database) {
            $mail->fact($one ? 'Backed up' : "{$database['name']} on {$database['server']}", $database['last'], fill: Fill::Success);
        }

        if ($count > BackupsFailedNotification::LISTED) {
            $mail->line('And ' . ($count - BackupsFailedNotification::LISTED) . ' more.');
        }

        return BackupsFailedNotification::open($mail, $this->team, $this->databases)->becauseOf(Preferences::SERVER_ALERTS, $this->team);
    }
}
