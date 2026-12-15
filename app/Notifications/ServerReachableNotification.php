<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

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

final class ServerReachableNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Server $server,
        public readonly string $downFor,
        public readonly ?CarbonInterface $since = null,
        public readonly ?CarbonInterface $until = null,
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

        return (new CoresmithMail)
            ->subject("{$server->name} is answering again")
            ->trail(Tone::Success, $server->team?->name, $server->name)
            ->preview("Coresmith reached it again after {$this->downFor} without an answer.")
            ->fact('Stopped answering', Formats::moment($this->since ?? null))
            ->fact('Answered again', Formats::moment($this->until ?? null), fill: Fill::Success)
            ->fact('Without an answer', $this->downFor)
            ->action("Open {$server->name}", app(TeamLinks::class)->server($server))
            ->becauseOf(Preferences::SERVER_ALERTS, $server->team);
    }
}
