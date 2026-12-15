<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Server;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Rows\ProvisioningSteps;
use App\Notifications\Mail\Tone;
use App\Services\Teams\TeamLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class ProvisioningFailedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Server $server,
        public readonly int $phase,
        public readonly string $phaseName,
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
        $name = $this->server->name;

        return (new CoresmithMail)
            ->subject("Provisioning stopped on {$name}")
            ->trail(Tone::Danger, $this->server->team?->name, $name)
            ->line("Phase {$this->phase} of 8, {$this->phaseName}, failed, so {$name} isn't ready yet.")
            ->line('Fix what the log shows, then retry from that phase on the server page.')
            ->steps(ProvisioningSteps::of($this->server, $this->phase))
            ->action("Open {$name}", app(TeamLinks::class)->server($this->server))
            ->becauseOf(Preferences::PROVISIONING, $this->server->team);
    }
}
