<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\DatabaseType;
use App\Models\DatabaseEngine;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Rows\EngineSteps;
use App\Notifications\Mail\Tone;
use App\Services\Database\EngineUpgrade;
use App\Services\Database\EngineUpgraders;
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
        $upgrader = app(EngineUpgraders::class)->for($this->engine->type);
        [$from, $to] = [$upgrader->label((int) ($this->upgrade['from'] ?? 0)), $upgrader->label((int) ($this->upgrade['to'] ?? 0))];
        $until = is_string($this->upgrade['kept_until'] ?? null) ? CarbonImmutable::parse($this->upgrade['kept_until'])->format('M j') : 'a week from now';

        return (new CoresmithMail)
            ->subject(match (true) {
                $worked => $back ? "{$name} on {$server->name} is back on {$to}" : "{$name} on {$server->name} now runs {$to}",
                default => $back ? "{$name} on {$server->name} couldn't go back to {$to}" : "Upgrading {$name} on {$server->name} failed",
            })
            ->trail($worked ? Tone::Success : Tone::Danger, $server->team?->name, $server->name, $name)
            ->line(match (true) {
                !$worked => (string) ($this->upgrade['error'] ?? ''),
                $back => "Its databases hold what they held before the upgrade to {$from}.",
                $this->engine->type === DatabaseType::Mysql => "A copy of {$name} {$from}'s data stays on {$server->name} until {$until}. You can go back to it from any {$name} database's page until then.",
                default => "{$name} {$from} stays on {$server->name}, stopped, until {$until}. You can go back to it from any {$name} database's page until then.",
            })
            ->steps(EngineSteps::of((array) ($this->upgrade['steps'] ?? [])))
            ->action("Open {$server->name}'s databases", app(TeamLinks::class)->serverDatabases($server))
            ->becauseOf(Preferences::SERVER_ALERTS, $server->team);
    }
}
