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

final class ServiceOutOfMemoryNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly Service $service, public readonly int $limitMb, public readonly CarbonImmutable $at) {}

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
            ->subject("{$service->name} ran out of memory")
            ->trail(Tone::Warning, $service->team?->name, $service->server?->name, $service->name)
            ->preview('It went over its ' . Formats::size($this->limitMb) . ' memory limit on ' . Formats::absolute($this->at) . ', so the server stopped the process using the most.')
            ->line('It went over its memory limit, so the server stopped the process using the most.')
            ->fact('Memory limit', Formats::size($this->limitMb))
            ->fact('Stopped at', Formats::moment($this->at), fill: Fill::Warning)
            ->line('If it keeps happening, raise the limit on its page.')
            ->action("Open {$service->name}", app(TeamLinks::class)->service($service))
            ->becauseOf(Preferences::SERVER_ALERTS, $service->team);
    }
}
