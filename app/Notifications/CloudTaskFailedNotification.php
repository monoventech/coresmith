<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Server;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Rows\CloudTaskSteps;
use App\Notifications\Mail\Step;
use App\Notifications\Mail\Tone;
use App\Services\Cloud\Tasks\CloudTask;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class CloudTaskFailedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Server $server,
        public readonly string $type,
        public readonly string $reason,
        public readonly ?string $step = null,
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
        $provider = $this->server->cloudProvider?->type->label() ?? 'its provider';

        $steps = $this->steps();

        $mail = (new CoresmithMail)
            ->subject(match ($this->type) {
                CloudTask::CREATE => "Creating {$name} at {$provider} failed",
                CloudTask::DESTROY => "Destroying {$name} at {$provider} failed",
                CloudTask::RESIZE => "Resizing {$name} at {$provider} failed",
                default => "Coresmith's work on {$name} at {$provider} failed",
            })
            ->trail(Tone::Danger, $this->server->team?->name, $name)
            ->line($this->reason)
            ->steps($steps)
            ->action("Open {$name}", app(TeamLinks::class)->server($this->server))
            ->becauseOf(Preferences::PROVISIONING, $this->server->team);

        return $steps !== [] ? $mail : $mail
            ->fact('Provider', $this->server->cloudProvider?->type->label())
            ->fact('Size', $this->server->provider_size)
            ->fact('Cost', Formats::monthly($this->server->provider_monthly_cost, $this->server->provider_currency));
    }

    /**
     * @return list<Step>
     */
    private function steps(): array
    {
        $data = CloudTask::of($this->server)->data ?? [];
        $step = $this->step ?? null;
        $fellBack = $step === 'recover';

        return CloudTaskSteps::of(
            $this->type,
            $fellBack ? $data['failed_step'] ?? null : $step,
            powerCycle: ($data['power_cycle'] ?? true) === true,
            startedAgain: $fellBack && ($data['started_again'] ?? false) === true,
        );
    }
}
