<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Address;

use App\Enums\Edition;
use App\Models\Application;
use Illuminate\Support\Str;

final class AppAddressNames
{
    public const MAX = 63;

    public const RESERVED = ['www', 'mail', 'smtp', 'imap', 'pop', 'mx', 'ns1', 'ns2', 'ftp', 'autodiscover', 'autoconfig', 'webmail', 'vpn'];

    public const CLOUD_RESERVED = ['app', 'apps', 'admin', 'api', 'auth', 'account', 'accounts', 'billing', 'cdn', 'cloud', 'console', 'dashboard', 'dev', 'docs', 'help', 'id', 'login', 'logout', 'oauth', 'panel', 'password', 'portal', 'register', 'root', 'security', 'signin', 'signup', 'sso', 'staging', 'status', 'support', 'test'];

    public const ANYWHERE = ['coresmith', 'monoven', 'fuck', 'cunt', 'nigger', 'nigga', 'faggot'];

    /** @var list<string>|null */
    private static ?array $words = null;

    public function __construct(private readonly ReservedNames $reserved) {}

    public static function label(string $value): string
    {
        return trim(Str::substr(Str::slug(str_replace('.', ' ', $value)), 0, self::MAX), '-');
    }

    public static function wanted(Application $application): string
    {
        return $application->address_label ?? self::label((string) $application->name);
    }

    public static function contains(string $label, string $name): bool
    {
        return str_contains("-{$label}-", "-{$name}-");
    }

    public function for(Application $application): ?string
    {
        $label = self::wanted($application);

        return $label === '' || $this->refused($label) ? null : $label;
    }

    public function refused(string $label): bool
    {
        if (in_array($label, self::RESERVED, true)) {
            return true;
        }

        if (!Edition::current()->isCloud()) {
            return false;
        }

        if (in_array($label, self::CLOUD_RESERVED, true)) {
            return true;
        }

        foreach (self::ANYWHERE as $word) {
            if (str_contains($label, $word)) {
                return true;
            }
        }

        foreach ([...self::words(), ...array_map(self::label(...), $this->reserved->names())] as $word) {
            if ($word !== '' && self::contains($label, $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function words(): array
    {
        if (self::$words === null) {
            $lines = file(resource_path('data/blocked-names.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            self::$words = array_values(array_filter(array_map(trim(...), $lines), fn(string $line): bool => $line !== '' && !str_starts_with($line, '#')));
        }

        return self::$words;
    }
}
