<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\DatabaseEngine;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Tone;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamLinks;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class EngineRunningAgainNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly DatabaseEngine $engine, public readonly ?CarbonImmutable $since = null) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): CoresmithMail
    {
        $server = $this->engine->server;
        $name = $this->engine->name();

        return (new CoresmithMail)
            ->trail(Tone::Success, $server->team?->name, $server->name, $name)
            ->becauseOf(Preferences::SERVER_ALERTS, $server->team)
            ->subject("{$name} on {$server->name} is running again")
            ->line("Apps can reach their {$name} databases.")
            ->fact('Found stopped', Formats::moment($this->since))
            ->action("Open {$server->name}'s databases", app(TeamLinks::class)->serverDatabases($server));
    }
}
