<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\MonitorKind;
use App\Jobs\DeployApplication;
use App\Models\Server;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Rows\Reading;
use App\Notifications\Mail\Tone;
use App\Services\Deployment\ReleasePaths;
use App\Services\Monitors\MonitorLimits;
use App\Services\Teams\TeamLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class DiskPressureNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Server $server,
        public readonly int $percent,
        public readonly bool $critical = false,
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
        $limit = DeployApplication::DISK_ABORT_PERCENT;

        return (new CoresmithMail)
            ->subject("{$name}'s disk is {$this->percent}% full" . ($this->critical ? ', so deploys are paused' : ''))
            ->trail($this->critical ? Tone::Danger : Tone::Warning, $this->server->team?->name, $name)
            ->line($this->critical
                ? "Coresmith won't deploy to a server once its disk is {$limit}% full, so deploys to {$name} fail until you free some space."
                : "Deploys stop at {$limit}%, so there's still room, but not much.")
            ->line('Coresmith already prunes each app to its last ' . ReleasePaths::KEEP_RELEASES . ' releases, plus the live one.')
            ->bar(Reading::disk($this->percent, app(MonitorLimits::class)->for($this->server, MonitorKind::Disk)->threshold))
            ->action("Open {$name}", app(TeamLinks::class)->server($this->server))
            ->becauseOf(Preferences::DISK_PRESSURE, $this->server->team);
    }
}
