<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Services\Runtime\RepositoryFacts;

final class DjangoSqlite
{
    public const FILE = '/^[A-Za-z0-9][A-Za-z0-9._-]*$/';

    public const UNKNOWN = "Coresmith can't tell which SQLite file this project's settings use, so it can't keep it across deploys. Name a file right under BASE_DIR in DATABASES, such as BASE_DIR / 'db.sqlite3', or pick None.";

    private const SETTINGS = ['*/settings.py', '*/settings/*.py'];

    private const NAME = '/["\']NAME["\']\s*:\s*(?:str\(\s*)?(?:BASE_DIR\s*\/\s*["\']([A-Za-z0-9][A-Za-z0-9._-]*)["\']|os\.path\.join\(\s*BASE_DIR\s*,\s*["\']([A-Za-z0-9][A-Za-z0-9._-]*)["\']\s*\))\s*\)?(?:\s*#[^\n]*)?\s*[,}]/';

    public static function file(?RepositoryFacts $facts): ?string
    {
        foreach (self::SETTINGS as $pattern) {
            foreach ($facts?->matching($pattern) ?? [] as $source) {
                if (str_contains($source, 'django.db.backends.sqlite3') && preg_match(self::NAME, $source, $matches) === 1) {
                    return ($matches[1] ?? '') !== '' ? $matches[1] : $matches[2];
                }
            }
        }

        return null;
    }

    public static function kept(Application $application): ?string
    {
        $file = ((array) $application->stack)['sqlite_file'] ?? null;

        return $application->type === ApplicationType::Python && strtolower((string) $application->framework) === 'django' && is_string($file) && preg_match(self::FILE, $file) === 1 ? $file : null;
    }
}
