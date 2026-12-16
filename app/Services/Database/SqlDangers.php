<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

final class SqlDangers
{
    public const MOST = 5;

    private const ASIDES = '~--[^\n]*|/\*.*?\*/|\$(\w*)\$.*?\$\1\$|\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"]|"")*"|`(?:[^`]|``)*`~s';

    /**
     * @return list<string>
     */
    public static function in(string $sql): array
    {
        $plain = (string) preg_replace_callback(self::ASIDES, fn(array $aside): string => match ($aside[0][0]) {
            '"', '`' => strtr($aside[0], [';' => '_', "'" => '_']),
            '-', '/' => ' ',
            default => "''",
        }, $sql);

        $dangers = array_map(self::of(...), explode(';', $plain));

        return array_slice(array_values(array_unique(array_filter($dangers))), 0, self::MOST);
    }

    private static function of(string $statement): ?string
    {
        $statement = trim((string) preg_replace('/\s+/', ' ', $statement), " \t\n\r(");
        $word = '([\w$."`]+)';
        $everywhere = preg_match('/\b(where|limit)\b/i', $statement) !== 1;

        return match (true) {
            preg_match("/^drop (table|schema|database) (?:if exists )?{$word}/i", $statement, $found) === 1 => 'It drops the ' . strtolower($found[1]) . ' ' . self::plain($found[2]) . '.',
            preg_match("/^truncate (?:table )?(?:only )?{$word}/i", $statement, $found) === 1 => 'It empties ' . self::plain($found[1]) . '.',
            preg_match("/^alter table (?:if exists )?(?:only )?{$word} .*\bdrop (?:column )?(?:if exists )?(?!constraint\b|default\b|not\b|index\b|key\b|primary\b|foreign\b|identity\b|expression\b|check\b|partition\b|column\b|if\b){$word}/i", $statement, $found) === 1 => 'It drops the column ' . self::plain($found[2]) . ' of ' . self::plain($found[1]) . '.',
            $everywhere && preg_match("/(?:^|[()] ?)delete from (?:only )?{$word}/i", $statement, $found) === 1 => 'It deletes every row in ' . self::plain($found[1]) . '.',
            $everywhere && preg_match("/(?:^|[()] ?)update (?:only )?{$word} (?:(?:as )?\w+ )?set\b/i", $statement, $found) === 1 => 'It changes every row in ' . self::plain($found[1]) . '.',
            default => null,
        };
    }

    private static function plain(string $name): string
    {
        return str_replace(['"', '`'], '', $name);
    }
}
