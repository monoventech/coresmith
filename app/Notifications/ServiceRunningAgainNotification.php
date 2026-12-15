<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Service;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Fill;
use App\Notifications\Mail\Tone;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamLinks;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class ServiceRunningAgainNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly Service $service, public readonly CarbonImmutable $since, public readonly CarbonImmutable $started) {}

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

        return (new CoresmithMail)
            ->subject("{$service->name} is running again")
            ->trail(Tone::Success, $service->team?->name, $service->server?->name, $service->name)
            ->preview('It has been up since ' . Formats::absolute($this->started) . '.')
            ->fact('Trouble started', Formats::moment($this->since))
            ->fact('Up since', Formats::moment($this->started), fill: Fill::Success)
            ->action("Open {$service->name}", app(TeamLinks::class)->service($service))
            ->becauseOf(Preferences::SERVER_ALERTS, $service->team);
    }
}
