<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\DatabasePool;
use App\Models\Server;
use App\Models\User;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Fill;
use App\Notifications\Mail\Tone;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamAccess;
use App\Services\Teams\TeamLinks;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class PoolTroubleNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly Server $server, public readonly bool $working, public readonly ?CarbonInterface $since = null, public readonly ?string $problem = null) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): CoresmithMail
    {
        $databases = ($notifiable instanceof User ? app(TeamAccess::class)->databasesOn($notifiable, $this->server) : $this->server->databases())
            ->whereHas('pool', fn($pool) => $pool->whereIn('state', DatabasePool::RUNNING))->orderBy('name')->pluck('name');
        $mail = (new CoresmithMail)
            ->trail($this->working ? Tone::Success : Tone::Danger, $this->server->team?->name, $this->server->name, 'PostgreSQL')
            ->becauseOf(Preferences::SERVER_ALERTS, $this->server->team);

        $this->working
            ? $mail->subject("Connection pooling on {$this->server->name} is running again")->line('Apps that connect through it can reach their databases.')
            : $mail->subject("Connection pooling on {$this->server->name} isn't running")->line("Apps that connect through it can't reach their databases. Coresmith keeps trying to start it.");

        if ($this->problem !== null) {
            $mail->line($this->problem);
        }

        $mail->fact('Found stopped', Formats::moment($this->since), fill: $this->working ? Fill::Empty : Fill::Danger)
            ->fact($databases->count() === 1 ? 'Database' : 'Databases', Formats::some($databases->all()));

        return ($this->working ? $mail : $mail->line("You'll get one more email when it's running."))
            ->action("Open {$this->server->name}'s databases", app(TeamLinks::class)->serverDatabases($this->server));
    }
}
