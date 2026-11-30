<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications\Mail;

use App\Models\Team;
use App\Notifications\Preferences;
use App\Services\Address\InstallationAddress;
use App\Services\Teams\TeamLinks;
use Illuminate\Notifications\Messages\MailMessage;

final class CoresmithMail extends MailMessage
{
    public static function host(): string
    {
        return InstallationAddress::normalise((string) config('app.url'));
    }

    public function trail(Tone $tone, ?string ...$crumbs): self
    {
        $this->viewData['trail'] = [
            'tone' => $tone->value,
            'crumbs' => array_values(array_filter($crumbs, fn(?string $crumb): bool => $crumb !== null && trim($crumb) !== '')),
        ];

        return $this;
    }

    public function headline(string $headline): self
    {
        $this->greeting($headline);

        return $this;
    }

    public function fact(string $label, string|int|null $value, bool $code = false): self
    {
        if ($value === null || trim((string) $value) === '') {
            return $this;
        }

        $this->viewData['facts'][] = ['label' => $label, 'value' => (string) $value, 'code' => $code];

        return $this;
    }

    public function preview(string $text): self
    {
        $this->viewData['preview'] = $text;

        return $this;
    }

    public function because(string $reason, ?string $url = null, ?string $link = null): self
    {
        $this->viewData['reason'] = ['text' => $reason, 'url' => $url, 'link' => $url === null ? null : ($link ?? 'Choose which emails you get')];

        return $this;
    }

    public function becauseOf(string $preference, ?Team $team): self
    {
        $name = (string) $team?->name;

        $reason = match ($preference) {
            Preferences::DEPLOY_FAILED => "Coresmith emails everyone on {$name} who can see an app when its deploy fails.",
            Preferences::DISK_PRESSURE => "You get disk warnings for {$name}.",
            Preferences::PROVISIONING => "You get provisioning emails for {$name}.",
            Preferences::TOGGLE_CHANGES => "You get an email when someone stops, starts or changes a toggle on an app in {$name}.",
            Preferences::WEEKLY_DIGEST => 'You get this digest every Monday.',
            default => "You get alerts about {$name}'s servers and apps.",
        };

        if (in_array($preference, Preferences::LOCKED, true)) {
            return $this->because($reason);
        }

        return $this->because($reason, app(TeamLinks::class)->notificationSettings($team));
    }

    public function becauseOwner(Team $team): self
    {
        return $this->because("You get billing emails because you own {$team->name}.");
    }
}
