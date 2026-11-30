<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Deployment;
use App\Notifications\Mail\CoresmithMail;
use App\Notifications\Mail\Tone;
use App\Services\Deployment\DeploymentPhases;
use App\Services\Panel\DeploymentPresenter;
use App\Services\Panel\Formats;
use App\Services\Teams\TeamLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class DeploymentFailedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly Deployment $deployment) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): CoresmithMail
    {
        $deployment = $this->deployment;
        $application = $deployment->application;
        $server = $application->server?->name;
        $failed = collect(app(DeploymentPhases::class)->states($deployment))->firstWhere('state', 'failed');
        $reached = DeploymentPresenter::reachedUsers($deployment);

        return (new CoresmithMail)
            ->subject($reached ? "{$application->name} failed to deploy after going live" : "{$application->name} failed to deploy, nothing changed")
            ->trail(Tone::Danger, $application->team?->name, $server, $application->name)
            ->headline($reached ? "{$application->name} failed after going live" : "{$application->name} failed to deploy")
            ->line($reached
                ? "It failed on {$server} after the switch, so the new release is the one serving now. Check its processes on the app's page."
                : 'It failed ' . self::moment($failed['key'] ?? null) . " on {$server}. The current release kept serving the whole time, so no one saw an error page.")
            ->fact('Commit', $deployment->commit_hash === null ? null : substr($deployment->commit_hash, 0, 7), code: true)
            ->fact('Message', Formats::subject($deployment->commit_message))
            ->fact('Author', $deployment->commit_author)
            ->fact('Branch', $deployment->branch, code: true)
            ->action('Read the log', app(TeamLinks::class)->deployment($application, $deployment))
            ->becauseOf(Preferences::DEPLOY_FAILED, $application->team);
    }

    private static function moment(?string $phase): string
    {
        return match ($phase) {
            null => 'during the deploy',
            DeploymentPhases::HEALTH => 'at the health check',
            default => 'while ' . (DeploymentPhases::PROGRESS[$phase] ?? 'deploying'),
        };
    }
}
