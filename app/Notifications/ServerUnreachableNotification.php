<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\DatabaseReplica;
use App\Models\Server;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Fill;
use App\Notifications\Mail\Tone;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamLinks;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class ServerUnreachableNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Server $server,
        public readonly string $reason,
        public readonly int $outages = 1,
        public readonly ?CarbonInterface $lastMailed = null,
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
        $server = $this->server;
        $since = $server->last_connected_at ?? $server->unreachable_since;

        $mail = (new CoresmithMail)
            ->subject("{$server->name} isn't answering")
            ->trail(Tone::Danger, $server->team?->name, $server->name)
            ->line("Coresmith can't reach {$server->name} over SSH. {$this->reason}");

        if ($this->outages > 1 && $this->lastMailed !== null) {
            $mail->line("It has stopped answering {$this->outages} times since the last email about it, on " . Formats::absolute($this->lastMailed) . '.');
        }

        $replica = DatabaseReplica::waitsFor($server);
        $replica === null || $mail->line($replica);

        return $mail
            ->line('Its apps may still be serving. Coresmith checks every minute and emails you again when it answers.')
            ->fact($server->last_connected_at === null ? 'Not answering since' : 'Last answer', Formats::moment($since))
            ->fact('Without an answer', $since === null ? null : Formats::downFor((int) $since->diffInSeconds(now())), fill: Fill::Danger)
            ->fact('Address', $server->ip_address, code: true)
            ->action("Open {$server->name}", app(TeamLinks::class)->server($server))
            ->becauseOf(Preferences::SERVER_ALERTS, $server->team);
    }
}
