<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Mail;

use App\Enums\Edition;
use App\Models\InstanceSetting;
use App\Services\VaultEncryptor;
use Throwable;

final class SavedMailServer
{
    public const SETTING = 'mail_server';

    public const FAILURE = 'mail_failure';

    public static function get(): ?MailServer
    {
        $stored = Edition::current()->isCloud() ? null : json_decode((string) InstanceSetting::get(self::SETTING), true);

        if (!is_array($stored)) {
            return null;
        }

        try {
            $password = $stored['password'] === null ? null : app(VaultEncryptor::class)->decrypt($stored['password']);

            return new MailServer($stored['host'], $stored['port'], $stored['username'], $password, $stored['from']);
        } catch (Throwable) {
            return null;
        }
    }

    public static function save(MailServer $server): void
    {
        InstanceSetting::put(self::SETTING, (string) json_encode([
            'host' => $server->host,
            'port' => $server->port,
            'username' => $server->username,
            'password' => $server->password === null ? null : app(VaultEncryptor::class)->encrypt($server->password),
            'from' => $server->from,
        ]));
        InstanceSetting::put(self::FAILURE, null);
    }

    public static function forget(): void
    {
        InstanceSetting::put(self::SETTING, null);
        InstanceSetting::put(self::FAILURE, null);
    }

    public static function failed(string $reason): void
    {
        InstanceSetting::put(self::FAILURE, (string) json_encode(['reason' => $reason, 'at' => now()->toIso8601String()]));
    }

    public static function worked(): void
    {
        if (self::failure() !== null) {
            InstanceSetting::put(self::FAILURE, null);
        }
    }

    /**
     * @return array{reason: string, at: string}|null
     */
    public static function failure(): ?array
    {
        $stored = json_decode((string) InstanceSetting::get(self::FAILURE), true);

        return is_array($stored) ? $stored : null;
    }
}
