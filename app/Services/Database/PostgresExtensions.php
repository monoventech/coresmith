<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Exceptions\ExtensionRefused;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\SafeName;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHResult;
use Illuminate\Support\Str;

final class PostgresExtensions
{
    public const SECONDS = 600;

    private const OFFERED = [
        'vector' => ['pgvector', 'Keeps embeddings and finds the closest ones, for AI features and search by meaning.'],
        'postgis' => ['PostGIS', 'Places on a map, with distances and areas.'],
        'pg_trgm' => ['pg_trgm', 'Finds words that are spelled almost the same, and speeds up LIKE searches.'],
        'citext' => ['citext', 'Text that treats upper and lower case as the same, such as email addresses.'],
        'unaccent' => ['unaccent', 'Searches that find é when someone types e.'],
        'hstore' => ['hstore', 'Many named values in one column.'],
        'ltree' => ['ltree', 'Trees, such as categories inside categories.'],
        'pgcrypto' => ['pgcrypto', 'Hashing and encryption inside the database.'],
        'uuid-ossp' => ['uuid-ossp', 'Makes UUIDs.'],
        'btree_gin' => ['btree_gin', 'One index over ordinary columns and lists or JSON together.'],
        'btree_gist' => ['btree_gist', 'Rules such as no two bookings at the same time.'],
    ];

    private const FIXED = ['postgis_topology'];

    private const PACKAGES = ['vector' => 'postgresql-%s-pgvector', 'postgis' => 'postgresql-%s-postgis-3', 'postgis_topology' => 'postgresql-%s-postgis-3'];

    private const RED_HAT_PACKAGES = ['vector' => 'pgvector_%s'];

    private const NAME = '/^[a-z][a-z0-9_-]{0,62}$/D';

    private const SAYS = 'coresmith-extension:';

