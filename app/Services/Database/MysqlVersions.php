<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Models\Server;

final class MysqlVersions
{
    public const PACKAGES = 'mysql-server mysql mysql-common mysql-errmsg';

    public const ORACLE_ARCH = 'x86_64';

    private const MODULES = [
        'rocky' => ['9' => [800 => 804]],
        'almalinux' => ['9' => [800 => 804]],
    ];

    private const ORACLE = [
        'ubuntu' => ['22' => [800 => 804], '24' => [800 => 804]],
    ];

    public static function canChangeOn(Server $server): bool
    {
        return !MysqlDriver::isMariaDb($server->os_name) && (self::modular($server) || self::fromOracle($server));
    }

    public static function modular(Server $server): bool
    {
        return self::system(self::MODULES, $server) !== [];
    }

    public static function fromOracle(Server $server): bool
    {
        return self::system(self::ORACLE, $server) !== [];
    }

    public static function major(?string $version): ?int
    {
        return $version !== null && preg_match('/^(\d+)\.(\d+)/', $version, $major) === 1 ? (int) $major[1] * 100 + (int) $major[2] : null;
    }

    public static function label(int $major): string
    {
        return intdiv($major, 100) . '.' . $major % 100;
    }

    /**
     * @return list<int>
     */
    public static function newerThan(Server $server, ?string $version): array
    {
        $to = self::upgradesOn($server)[self::major($version) ?? 0] ?? null;

        return $to === null ? [] : [$to];
    }

    public static function startsOn(Server $server, int $major): bool
    {
        return in_array($major, self::upgradesOn($server), true);
    }

    public static function reachableOn(Server $server, int $major): bool
    {
        return array_key_exists($major, self::system(self::ORACLE, $server) + self::system(self::MODULES, $server)) || self::startsOn($server, $major);
    }

    public static function note(Server $server, ?string $version): ?string
    {
        $to = self::system(self::ORACLE, $server)[self::major($version) ?? 0] ?? null;
        $arch = self::arch($server);

        return $to === null || $arch === null || $arch === self::ORACLE_ARCH ? null : self::onlyOnX86($server->name, $arch, $to);
    }

    public static function onlyOnX86(string $name, string $arch, int $to): string
    {
        $label = self::label($to);
        $kind = match ($arch) {
            'aarch64' => 'an Arm server',
            '' => 'not one',
            default => "a {$arch} server",
        };

        return "Oracle makes MySQL {$label} for Ubuntu only for x86_64 servers, and {$name} is {$kind}. To run {$label}, restore a backup as a new database on a server with Ubuntu 26.04, which comes with it.";
    }

    public static function stream(Server $server, ?string $version): ?string
    {
        $major = self::major($version);

        return $major === null ? null : self::streamFor($server, $major);
    }

    /**
     * @return list<int>
     */
    public static function readers(int $major): array
    {
        $later = [];

        foreach ([...self::MODULES, ...self::ORACLE] as $versions) {
            foreach ($versions as $upgrades) {
                $later[] = $upgrades[$major] ?? $major;
            }
        }

        return array_values(array_unique([$major, ...$later]));
    }

    public static function streamFor(Server $server, int $major): ?string
    {
        return in_array($major, self::system(self::MODULES, $server), true) ? 'mysql:' . self::label($major) : null;
    }

    /**
     * @return array<int, int>
     */
    private static function upgradesOn(Server $server): array
    {
        $arch = self::arch($server);

        return match (true) {
            self::modular($server) => self::system(self::MODULES, $server),
            $arch === null || $arch === self::ORACLE_ARCH => self::system(self::ORACLE, $server),
            default => [],
        };
    }

    /**
     * @param  array<string, array<string, array<int, int>>>  $systems
     * @return array<int, int>
     */
    private static function system(array $systems, Server $server): array
    {
        return $systems[(string) $server->os_name][(string) (int) $server->os_version] ?? [];
    }

    private static function arch(Server $server): ?string
    {
        $arch = ((array) $server->meta)['arch'] ?? null;

        return is_string($arch) && $arch !== '' ? $arch : null;
    }
}
