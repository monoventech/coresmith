<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications;

use App\Models\User;

final class Preferences
{
    public const DEPLOY_FAILED = 'deploy_failed';

    public const DISK_PRESSURE = 'disk_pressure';

    public const SERVER_ALERTS = 'server_alerts';

    public const PROVISIONING = 'provisioning';

    public const TOGGLE_CHANGES = 'toggle_changes';

    public const WEEKLY_DIGEST = 'weekly_digest';

    public const DEFAULTS = [
        self::DEPLOY_FAILED => true,
        self::DISK_PRESSURE => true,
        self::SERVER_ALERTS => true,
        self::PROVISIONING => true,
        self::TOGGLE_CHANGES => true,
        self::WEEKLY_DIGEST => false,
    ];

    public const LOCKED = [self::DEPLOY_FAILED];

    public const LABELS = [
        self::DEPLOY_FAILED => 'Deploy failed',
        self::DISK_PRESSURE => 'Disk warnings',
        self::SERVER_ALERTS => 'Server problems',
        self::PROVISIONING => 'Provisioning',
        self::TOGGLE_CHANGES => 'Toggle changes',
        self::WEEKLY_DIGEST => 'Weekly digest',
    ];

    public const DESCRIPTIONS = [
        self::DEPLOY_FAILED => 'Email immediately when any phase fails',
        self::DISK_PRESSURE => "When a server's disk passes its limit, again at 95%, and when it's back to normal",
        self::SERVER_ALERTS => "A server stops answering or passes a monitor's limit, an app stops answering or is killed for memory, a service keeps stopping, a check-in link goes quiet, a cron job fails or doesn't start on time, a certificate is about to expire, a database isn't backed up, or a database restore finishes or fails",
        self::PROVISIONING => "When a server is ready, provisioning stops partway, or its provider can't create, resize or destroy it",
        self::TOGGLE_CHANGES => 'When someone stops, starts or puts an app into maintenance',
        self::WEEKLY_DIGEST => 'Deploys, rollbacks and warnings, every Monday',
    ];

    /**
     * @return array<string, bool>
     */
    public static function for(User $user): array
    {
        $stored = (array) $user->notification_preferences;
        $preferences = [];

        foreach (self::DEFAULTS as $key => $default) {
            $preferences[$key] = in_array($key, self::LOCKED, true) ? true : (bool) ($stored[$key] ?? $default);
        }

        return $preferences;
    }

    public static function wants(User $user, string $key): bool
    {
        return self::for($user)[$key] ?? false;
    }
}