    public const SHADOWED = <<<'SQL'
        WITH places AS (SELECT to_regnamespace('public')::oid AS place UNION SELECT extnamespace FROM pg_extension WHERE extnamespace <> 'pg_catalog'::regnamespace)
        SELECT name FROM (
            SELECT p.proname::text AS name FROM pg_proc p JOIN places ON places.place = p.pronamespace JOIN pg_proc own ON own.proname = p.proname AND own.pronamespace = 'pg_catalog'::regnamespace WHERE NOT EXISTS (SELECT FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e')
            UNION SELECT o.oprname::text FROM pg_operator o JOIN places ON places.place = o.oprnamespace JOIN pg_operator own ON own.oprname = o.oprname AND own.oprnamespace = 'pg_catalog'::regnamespace WHERE NOT EXISTS (SELECT FROM pg_depend d WHERE d.classid = 'pg_operator'::regclass AND d.objid = o.oid AND d.deptype = 'e')
        ) planted ORDER BY name LIMIT 1
        SQL;

    private const ON = <<<'BASH'
        set -u
        cd /
        export DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l
        say() { echo "coresmith-extension: $*"; }
        ask() { sudo -u postgres env PGOPTIONS='-c search_path=pg_catalog' psql -X -At -v ON_ERROR_STOP=1 "$@"; }

        BASH;

    private const TURN_ON = <<<'BASH'
        base=$1; name=$2; package=$3; shadowed=$4; where=$5; schema=$6
        there() { [ "$(ask -d "$base" -c "SELECT count(*) FROM pg_available_extensions WHERE name = '$name'")" = 1 ]; }
        if ! there && [ -n "$package" ]; then
            major=$(ask -d "$base" -c "SELECT current_setting('server_version_num')::int / 10000") || { say unread; exit 3; }
            if command -v dnf > /dev/null && [ ! -x "/usr/pgsql-$major/bin/postgres" ]; then say absent; exit 3; fi
            repository "$major"
            packages "$(printf "$package" "$major")" || exit 3
        fi
        there || { say absent; exit 3; }
        planted=$(ask -d "$base" -c "$shadowed") || { say unread; exit 3; }
        [ -z "$planted" ] || { say "planted $planted"; exit 3; }
        if [ -n "$schema" ]; then
            owned=$(ask -q -d "$base" -c "CREATE SCHEMA IF NOT EXISTS \"$schema\"" -c "SELECT nspowner = current_user::regrole FROM pg_namespace WHERE nspname = '$schema'" 2> /dev/null) || { say unread; exit 3; }
            [ "$owned" = t ] || { say "planted $schema"; exit 3; }
        fi
        said=$(ask -d "$base" -c "CREATE EXTENSION IF NOT EXISTS \"$name\" $where CASCADE" 2>&1) || { say "refused $(printf '%s\n' "$said" | grep -m 1 'ERROR:')"; exit 3; }
        BASH;

    private const TURN_OFF = <<<'BASH'
        base=$1; name=$2
        said=$(ask -d "$base" -c "DROP EXTENSION IF EXISTS \"$name\"" 2>&1) || { printf '%s\n' "$said"; say "used $(printf '%s\n' "$said" | grep -m 1 -oE 'DETAIL: .*')"; exit 3; }
        BASH;

    /**
     * @return array{label: string, about: string}|null
     */
    public static function about(string $name): ?array
    {
        return isset(self::OFFERED[$name]) ? ['label' => self::OFFERED[$name][0], 'about' => self::OFFERED[$name][1]] : null;
    }

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::OFFERED);
    }

    public static function packaged(string $name): bool
    {
        return isset(self::PACKAGES[$name]);
    }

    /**
     * @return list<string>
     */
    public static function installableOn(Server $server): array
    {
        return self::installableWith($server, PostgresVersions::major(DatabaseEngine::of($server, DatabaseType::Postgresql)->version));
    }

    /**
     * @return list<string>
     */
    public static function installableWith(Server $server, ?int $major): array
    {
        return match (true) {
            !PostgresVersions::canChangeOn($server) => [],
            !PostgresVersions::redHat($server) => array_keys(self::PACKAGES),
            default => in_array($major, [null, PostgresVersions::shippedOn($server)], true) ? [] : array_keys(self::RED_HAT_PACKAGES),
        };
    }

    /**
     * @param  list<string>  $available
     * @return list<string>
     */
    public static function offeredOn(Server $server, array $available): array
    {
        return array_values(array_intersect(self::names(), [...$available, ...self::installableOn($server)]));
    }

    /**
     * @param  array<string, mixed>|null  $reading
     * @param  array{state: string, name: string, on: bool, error: string|null}|null  $change
     * @return array{on: list<array{name: string, label: string, about: string|null, version: string, can_turn_off: bool}>, offered: list<array{name: string, label: string, about: string}>, restarts: list<string>, change: array{state: string, label: string, on: bool, error: string|null}|null, can_change: bool}|null
     */
    public function present(User $viewer, ManagedDatabase $database, ?array $reading, ?array $change): ?array
    {
        if ($database->type !== DatabaseType::Postgresql || !is_array($reading['extensions'] ?? null) || $database->server === null) {
            return null;
        }

        $on = $reading['extensions'];
        $mayChange = $viewer->can('configure', $database);
        $offered = array_values(array_diff(self::offeredOn($database->server, (array) ($reading['available'] ?? [])), array_keys($on)));

        return !$mayChange && $on === [] ? null : [
            'on' => array_map(fn(string $name, string $version): array => ['name' => $name, 'label' => self::about($name)['label'] ?? $name, 'about' => self::about($name)['about'] ?? null, 'version' => $version, 'can_turn_off' => self::about($name) !== null], array_keys($on), $on),
            'offered' => array_map(fn(string $name): array => ['name' => $name, ...(self::about($name) ?? ['label' => $name, 'about' => ''])], $offered),
            'restarts' => PostgresVersions::redHat($database->server) ? array_values(array_map(fn(string $name): string => self::about($name)['label'] ?? $name, array_diff(array_intersect(self::installableOn($database->server), $offered), (array) ($reading['available'] ?? [])))) : [],
            'change' => $change === null ? null : ['state' => $change['state'], 'label' => self::about($change['name'])['label'] ?? $change['name'], 'on' => $change['on'], 'error' => $change['error']],
            'can_change' => $mayChange,
        ];
    }

    public function turnOn(SSHConnection $connection, ManagedDatabase $database, string $name, ?string $schema = null): void
    {
        $redHat = PostgresVersions::redHat($connection->server());
        $package = in_array($name, self::installableOn($connection->server()), true) ? ($redHat ? self::RED_HAT_PACKAGES : self::PACKAGES)[$name] : '';

        $this->run($connection, $database, $name, ($redHat ? PostgresRepository::RED_HAT : PostgresRepository::FUNCTIONS) . self::TURN_ON, $package, self::SHADOWED, in_array($name, self::FIXED, true) ? '' : 'SCHEMA "' . SafeName::assertDatabaseIdentifier($schema ?? 'public') . '"', (string) $schema);
    }

    public function turnOff(SSHConnection $connection, ManagedDatabase $database, string $name): void
    {
        $this->run($connection, $database, $name, self::TURN_OFF);
    }

    private function run(SSHConnection $connection, ManagedDatabase $database, string $name, string $script, string ...$arguments): void
    {
        $base = SafeName::assertDatabaseIdentifier((string) $database->name);
        $name = preg_match(self::NAME, $name) === 1 ? $name : throw new ExtensionRefused("{$name} isn't the name of an extension.");
        $result = $connection->execute('bash -c ' . implode(' ', array_map(escapeshellarg(...), [self::ON . $script, 'extension', $base, $name, ...$arguments])), sudo: true, timeout: self::SECONDS);

        if ($result->failed()) {
            throw new ExtensionRefused($this->reason($result, $database, $name));
        }
    }

    private function reason(SSHResult $result, ManagedDatabase $database, string $name): string
    {
        $label = self::about($name)['label'] ?? $name;
        $server = (string) $database->server?->name;
        $said = preg_match('/^' . self::SAYS . ' (install|absent|planted|refused|used|unread) ?(.*)$/m', $result->output, $line) === 1 ? $line : [null, '', ''];
        $detail = Str::limit(trim((string) preg_replace('/^(?:E|ERROR|DETAIL):\s*/', '', $said[2])), 200);

        return match ($said[1]) {
            'install' => "Coresmith couldn't install {$label} on {$server}." . ($detail === '' ? '' : " It said: {$detail}"),
            'absent' => "{$server}'s system doesn't have {$label} for the PostgreSQL it runs.",
            'planted' => "{$database->name} has something of its own called {$detail}, which is also one of PostgreSQL's names. Rename or remove it first, because {$label} could run it while it's being set up.",
            'used' => "{$label} is in use, so it stays on." . ($detail === '' ? '' : " PostgreSQL says: {$detail}"),
            'refused' => "PostgreSQL didn't turn {$label} on." . ($detail === '' ? '' : " It said: {$detail}"),
            default => "Coresmith couldn't reach PostgreSQL on {$server}. Check it's running, then try again.",
        };
    }
}
