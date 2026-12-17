<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\DatabaseHistory;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Fill;
use App\Notifications\Mail\Tone;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class HistoryTroubleNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly DatabaseHistory $history, public readonly bool $working, public readonly ?string $problem = null) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): CoresmithMail
    {
        $server = $this->history->server;
        $until = $this->history->usable()->max('covers_until');
        $mail = (new CoresmithMail)
            ->trail($this->working ? Tone::Success : Tone::Danger, $server->team?->name, $server->name, $this->history->engine())
            ->becauseOf(Preferences::SERVER_ALERTS, $server->team)
            ->fact($this->working ? 'Any minute up to' : 'You can go back no later than', $until === null ? 'Nothing yet' : Formats::moment(now()->parse($until)), fill: $this->working ? Fill::Success : Fill::Danger);

        return ($this->working
            ? $mail->subject("You can go back in time again on {$server->name}")->line("{$this->history->engine()}'s changes on {$server->name} reach your bucket again, so you can make a database as it was at any minute.")
            : $mail->subject("Going back in time stopped working on {$server->name}")->line((string) $this->problem)->line("Your databases aren't affected, and your other backups carry on. You'll get one more email when it works again."))
            ->action("Open {$server->name}'s databases", app(TeamLinks::class)->serverDatabases($server));
    }
}
