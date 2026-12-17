<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\DatabaseEngine;
use App\Models\DatabaseReplica;
use App\Models\User;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Fill;
use App\Notifications\Mail\Tone;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamAccess;
use App\Services\Teams\TeamLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class EngineTroubleNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly DatabaseEngine $engine, public readonly string $trouble, public readonly ?int $open = null, public readonly ?int $most = null) {}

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
        $databases = ($notifiable instanceof User ? app(TeamAccess::class)->databasesOn($notifiable, $server) : $server->databases())->where('type', $this->engine->type)->orderBy('name')->pluck('name');
        $down = $this->trouble === DatabaseEngine::DOWN;
        $mail = (new CoresmithMail)->trail($down ? Tone::Danger : Tone::Warning, $server->team?->name, $server->name, $name)->becauseOf(Preferences::SERVER_ALERTS, $server->team);

        if ($down) {
            $mail->subject("{$name} on {$server->name} isn't running")
                ->line("Apps can't reach their {$name} databases. Open one of them to start {$name} again, and read its log to see why it stopped.")
                ->fact('Found stopped', Formats::moment($this->engine->trouble_since), fill: Fill::Danger);
            $replica = DatabaseReplica::waitsFor($server, $this->engine->type);
            $replica === null || $mail->line($replica);
        } else {
            $mail->subject("{$name} on {$server->name} is almost out of connections")
                ->line("When none are left, apps can't reach their databases. Raise the limit under Memory and connections on a database's page, or let each app open fewer.");

            if ($this->open !== null && $this->most !== null) {
                $mail->count('Connections open', $this->open, Fill::Warning)->fact('The most it takes', number_format($this->most));
            }
        }

        $mail->fact($databases->count() === 1 ? 'Database' : 'Databases', Formats::some($databases->all()));

        return $mail
            ->line($down ? "You'll get one more email when it's running." : "That's the only email about it, unless connections drop and run short again.")
            ->action("Open {$server->name}'s databases", app(TeamLinks::class)->serverDatabases($server));
    }
}
