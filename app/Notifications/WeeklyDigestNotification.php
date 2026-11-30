<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Tone;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class WeeklyDigestNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array{deployed: int, failed: int, rollbacks: int, warnings: int}  $summary
     */
    public function __construct(public readonly array $summary) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): CoresmithMail
    {
        ['deployed' => $deployed, 'failed' => $failed, 'rollbacks' => $rollbacks, 'warnings' => $warnings] = $this->summary;
        $quiet = $deployed + $failed + $rollbacks + $warnings === 0;

        $mail = (new CoresmithMail)
            ->subject('Your week on Coresmith')
            ->trail(Tone::Neutral, now()->subWeek()->format('M j') . ' to ' . now()->format('M j'))
            ->headline($quiet ? 'A quiet week' : ($deployed === 1 ? '1 deploy went live this week' : "{$deployed} deploys went live this week"));

        if ($quiet) {
            $mail->line('No deploys, rollbacks or warnings since last Monday.');
        } else {
            $mail->preview("{$deployed} went live, {$failed} failed, {$rollbacks} " . ($rollbacks === 1 ? 'rollback' : 'rollbacks') . ", {$warnings} " . ($warnings === 1 ? 'warning' : 'warnings') . '.')
                ->fact('Went live', $deployed)
                ->fact('Failed', $failed)
                ->fact('Rollbacks', $rollbacks)
                ->fact('Warnings', $warnings);
        }

        return $mail
            ->action('Open the fleet', route('dashboard'))
            ->becauseOf(Preferences::WEEKLY_DIGEST, null);
    }
}
