<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

final class SqlOutput
{
    private const RULE = "\n--------------\n";

    private const XML = '<?xml version="1.0"?>';

    private const XML_END = "</resultset>\n";

    private const ENTITIES = ['&lt;' => '<', '&gt;' => '>', '&quot;' => '"', '&amp;' => '&'];

    private const HEX_BYTES = 64;

    /**
     * @return array{list<SqlResult>, bool}
     */
    public static function postgres(string $text, string $key, int $most): array
    {
        $results = [];
        $cut = false;

        foreach (explode("t{$key}", $text) as $i => $part) {
            $open = null;

            if ($i > 0) {
                [$open, $part] = self::table($part, $key, $most);
                $cut = $part === null;
            }

            $said = [];

            foreach (explode("\n", (string) $part) as $line) {
                if (preg_match('/^Time: ([\d.]+) ms/', $line, $time) !== 1) {
                    $said[] = $line;

                    continue;
                }

                $results[] = self::finished($open, $said, (float) $time[1], $most);
                [$open, $said] = [null, []];
            }

            if ($open !== null) {
                $results[] = $open;
            }
        }

        return [array_values(array_filter($results)), $cut];
    }

    /**
     * @return array{list<SqlResult>, bool}
     */
    public static function mysql(string $text, int $most, int $skip = 0): array
    {
        $text = "\n" . $text;
        $results = [];
        $at = 0;

        while (($start = strpos($text, self::RULE, $at)) !== false) {
            $start += strlen(self::RULE);
            $end = strpos($text, self::RULE, $start);

            if ($end === false) {
                break;
            }

            $statement = substr($text, $start, $end - $start);
            $at = $end + strlen(self::RULE);
            $next = strpos($text, self::RULE, $at);
            $xml = strpos($text, self::XML, $at);
            $columns = null;
            $rows = [];

            if ($xml !== false && ($next === false || $xml < $next)) {
                $close = strpos($text, self::XML_END, $xml);
                [$columns, $rows] = self::rows(substr($text, $xml, ($close === false ? strlen($text) : $close) - $xml), $most);

                if ($close === false) {
                    $results[] = new SqlResult($columns, array_slice($rows, 0, $most), count($rows) > $most);

                    return [array_slice($results, $skip), true];
                }

                $at = $close + strlen(self::XML_END) - 1;
                $next = strpos($text, self::RULE, $at);
            }

            $said = substr($text, $at, ($next === false ? strlen($text) : $next) - $at);
            $at = $next === false ? strlen($text) : $next;

            if (preg_match('/(?:Query OK, )?(?:(\d+) rows? (affected|in set)|Empty set|Query OK)[^\n(]*\(([\d.]+) sec\)/', $said, $facts) !== 1) {
                continue;
            }

            $results[] = new SqlResult(
                $columns,
                array_slice($rows, 0, $most),
                count($rows) > $most,
                self::verb($statement),
                $facts[2] === 'affected' ? (int) $facts[1] : null,
                (float) $facts[3] * 1000,
            );
        }

        return [array_slice($results, $skip), false];
    }

    /**
     * @return array{string|null, string|null}
     */
    public static function postgresSays(string $text): array
    {
        $errors = [];
        $notices = [];
        $into = null;

        foreach (explode("\n", rtrim($text)) as $line) {
            $placed = preg_match('/^psql:<stdin>:\d+: |^psql: (?=error: )/', $line, $place) === 1;
            $line = substr($line, $placed ? strlen($place[0]) : 0);

            if (preg_match('/^(ERROR|FATAL|PANIC|error|NOTICE|WARNING|INFO|LOG|DEBUG): +(.*)$/', $line, $match) === 1) {
                $into = in_array($match[1], ['ERROR', 'FATAL', 'PANIC', 'error'], true) ? 'errors' : 'notices';
                ${$into}[] = $match[2];
            } elseif ($placed) {
                $into = 'errors';
                $errors[] = $line;
            } elseif ($into !== null) {
                ${$into}[] = (string) preg_replace_callback('/^(DETAIL|HINT|CONTEXT|QUERY|STATEMENT): +/', fn(array $label): string => ucfirst(strtolower($label[1])) . ': ', $line);
            }
        }

        $text = fn(array $lines): ?string => $lines === [] ? null : (string) preg_replace_callback('/^(LINE \d+: )(.*)\n( *)\^$/m', fn(array $place): string => $place[2] . "\n" . substr($place[3], strlen($place[1])) . '^', implode("\n", $lines));

        return [$text($errors), $text($notices)];
    }

