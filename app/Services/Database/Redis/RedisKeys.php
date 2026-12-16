<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Redis;

use App\Enums\DatabaseType;
use App\Exceptions\RedisRefused;
use App\Models\ManagedDatabase;
use App\Services\SSH\SSHConnection;

final class RedisKeys
{
    public const PAGE = 50;

    public const STEP = 100;

    public const STEPS = 500;

    public const ITEMS = 100;

    public const TEXT_BYTES = 65_536;

    public const ITEM_BYTES = 8192;

    public const NAME_BYTES = 65_536;

    public const PAGE_BYTES = 1_048_576;

    public const SECONDS = 12;

    private const LATE = [124, 137];

    public const KINDS = ['string', 'hash', 'list', 'set', 'zset', 'stream'];

    public static function offered(ManagedDatabase $database): bool
    {
        return $database->type === DatabaseType::Redis && $database->status === ManagedDatabase::READY && !($database->onSharedRedis() && $database->server?->runs_coresmith);
    }

    /**
     * @return array<int, int>
     */
    public function sizes(SSHConnection $connection, ManagedDatabase $database): array
    {
        $said = implode("\n", $this->ask($connection, $database, 0, RedisScripts::SIZES, []));
        preg_match_all('/^db(\d+):keys=(\d+)/m', $said, $found, PREG_SET_ORDER);
        $sizes = [];

        foreach ($found as [, $number, $keys]) {
            $sizes[(int) $number] = (int) $keys;
        }

        return $sizes;
    }

    /**
     * @return array{keys: list<array{id: string, name: string, kind: string, expires: int|null, bytes: int|null}>, cursor: string|null, looked: int}
     */
    public function find(SSHConnection $connection, ManagedDatabase $database, int $number, string $search, string $kind, string $cursor): array
    {
        $lines = $this->ask($connection, $database, $number, RedisScripts::FIND, [
            'cursor' => $cursor,
            'match' => bin2hex($this->pattern($search)),
            'exact' => bin2hex($search),
            'kind' => $kind,
            'most' => self::PAGE,
            'name' => self::NAME_BYTES,
            'step' => self::STEP,
            'turns' => self::STEPS,
        ]);
        [$next, $looked] = array_splice($lines, 0, 2);
        $keys = array_map(function (string $line): array {
            [$id, $kind, $left, $bytes] = explode(' ', $line);

            return ['id' => $id, 'name' => self::readable((string) hex2bin($id)), 'kind' => $kind, 'expires' => (int) $left < 0 ? null : (int) $left, 'bytes' => (int) $bytes < 0 ? null : (int) $bytes];
        }, $lines);
        usort($keys, fn(array $one, array $other): int => strnatcasecmp($one['name'], $other['name']));

        return ['keys' => $keys, 'cursor' => $next === '0' ? null : $next, 'looked' => (int) $looked];
    }

    /**
     * @return array{kind: string, expires: int|null, bytes: int|null, total: int, after: string|null, items: list<array{name: string|null, text: string, length: int, kept: int}>, shown: bool}|null
     */
    public function read(SSHConnection $connection, ManagedDatabase $database, int $number, string $id, string $after): ?array
    {
        $lines = $this->ask($connection, $database, $number, RedisScripts::READ, ['key' => $id, 'after' => $after, 'most' => self::ITEMS, 'budget' => self::PAGE_BYTES, 'text' => self::TEXT_BYTES, 'item' => self::ITEM_BYTES]);
        $kind = (string) array_shift($lines);

        if ($kind === 'none') {
            return null;
        }

        [$left, $bytes, $total, $next] = array_splice($lines, 0, 4);

        return [
            'kind' => $kind,
            'expires' => (int) $left < 0 ? null : (int) $left,
            'bytes' => (int) $bytes < 0 ? null : (int) $bytes,
            'total' => (int) $total,
            'after' => $next === '-' ? null : $next,
            'items' => array_map(function (string $line): array {
                $parts = explode(' ', $line);
                [$length, $value] = array_slice($parts, -2);
                $text = (string) hex2bin($value);

                return ['name' => count($parts) === 4 ? self::readable((string) hex2bin($parts[1])) : null, 'text' => self::readable($text, strlen($text) < (int) $length), 'length' => (int) $length, 'kept' => strlen($text)];
            }, $lines),
            'shown' => in_array($kind, self::KINDS, true),
        ];
    }

    public function delete(SSHConnection $connection, ManagedDatabase $database, int $number, string $id): bool
    {
        return $this->ask($connection, $database, $number, RedisScripts::DELETE, ['key' => $id]) === ['1'];
    }

    public function empty(SSHConnection $connection, ManagedDatabase $database, int $number): void
    {
        $this->ask($connection, $database, $number, RedisScripts::EMPTY, []);
    }

    public static function readable(string $bytes, bool $cut = false): string
    {
        $whole = match (true) {
            mb_check_encoding($bytes, 'UTF-8') => $bytes,
            $cut => self::withoutHalf($bytes),
            default => null,
        };

        return $whole !== null && preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $whole) === 0
            ? $whole
            : (string) preg_replace_callback('/[^\x20-\x7e\n\t]/', fn(array $byte): string => sprintf('\x%02x', ord($byte[0])), $bytes);
    }

    private static function withoutHalf(string $bytes): ?string
    {
        for ($short = 1; $short <= 3; $short++) {
            $whole = substr($bytes, 0, -$short);

            if ($whole !== '' && mb_check_encoding($whole, 'UTF-8')) {
                return $whole;
            }
        }

        return null;
    }

    private function pattern(string $search): string
    {
        return match (true) {
            $search === '' => '',
            strpbrk($search, '*?') !== false => $search,
            default => '*' . addcslashes($search, '\\[]^') . '*',
        };
    }

    /**
     * @param  array<string, int|string>  $question
     * @return list<string>
     */
    private function ask(SSHConnection $connection, ManagedDatabase $database, int $number, string $script, array $question): array
    {
        $password = $database->onSharedRedis() ? '' : (string) $database->db_password;
        $command = 'bash -c ' . implode(' ', array_map(escapeshellarg(...), [RedisScripts::RUN, 'redis', (string) (int) $database->port, (string) $number, $script, (string) self::SECONDS]));
        $result = $connection->executeWithInput($command, $password . "\n" . json_encode((object) $question, JSON_THROW_ON_ERROR), self::SECONDS + 8, sudo: true);
        $output = $result->output;
        $lines = explode("\n", (string) preg_replace('/\n\z/', '', $output));
        $start = array_search('ok', $lines, true);

        if ($start === false) {
            throw new RedisRefused(trim(mb_scrub(mb_substr($output, 0, 300))), in_array($result->exitCode, self::LATE, true));
        }

        return array_slice($lines, $start + 1);
    }
}
