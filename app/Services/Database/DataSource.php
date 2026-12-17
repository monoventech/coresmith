<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Network\ProviderMetadata;
use InvalidArgumentException;

final readonly class DataSource
{
    private const SCHEMES = [
        'postgres' => DatabaseType::Postgresql,
        'postgresql' => DatabaseType::Postgresql,
        'mysql' => DatabaseType::Mysql,
        'mariadb' => DatabaseType::Mysql,
    ];

    private const SSL_MODES = ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'];

    private function __construct(
        public string $host,
        public ?string $link = null,
        public int $port = 0,
        public string $user = '',
        #[\SensitiveParameter] public string $password = '',
        public string $name = '',
        public ?string $sslMode = null,
    ) {}

    public static function read(DatabaseType $type, #[\SensitiveParameter] string $address): self
    {
        $address = trim($address);
        $parts = parse_url($address);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = trim((string) ($parts['host'] ?? ''), '[]');

        if (!is_array($parts) || $host === '' || preg_match('/[\s\x00-\x1f\x7f"\\\\]/', $address) === 1) {
            throw new InvalidArgumentException("Coresmith can't read that address. If its password has characters such as # or /, write them percent-encoded, like %23 or %2F.");
        }

        if (ProviderMetadata::is($host)) {
            throw new InvalidArgumentException("That address belongs to your cloud provider's internal services, so there's no database there.");
        }

        if (in_array($scheme, ['http', 'https'], true)) {
            return new self($host, link: $address);
        }

        $expected = $type === DatabaseType::Postgresql ? 'postgres://' : 'mysql://';

        if ((self::SCHEMES[$scheme] ?? null) !== $type) {
            throw new InvalidArgumentException("Start the address with {$expected}, or the link to a dump with https://.");
        }

        $name = rawurldecode(ltrim((string) ($parts['path'] ?? ''), '/'));
        $user = rawurldecode((string) ($parts['user'] ?? ''));

        if ($name === '' || $user === '' || str_contains($name, '/') || str_starts_with($name, '-') || str_starts_with($user, '-') || preg_match('/[\x00-\x1f\x7f]/', $name . $user . rawurldecode((string) ($parts['pass'] ?? ''))) === 1) {
            throw new InvalidArgumentException("The address needs a user and the database's name, like {$expected}user:password@host/name.");
        }

        parse_str((string) ($parts['query'] ?? ''), $options);
        $sslMode = $options['sslmode'] ?? null;

        return new self(
            $host,
            port: (int) ($parts['port'] ?? ($type === DatabaseType::Postgresql ? PostgresDriver::PORT : MysqlDriver::PORT)),
            user: $user,
            password: rawurldecode((string) ($parts['pass'] ?? '')),
            name: $name,
            sslMode: is_string($sslMode) && in_array($sslMode, self::SSL_MODES, true) ? $sslMode : null,
        );
    }

    public function is(ManagedDatabase $database): bool
    {
        $server = $database->server;
        $here = ['localhost', '127.0.0.1', '::1', ...($server instanceof Server ? [$server->ip_address, $server->ipv6_address ?? null] : [])];

        return $this->link === null && $this->name === $database->name && in_array($this->port, [(int) $database->port, $database->portForApps()], true) && in_array($this->host, $here, true);
    }
}
