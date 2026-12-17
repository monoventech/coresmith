<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\DatabaseReplica;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Fill;
use App\Notifications\Mail\Tone;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class ReplicaNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const STOPPED = 'stopped';

    public const FAILED = 'failed';

    public const FOLLOWS = 'follows';

    public const SWITCHED = 'switched';

    public const NOT_SWITCHED = 'not_switched';

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly DatabaseReplica $replica, public readonly string $what, public readonly ?string $error = null) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): CoresmithMail
    {
        $server = $this->replica->server;
        $engine = $this->replica->engine();
        [$live, $other] = [(string) $server?->name, (string) $this->replica->replicaServer?->name];
        $good = in_array($this->what, [self::FOLLOWS, self::SWITCHED], true);
        $mail = (new CoresmithMail)
            ->trail($good ? Tone::Success : Tone::Danger, $server?->team?->name, $live, $engine)
            ->becauseOf(Preferences::SERVER_ALERTS, $server?->team);

        match ($this->what) {
            self::FOLLOWS => $mail->subject("The replica of {$engine} on {$live} is up to date again")->line("{$other} has every change again, so you can switch to it."),
            self::SWITCHED => $mail->subject("{$engine} moved from {$other} to {$live}")->line("{$live} holds the live databases now." . ($this->replica->state === DatabaseReplica::RETURNING ? " {$other} becomes the replica once it answers again." : " {$other} is the replica.")),
            self::NOT_SWITCHED => $mail->subject("Switching {$engine} from {$live} to {$other} failed")->line((string) $this->error),
            self::FAILED => $mail->subject("Coresmith couldn't make the replica of {$engine} on {$live}")->line((string) $this->error)->line("Your databases on {$live} aren't affected."),
            default => $mail->subject("The replica of {$engine} on {$live} stopped following")->line((string) $this->error)->line("Your databases on {$live} aren't affected. Coresmith keeps trying, and you'll get one more email when the replica is up to date."),
        };

        $mail->fact('Live', $live, fill: $good ? Fill::Success : Fill::Empty)
            ->fact('Replica', $other, fill: $good ? Fill::Empty : Fill::Danger);

        if ($this->what === self::STOPPED && $this->replica->current_until !== null) {
            $mail->fact('Has every change up to', Formats::moment($this->replica->current_until));
        }

        return $server === null ? $mail : $mail->action("Open {$live}'s databases", app(TeamLinks::class)->serverDatabases($server));
    }
}
