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

    public static function label(string $value): string
    {
        return trim(Str::substr(Str::slug($value), 0, self::MAX), '-');
    }

    /**
     * @return list<string>
     */
    public function candidates(Application $application): array
    {
        $handle = self::label((string) ($application->handle ?: $application->name));
        $team = self::label((string) $application->team?->slug);
        $labels = [$handle];

        if ($team !== '' && $handle !== '') {
            $labels[] = self::fit($handle, '-' . $team);

            for ($n = 2; $n <= 9; $n++) {
                $labels[] = self::fit($handle, "-{$team}-{$n}");
            }
        }

        $labels[] = 'app-' . substr(strtolower((string) $application->getKey()), -8);

        return array_values(array_unique(array_filter($labels, fn(string $label): bool => $label !== '' && !$this->refused($label))));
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

        $padded = "-{$label}-";

        foreach ([...self::words(), ...self::named()] as $word) {
            if (str_contains($padded, "-{$word}-")) {
                return true;
            }
        }

        return false;
    }

    private static function fit(string $base, string $suffix): string
    {
        return rtrim(Str::substr($base, 0, self::MAX - strlen($suffix)), '-') . $suffix;
    }

    /**
     * @return list<string>
     */
    private static function named(): array
    {
        return array_values(array_filter(array_map(self::label(...), explode(',', (string) config('coresmith.app_domains.blocked')))));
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