    public static function mysqlSays(string $text): ?string
    {
        if (preg_match('/^ERROR(?: (\d+) \(\w+\))?(?: at line \d+)?: ?(.*)/ms', $text, $error) !== 1) {
            return null;
        }

        return trim($error[2]) . ($error[1] === '' ? '' : " (error {$error[1]})");
    }

    public static function readable(string $value): string
    {
        return match (true) {
            mb_check_encoding($value, 'UTF-8') => $value,
            strlen($value) <= self::HEX_BYTES => '0x' . bin2hex($value),
            default => '0x' . bin2hex(substr($value, 0, self::HEX_BYTES)) . '... (' . number_format(strlen($value)) . ' bytes)',
        };
    }

    /**
     * @return array{SqlResult, string|null}
     */
    private static function table(string $part, string $key, int $most): array
    {
        $records = array_slice(explode("r{$key}", $part), 1);
        $row = fn(string $record): array => array_map(fn(string $cell): ?string => $cell === "n{$key}" ? null : self::readable($cell), explode("f{$key}", $record));
        $columns = $records === [] ? [] : array_map(strval(...), $row((string) array_shift($records)));
        $last = (string) array_pop($records);
        $whole = preg_match('/^\((\d+) rows?\)\n/', $last, $footer) === 1;

        return [
            new SqlResult($columns === [''] ? [] : $columns, $columns === [''] ? [] : array_map($row, array_slice($records, 0, $most)), count($records) > $most || ($whole && (int) $footer[1] > $most)),
            $whole ? substr($last, strlen($footer[0])) : null,
        ];
    }

    /**
     * @param  list<string>  $said
     */
    private static function finished(?SqlResult $open, array $said, float $ms, int $most): ?SqlResult
    {
        $said = array_values(array_filter($said, fn(string $line): bool => $line !== '' && $line !== 'Timing is on.'));
        $tag = preg_match('/^([A-Z][A-Z ]*?)((?: \d+)*)$/', (string) end($said), $match) === 1 ? $match : null;
        $affected = $tag === null || $tag[2] === '' ? null : (int) last(explode(' ', $tag[2]));

        return match (true) {
            $open !== null => new SqlResult($open->columns, $open->rows, $open->more, $tag[1] ?? null, $affected, $ms),
            $tag !== null => new SqlResult(verb: $tag[1], affected: $affected, ms: $ms),
            $said !== [] => new SqlResult(['copy'], array_map(fn(string $line): array => [self::readable($line)], array_slice($said, 0, $most)), count($said) > $most, 'COPY', null, $ms),
            default => null,
        };
    }

    /**
     * @return array{list<string>|null, list<list<string|null>>}
     */
    private static function rows(string $xml, int $most): array
    {
        $columns = null;
        $rows = [];

        foreach (array_slice(explode("\n  <row>\n", $xml, $most + 3), 1) as $row) {
            $end = strpos($row, "  </row>\n");

            if ($end === false) {
                break;
            }

            preg_match_all('/\t<field name="([^"]*)"(?: xsi:nil="true" \/>|>([^<]*)<\/field>)\n/', substr($row, 0, $end), $fields, PREG_SET_ORDER);
            $columns ??= array_map(fn(array $field): string => self::readable(strtr($field[1], self::ENTITIES)), $fields);
            $rows[] = array_map(fn(array $field): ?string => isset($field[2]) ? self::readable(strtr($field[2], self::ENTITIES)) : null, $fields);
        }

        return [$columns ?? [], $rows];
    }

    private static function verb(string $statement): ?string
    {
        return preg_match('~^(?:\s|\(|/\*.*?\*/|(?:--|#)[^\n]*\n)*([a-z]+)~is', $statement, $word) === 1 ? strtoupper($word[1]) : null;
    }
}
