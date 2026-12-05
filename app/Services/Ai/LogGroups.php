<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

final class LogGroups
{
    public const EXAMPLE_BYTES = 2048;

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array{key: string, count: int, first: ?float, last: ?float, example: string}>
     */
    public static function from(array $entries): array
    {
        $groups = [];

        foreach ($entries as $entry) {
            $text = trim((string) ($entry['text'] ?? ''));
            $key = self::key($text);
            $at = isset($entry['at']) ? (float) $entry['at'] : null;
            $example = trim($text . "\n" . implode("\n", array_map('strval', (array) ($entry['more'] ?? []))));

            $groups[$key] ??= ['key' => $key, 'count' => 0, 'first' => $at, 'last' => $at, 'example' => $example];
            $groups[$key]['count']++;

            if ($at !== null && ($groups[$key]['first'] === null || $at < $groups[$key]['first'])) {
                $groups[$key]['first'] = $at;
            }

            if ($at !== null && ($groups[$key]['last'] === null || $at >= $groups[$key]['last'])) {
                $groups[$key]['last'] = $at;
                $groups[$key]['example'] = $example;
            }
        }

        $groups = array_values($groups);
        usort($groups, fn(array $a, array $b): int => [$b['count'], $b['last']] <=> [$a['count'], $a['last']]);

        return $groups;
    }

    public static function key(string $text): string
    {
        $key = (string) preg_replace([
            '/\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?/',
            '/\b\d{1,2}:\d{2}(?::\d{2})?\b/',
            '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i',
            '/\b[0-9A-HJKMNP-TV-Z]{26}\b/',
            '/\b(?=[0-9a-f]*\d)[0-9a-f]{6,}\b/i',
            '/\d+/',
        ], ['', '', '#', '#', '#', '#'], strtok($text, "\n") ?: $text);

        return mb_substr(trim((string) preg_replace('/\s+/', ' ', $key)), 0, 200);
    }
}
