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
use App\Services\Panel\Formats;
use App\Services\Teams\TeamLinks;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class ServerProvisionedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly Server $server, public readonly int $durationSeconds, public readonly ?string $back = null) {}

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
        $finished = CarbonImmutable::now();
        $took = Formats::duration($finished->subSeconds($this->durationSeconds), $finished);

        return (new CoresmithMail)
            ->subject("{$name} is ready")
            ->trail(Tone::Success, $this->server->team?->name, $name)
            ->line("Provisioned and hardened in {$took}. " . ($this->back === null ? 'Add an app to deploy to it.' : "Back on it: {$this->back}."))
            ->steps(ProvisioningSteps::of($this->server))
            ->action("Open {$name}", app(TeamLinks::class)->server($this->server))
            ->becauseOf(Preferences::PROVISIONING, $this->server->team);
    }
}
