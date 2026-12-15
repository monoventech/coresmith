<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Application;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Fill;
use App\Notifications\Mail\Tone;
use App\Services\Panel\Formats;
use App\Services\Server\CertificateCheck;
use App\Services\Teams\TeamLinks;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class CertificateExpiringNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Application $application,
        public readonly string $domain,
        public readonly int $days,
        public readonly ?CarbonImmutable $expires = null,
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
        $application = $this->application;
        $server = $application->server;
        $expired = $this->days < 0;

        return (new CoresmithMail)
            ->subject("The certificate for {$this->domain} " . CertificateCheck::expiry($this->days))
            ->trail($this->days <= 1 ? Tone::Danger : Tone::Warning, $application->team?->name, $server?->name, $application->name)
            ->line('Coresmith renews certificates on ' . $server?->name . ' well before they expire, so something stopped this one from renewing.')
            ->line("Check that {$this->domain} still points at {$server?->ip_address} and that ports 80 and 443 are open.")
            ->fact('Time left', match (true) {
                $expired => null,
                $this->days === 0 => 'Less than a day',
                $this->days === 1 => '1 day',
                default => "{$this->days} days",
            }, fill: $this->days <= 1 ? Fill::Danger : Fill::Warning)
            ->fact($expired ? 'Expired' : 'Expires', Formats::moment($this->expires ?? null), fill: $expired ? Fill::Danger : Fill::Empty)
            ->action("Open {$application->name}", app(TeamLinks::class)->application($application))
            ->becauseOf(Preferences::SERVER_ALERTS, $application->team);
    }
}
