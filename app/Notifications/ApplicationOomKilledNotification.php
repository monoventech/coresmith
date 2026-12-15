<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\AppSize;
use App\Models\Application;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Tone;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamLinks;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class ApplicationOomKilledNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Application $application,
        public readonly string $process,
        public readonly int $limitMb,
        public readonly CarbonImmutable $at,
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
        $application = $this->application;
        $size = ucfirst((AppSize::tryFrom((string) $application->app_size) ?? AppSize::Small)->value);

        return (new CoresmithMail)
            ->subject("{$application->name} ran out of memory")
            ->trail(Tone::Warning, $application->team?->name, $application->server?->name, $application->name)
            ->preview("The {$this->process} process went over its {$this->limitMb} MB memory limit on " . Formats::absolute($this->at) . ', so it was started again.')
            ->line('One process went over its memory limit, so it was started again.')
            ->fact('Process', $this->process)
            ->fact('Memory limit', "{$this->limitMb} MB")
            ->fact('Stopped at', Formats::moment($this->at))
            ->line("If it keeps happening, the app needs more memory than the {$size} size gives it.")
            ->action("Open {$application->name}", app(TeamLinks::class)->application($application))
            ->becauseOf(Preferences::SERVER_ALERTS, $application->team);
    }
}
