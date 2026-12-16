<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\ManagedDatabase;
use App\Models\SqliteDatabase;
use App\Models\Team;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Fill;
use App\Notifications\Mail\Tone;
use App\Services\Teams\TeamLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class BackupsFailedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const LISTED = 10;

    public bool $deleteWhenMissingModels = true;

    /**
     * @param  list<array{id: string, name: string, server: string, last: string|null, problem: string|null}>  $databases
     */
    public function __construct(public readonly Team $team, public readonly array $databases) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): CoresmithMail
    {
        $count = count($this->databases);
        $first = $this->databases[0];
        $one = $count === 1;

        $mail = (new CoresmithMail)
            ->subject($one ? "{$first['name']} wasn't backed up" : "{$count} databases weren't backed up")
            ->trail(Tone::Danger, $this->team->name, $one ? $first['server'] : null, $one ? $first['name'] : null)
            ->line($one ? (string) $first['problem'] : "Coresmith couldn't back these up. Each one's page says why.");

        foreach (array_slice($this->databases, 0, self::LISTED) as $database) {
            $mail->fact($one ? 'Last good backup' : "{$database['name']} on {$database['server']}", self::last($database['last'], $one), fill: Fill::Danger);
        }

        if ($count > self::LISTED) {
            $mail->line('And ' . ($count - self::LISTED) . ' more.');
        }

        $mail->line($one ? "You'll get one more email when it's backed up again." : "You'll get one more email when they're backed up again.");

        return self::open($mail, $this->team, $this->databases)->becauseOf(Preferences::SERVER_ALERTS, $this->team);
    }

    /**
     * @param  list<array{id: string, name: string}>  $databases
     */
    public static function open(CoresmithMail $mail, Team $team, array $databases): CoresmithMail
    {
        $database = count($databases) === 1 ? ManagedDatabase::query()->find($databases[0]['id']) ?? SqliteDatabase::query()->find($databases[0]['id']) : null;

        return $database === null
            ? $mail->action('Open Coresmith', app(TeamLinks::class)->fleet($team))
            : $mail->action("Open {$database->name}", app(TeamLinks::class)->database($database));
    }

    private static function last(?string $last, bool $one): string
    {
        if ($last === null) {
            return $one ? 'None yet' : 'No backup yet';
        }

        return $one ? $last : "Last good backup {$last}";
    }
}
