<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Jobs\RestoreDatabase;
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

    /**
     * @param  array<string, string>  $steps
     */
    public function __construct(
        public readonly ManagedDatabase $database,
        public readonly bool $succeeded,
        public readonly string $when,
        public readonly ?string $error = null,
        public readonly array $steps = [],
        public readonly ?string $import = null,
        public readonly ?string $back = null,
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
        $states = $this->steps ?? [];
        $steps = RestoreSteps::of($states);
        $import = $this->import ?? null;
        $back = $this->back ?? null;
        $down = $this->succeeded && ($states['starting'] ?? null) === RestoreSteps::FAILED;

        $mail = (new CoresmithMail)
            ->subject(match (true) {
                $back !== null => $this->succeeded ? "{$name} holds {$back} as it was at {$this->when} UTC" : "Going back to {$this->when} UTC failed for {$back}",
                $import !== null => $this->succeeded ? "Imported {$import}'s data into {$name}" : "Importing into {$name} failed",
                default => $this->succeeded ? "Restored {$name} from {$this->when}" : "Restoring {$name} failed",
            })
            ->trail(match (true) {
                $down => Tone::Warning,
                $this->succeeded => Tone::Success,
                default => Tone::Danger,
            }, $this->database->team?->name, $server?->name, $name)
            ->line(match (true) {
                !$this->succeeded => (string) $this->error,
                $back !== null => "It's a new database on {$server?->name}, with a user and password of its own. {$back} wasn't touched.",
                default => "{$name} on {$server?->name} now holds " . ($import === null ? "the backup from {$this->when}." : "the data from {$import}."),
            })
            ->steps($steps)
            ->fact('Backup from', $steps === [] && $import === null && $back === null ? $this->when : null);

        if ($down) {
            $mail->line(RestoreDatabase::APP_STAYED_DOWN);
        }

        return $mail
            ->action("Open {$name}", app(TeamLinks::class)->database($this->database))
            ->becauseOf(Preferences::SERVER_ALERTS, $this->database->team);
    }
}
