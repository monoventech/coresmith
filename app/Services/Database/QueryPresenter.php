<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Panel\Formats;
use App\Services\Panel\Paging;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

final class QueryPresenter
{
    public const PER_PAGE = 20;

    public const TOP = 3;

    public const SORTS = ['total' => 'Total time', 'average' => 'Average', 'calls' => 'Runs'];

    private const READS_PER_ROW = 100;

    /**
     * @param  array{state: string, since: int|null, total: float, queries: list<array{id: string, sql: string, calls: int, total: float, rows: int, examined: int|null, scans: int|null}>}|null  $reading
     * @return array{state: string, engine: string, since: string|null, count: int, rows: list<array<string, mixed>>, can_turn_on: bool, turns_on: bool}
     */
    public function card(User $user, Server $server, ManagedDatabase $database, ?array $reading): array
    {
        return [
            ...$this->summary($user, $server, $database, $reading),
            'rows' => array_map(fn(array $query): array => $this->row($query, (float) ($reading['total'] ?? 0)), array_slice($reading['queries'] ?? [], 0, self::TOP)),
        ];
    }

    /**
     * @param  array{state: string, since: int|null, total: float, queries: list<array{id: string, sql: string, calls: int, total: float, rows: int, examined: int|null, scans: int|null}>}|null  $reading
     * @return array<string, mixed>
     */
    public function page(Request $request, Server $server, ManagedDatabase $database, ?array $reading): array
    {
        $sort = array_key_exists((string) $request->query('sort'), self::SORTS) ? (string) $request->query('sort') : 'total';
        $queries = collect($reading['queries'] ?? [])->sortByDesc(fn(array $query): float => match ($sort) {
            'average' => $query['total'] / max(1, $query['calls']),
            'calls' => (float) $query['calls'],
            default => $query['total'],
        })->values();
        $last = max(1, (int) ceil($queries->count() / self::PER_PAGE));
        $current = min(Paging::page($request->query('page')), $last);
        $page = new LengthAwarePaginator($queries->forPage($current, self::PER_PAGE)->values(), $queries->count(), self::PER_PAGE, $current, ['path' => $request->url()]);

        return [
            ...$this->summary($request->user(), $server, $database, $reading),
            'sort' => $sort,
            'sorts' => array_map(fn(string $value, string $label): array => ['value' => $value, 'label' => $label], array_keys(self::SORTS), self::SORTS),
            'rows' => array_map(fn(array $query): array => $this->row($query, (float) ($reading['total'] ?? 0)), $page->items()),
            'pages' => Paging::present($page->withQueryString()),
            'most' => QueryStats::MOST,
        ];
    }

    /**
     * @param  array{state: string, since: int|null, total: float, queries: list<array{id: string, sql: string, calls: int, total: float, rows: int, examined: int|null, scans: int|null}>}|null  $reading
     * @return array{state: string, engine: string, since: string|null, count: int, can_turn_on: bool, turns_on: bool}
     */
    private function summary(User $user, Server $server, ManagedDatabase $database, ?array $reading): array
    {
        return [
            'state' => $reading['state'] ?? 'reading',
            'engine' => DatabaseEngine::nameOn($server, $database->type),
            'since' => ($reading['since'] ?? null) === null ? null : Formats::when(CarbonImmutable::createFromTimestamp($reading['since'])),
            'count' => count($reading['queries'] ?? []),
            'can_turn_on' => ($reading['state'] ?? null) === 'off' && $this->turnsOn($server, $database) && $user->can('update', $server),
            'turns_on' => $this->turnsOn($server, $database),
        ];
    }

    /**
     * @param  array{id: string, sql: string, calls: int, total: float, rows: int, examined: int|null, scans: int|null}  $query
     * @return array{id: string, sql: string, calls: string, average: string, total: string, share: int, rows: string, hint: string|null}
     */
    private function row(array $query, float $all): array
    {
        $calls = max(1, $query['calls']);

        return [
            'id' => $query['id'],
            'sql' => $query['sql'],
            'calls' => number_format($query['calls']),
            'average' => self::time($query['total'] / $calls),
            'total' => self::time($query['total']),
            'share' => $all > 0 ? (int) round($query['total'] * 100 / $all) : 0,
            'rows' => number_format((int) round($query['rows'] / $calls)),
            'hint' => $this->hint($query, $calls),
        ];
    }

    /**
     * @param  array{id: string, sql: string, calls: int, total: float, rows: int, examined: int|null, scans: int|null}  $query
     */
    private function hint(array $query, int $calls): ?string
    {
        if ($query['examined'] === null || $query['examined'] < self::READS_PER_ROW * max(1, $query['rows'])) {
            return null;
        }

        $read = number_format((int) round($query['examined'] / $calls));
        $gave = number_format((int) round($query['rows'] / $calls));

        return ($query['scans'] ?? 0) > 0
            ? "Reads {$read} rows to return {$gave}, without an index."
            : "Reads {$read} rows to return {$gave}.";
    }

    public function turnsOn(Server $server, ManagedDatabase $database): bool
    {
        return $database->tunable() && DatabaseEngine::nameOn($server, $database->type) !== 'MySQL';
    }

    public static function time(float $ms): string
    {
        return match (true) {
            $ms < 1 => number_format(max(0.01, $ms), 2) . "\u{00A0}ms",
            $ms < 10 => number_format($ms, 1) . "\u{00A0}ms",
            $ms < 1000 => number_format($ms) . "\u{00A0}ms",
            $ms < 60000 => number_format($ms / 1000, 1) . "\u{00A0}s",
            $ms < 3600000 => Formats::seconds((int) round($ms / 1000)),
            default => intdiv((int) round($ms / 60000), 60) . 'h ' . str_pad((string) ((int) round($ms / 60000) % 60), 2, '0', STR_PAD_LEFT) . 'm',
        };
    }
}
