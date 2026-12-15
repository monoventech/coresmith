<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\MonitorKind;
use App\Models\Server;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Rows\Reading;
use App\Notifications\Mail\Tone;
use App\Services\Monitors\MonitorLimit;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class MonitorRecoveredNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Server $server,
        public readonly MonitorKind $kind,
        public readonly int $minutes,
        public readonly ?float $latest = null,
        public readonly ?MonitorLimit $limit = null,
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
        $thing = match ($this->kind) {
            MonitorKind::Disk => 'disk space',
            MonitorKind::Memory => 'memory',
            MonitorKind::Load => 'load',
            default => 'processor',
        };
        $lasted = match (true) {
            $this->minutes <= 1 => 'a minute',
            $this->minutes < 60 => "{$this->minutes} minutes",
            default => Formats::downFor($this->minutes * 60),
        };

        $latest = $this->latest ?? null;
        $limit = $this->limit ?? null;
        $reading = $latest === null || $limit === null ? null : Reading::of($this->kind, $latest, $limit);

        return (new CoresmithMail)
            ->subject("{$name}'s {$thing} is back to normal")
            ->trail(Tone::Success, $this->server->team?->name, $name)
            ->line("It was over its limit for {$lasted}.")
            ->bar($reading)
            ->fact('Over its limit for', $reading === null ? ucfirst($lasted) : null)
            ->action("Open {$name}", app(TeamLinks::class)->server($this->server))
            ->becauseOf($this->kind === MonitorKind::Disk ? Preferences::DISK_PRESSURE : Preferences::SERVER_ALERTS, $this->server->team);
    }
}
