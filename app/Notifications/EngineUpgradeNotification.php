<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\DatabaseEngine;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Rows\EngineSteps;
use App\Notifications\Mail\Tone;
use App\Services\Database\EngineUpgrade;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamLinks;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class EngineUpgradeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    /**
     * @param  array<string, mixed>  $upgrade
     */
    public function __construct(public readonly DatabaseEngine $engine, public readonly array $upgrade) {}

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
        $worked = ($this->upgrade['state'] ?? null) === EngineUpgrade::DONE;
        $back = (bool) ($this->upgrade['back'] ?? false);
        $to = (string) ($this->upgrade['to'] ?? '');
        $until = is_string($this->upgrade['kept_until'] ?? null) ? CarbonImmutable::parse($this->upgrade['kept_until']) : null;

        $mail = (new CoresmithMail)
            ->subject(match (true) {
                $worked => $back ? "{$name} on {$server->name} is back on {$to}" : "{$name} on {$server->name} now runs {$to}",
                default => $back ? "{$name} on {$server->name} couldn't go back to {$to}" : "Upgrading {$name} on {$server->name} failed",
            })
            ->trail($worked ? Tone::Success : Tone::Danger, $server->team?->name, $server->name, $name)
            ->line(match (true) {
                !$worked => (string) ($this->upgrade['error'] ?? ''),
                $back => "Its databases hold what they held before the upgrade to {$this->upgrade['from']}.",
                default => "{$name} {$this->upgrade['from']} stays on {$server->name}, stopped, for a week. Until then you can go back to it from any {$name} database's page.",
            })
            ->steps(EngineSteps::of((array) ($this->upgrade['steps'] ?? [])));

        return $mail
            ->fact('Runs', $this->engine->version)
            ->fact('Old version removed', $worked && !$back ? Formats::moment($until) : null)
            ->action("Open {$server->name}'s databases", app(TeamLinks::class)->serverDatabases($server))
            ->becauseOf(Preferences::SERVER_ALERTS, $server->team);
    }
}
