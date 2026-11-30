<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Server;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Tone;
use App\Services\Teams\TeamLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class ServerReachableNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly Server $server, public readonly string $downFor) {}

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

        return (new CoresmithMail)
            ->subject("{$server->name} is answering again")
            ->trail(Tone::Success, $server->team?->name, $server->name)
            ->line("Coresmith reached it again after {$this->downFor} without an answer.")
            ->action("Open {$server->name}", app(TeamLinks::class)->server($server))
            ->becauseOf(Preferences::SERVER_ALERTS, $server->team);
    }
}
