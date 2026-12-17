<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Models\Application;
use App\Models\ManagedDatabase;

final class MissingExtension
{
    private const ASKED_FOR = '/extension "([a-z][a-z0-9_-]{0,62})" is not available|permission denied to create extension "([a-z][a-z0-9_-]{0,62})"/';

    private const BY_WHAT_IT_BRINGS = [
        'vector' => '/type "(?:public\.)?(?:vector|halfvec|sparsevec)(?:\[\])?" does not exist|operator class "(?:public\.)?(?:vector|halfvec|sparsevec)_\w+_ops" does not exist/',
        'postgis' => '/type "(?:public\.)?(?:geometry|geography)(?:\[\])?" does not exist|function (?:public\.)?st_\w+\(.*\) does not exist/i',
        'citext' => '/type "(?:public\.)?citext(?:\[\])?" does not exist/',
        'hstore' => '/type "(?:public\.)?hstore(?:\[\])?" does not exist/',
        'ltree' => '/type "(?:public\.)?l(?:tree|query|txtquery)(?:\[\])?" does not exist/',
        'pg_trgm' => '/operator class "(?:public\.)?gi(?:n|st)_trgm_ops" does not exist|function (?:public\.)?(?:strict_)?(?:word_)?similarity\(.*\) does not exist/',
        'uuid-ossp' => '/function (?:public\.)?uuid_generate_v[1345]\w*\(.*\) does not exist/',
        'pgcrypto' => '/function (?:public\.)?(?:gen_random_bytes|gen_salt|crypt|digest|hmac|pgp_\w+)\(.*\) does not exist/',
        'unaccent' => '/function (?:public\.)?unaccent\(.*\) does not exist/',
        'btree_gist' => '/data type (?:integer|bigint|smallint|uuid|text|character varying|date|boolean) has no default operator class for access method "gist"/',
    ];

    public static function name(string $output): ?string
    {
        if (preg_match(self::ASKED_FOR, $output, $asked) === 1) {
            return $asked[1] !== '' ? $asked[1] : $asked[2];
        }

        foreach (self::BY_WHAT_IT_BRINGS as $name => $pattern) {
            if (preg_match($pattern, $output) === 1) {
                return $name;
            }
        }

        return null;
    }

    public static function reason(string $output, Application $application): ?string
    {
        $name = self::name($output);

        if ($name === null) {
            return null;
        }

        $label = PostgresExtensions::about($name)['label'] ?? $name;
        $database = self::database($application);

        return match (true) {
            self::offer($name, $application) !== null => "It needs {$label}, a PostgreSQL extension that isn't on in {$database?->name}. Turn it on under Extensions on that database's page, then deploy again.",
            $database === null => "It needs {$label}, a PostgreSQL extension that isn't on in the app's database. Turn it on there, then deploy again.",
            default => "It needs {$label}, a PostgreSQL extension Coresmith can't turn on in {$database->name}. On {$application->server?->name}, install it and run CREATE EXTENSION \"{$name}\" in {$database->name} as the postgres user, then deploy again.",
        };
    }

    /**
     * @return array{name: string, label: string}|null
     */
    public static function offer(?string $name, Application $application): ?array
    {
        $database = $name === null ? null : self::database($application);
        $about = $database?->server === null ? null : PostgresExtensions::about((string) $name);

        return $about === null || (PostgresExtensions::packaged((string) $name) && !in_array($name, PostgresExtensions::installableOn($database->server), true))
            ? null
            : ['name' => (string) $name, 'label' => $about['label']];
    }

    public static function database(Application $application): ?ManagedDatabase
    {
        return $application->databases()->with('server')->where('type', DatabaseType::Postgresql)->orderBy('databases.id')->first();
    }
}
