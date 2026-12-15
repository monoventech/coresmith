<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\ManagedDatabase;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Rows\RestoreSteps;
use App\Notifications\Mail\Tone;
use App\Services\Teams\TeamLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class DatabaseRestoreNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly ManagedDatabase $database,
        public readonly bool $succeeded,
        public readonly string $when,
        public readonly ?string $error = null,
        public readonly ?string $stopped = null,
        public readonly bool $restarted = false,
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
        $name = (string) $this->database->name;
        $server = $this->database->server;
        $steps = RestoreSteps::of($this->succeeded, $this->stopped ?? null, $this->restarted ?? false);

        return (new CoresmithMail)
            ->subject($this->succeeded ? "Restored {$name} from {$this->when}" : "Restoring {$name} failed")
            ->trail($this->succeeded ? Tone::Success : Tone::Danger, $this->database->team?->name, $server?->name, $name)
            ->line($this->succeeded ? "{$name} on {$server?->name} now holds the backup from {$this->when}." : (string) $this->error)
            ->steps($steps)
            ->fact('Backup from', $steps === [] ? $this->when : null)
            ->action("Open {$name}", app(TeamLinks::class)->database($this->database))
            ->becauseOf(Preferences::SERVER_ALERTS, $this->database->team);
    }
}
