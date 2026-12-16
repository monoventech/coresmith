<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use Closure;

final readonly class SqlShape
{
    private const POSTGRES = <<<'REGEX'
        ~(?<gap>\s+|--[^\n]*|/\*.*?\*/)|(?<text>[eE]'(?:[^'\\]|\\.|'')*'|(?:[bBxXnN]|[uU]&)?'(?:[^']|'')*'|\$(?<tag>\w*)\$.*?\$\k<tag>\$)|(?<name>"(?:[^"]|"")*")|(?<word>[\p{L}_][\p{L}\p{N}_$]*)|(?<number>\d[\w.]*)|(?<mark>.)~su
        REGEX;

    private const MYSQL = <<<'REGEX'
        ~(?<gap>\s+|--(?=\s|\z)[^\n]*|\#[^\n]*|/\*(?!M?!).*?\*/)|(?<text>(?:[bBxXnN]|_[a-zA-Z0-9]+\s*)?'(?:[^'\\]|\\.|'')*'|"(?:[^"\\]|\\.|"")*")|(?<name>`(?:[^`]|``)*`)|(?<word>[\p{L}_][\p{L}\p{N}_$]*)|(?<number>\d[\w.]*)|(?<mark>.)~su
        REGEX;

    private const READS = ['select', 'with', 'values', 'show', 'explain', 'describe', 'desc', 'table'];

    private const ROW_CHANGES = ['insert', 'update', 'delete', 'merge'];

    private const CHANGES = [...self::ROW_CHANGES, 'replace', 'truncate', 'create', 'alter', 'drop', 'refresh', 'comment', 'rename'];

    private const ENDS_A_LIST = ['where', 'group', 'order', 'having', 'limit', 'offset', 'fetch', 'window', 'union', 'intersect', 'except', 'set', 'values', 'returning', 'select', 'for', 'when'];

    private const BEFORE_A_NAME = ['only', 'lateral', 'table', 'view', 'if', 'exists', 'ignore', 'low_priority', 'high_priority', 'delayed', 'quick', 'concurrently'];

    private const SPEAKS_INSIDE = ['extract', 'substring', 'trim', 'overlay', 'convert'];

    private const NAMES_A_TABLE = ['drop', 'alter', 'refresh', 'table', 'comment', 'rename'];

    private const NOT_AN_UPDATE = ['for', 'key', 'do', 'on', 'then'];

    private const SYSTEM = ['information_schema', 'pg_catalog', 'performance_schema'];

    /**
     * @param  list<array{0: string, 1: string}>  $tokens
     */
    private function __construct(private array $tokens) {}

    public static function of(string $sql, DatabaseType $type): self
    {
        preg_match_all(self::pattern($type), $sql, $found, PREG_SET_ORDER);
        $tokens = [];

        foreach ($found as $part) {
            foreach (['text', 'name', 'word', 'number', 'mark'] as $kind) {
                if (($part[$kind] ?? '') !== '') {
                    $tokens[] = [$kind, $part[$kind]];
                }
            }
        }

        return new self($tokens);
    }

    /**
     * @param  Closure(string): string  $change
     */
    public static function withTexts(string $sql, DatabaseType $type, Closure $change): string
    {
        return (string) preg_replace_callback(self::pattern($type), fn(array $part): string => ($part['text'] ?? '') === '' ? $part[0] : $change($part[0]), $sql);
    }

    public function isOneStatement(): bool
    {
        $end = array_search(['mark', ';'], $this->tokens, true);

        return in_array($this->word(0), [...self::READS, ...self::CHANGES], true)
            && ($end === false || $end === count($this->tokens) - 1)
            && !$this->some(fn(int $at): bool => $this->is($at, '/') && $this->is($at + 1, '*'));
    }

    public function changes(): bool
    {
        return in_array($this->word(0), self::CHANGES, true) || $this->some(fn(int $at): bool => in_array($this->word($at), self::ROW_CHANGES, true)
            && !$this->is($at + 1, '(')
            && ($this->is($at - 1, '(') || $this->is($at - 1, ')') || in_array($this->word($at - 1), ['explain', 'analyze', 'verbose'], true)));
    }

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        $used = [];
        $groups = [];
        $open = [['call' => false, 'list' => false]];
        $first = $this->word(0);
        $onIndex = in_array($first, ['create', 'drop'], true) && in_array('index', [$this->word(1), $this->word(2)], true);
        $take = function (int $at, bool $mayBeCalled = false) use (&$used, &$groups): void {
            while (in_array($this->word($at), self::BEFORE_A_NAME, true)) {
                $at++;
            }

            if ($this->is($at, '(')) {
                $groups[$at] = true;

                return;
            }

            [$name, $next] = $this->name($at);

            if ($name !== [] && !($mayBeCalled && $this->is($next, '('))) {
                $used[] = $name;
            }
        };

        foreach (array_keys($this->tokens) as $at) {
            $top = array_key_last($open);
            $word = $this->word($at);
            $before = $this->word($at - 1);

            if ($this->is($at, '(') || $this->is($at, '[')) {
                $list = isset($groups[$at]) && !in_array($this->word($at + 1), ['select', 'with', 'values', 'table'], true);
                $open[] = ['call' => in_array($before, self::SPEAKS_INSIDE, true), 'list' => $list];
                $list && $take($at + 1, true);
            } elseif ($this->is($at, ')') || $this->is($at, ']')) {
                $top > 0 && array_pop($open);
            } elseif ($this->is($at, ',')) {
                $open[$top]['list'] && $take($at + 1, true);
            } elseif ($word === 'from' && !$open[$top]['call'] && !($before === 'distinct' && in_array($this->word($at - 2), ['is', 'not'], true))) {
                $open[$top]['list'] = true;
                $take($at + 1, true);
            } elseif (in_array($word, ['join', 'straight_join'], true) || ($word === 'using' && !$open[$top]['call'] && !in_array($first, ['create', 'alter'], true) && !$this->is($at + 1, '('))) {
                $open[$top]['list'] = true;
                $take($at + 1, true);
            } elseif (($word === 'update' && !in_array($before, self::NOT_AN_UPDATE, true)) || $word === 'truncate' || (in_array($word, ['table', 'view'], true) && in_array($first, self::NAMES_A_TABLE, true))) {
                $open[$top]['list'] = in_array($first, ['update', 'with', 'explain', 'drop', 'truncate'], true);
                $take($at + 1);
            } elseif (in_array($word, ['into', 'references'], true) || ($word === 'on' && $onIndex)) {
                $take($at + 1);
            } elseif ($at === 0 && (in_array($word, ['describe', 'desc'], true) || (in_array($word, ['insert', 'replace'], true) && !in_array('into', [$this->word(1), $this->word(2), $this->word(3)], true)))) {
                in_array($this->word(1), [...self::READS, ...self::CHANGES], true) || $take(1);
            } elseif (in_array($word, self::ENDS_A_LIST, true)) {
                $open[$top]['list'] = false;
            }
        }

        $own = $this->ownNames();

        return array_values(array_unique(array_map(
            fn(array $name): string => end($name),
            array_filter($used, fn(array $name): bool => !(count($name) === 1 && (in_array($name[0], $own, true) || $name[0] === 'dual')) && !str_starts_with(end($name), 'pg_') && !in_array($name[count($name) - 2] ?? '', self::SYSTEM, true)),
        )));
    }

    private static function pattern(DatabaseType $type): string
    {
        return trim($type === DatabaseType::Mysql ? self::MYSQL : self::POSTGRES);
    }

    /**
     * @return list<string>
     */
    private function ownNames(): array
    {
        $names = [];

        foreach (array_keys($this->tokens) as $at) {
            if (!in_array($this->word($at), ['with', 'recursive'], true) && !$this->is($at, ',')) {
                continue;
            }

            [$name, $next] = $this->name($at + 1);

            if ($this->is($next, '(')) {
                while (isset($this->tokens[$next]) && !$this->is($next, ')')) {
                    $next++;
                }

                $next++;
            }

            if (count($name) === 1 && $this->word($next) === 'as' && ($this->is($next + 1, '(') || in_array($this->word($next + 1), ['not', 'materialized'], true))) {
                $names[] = $name[0];
            }
        }

        return $names;
    }

    /**
     * @return array{0: list<string>, 1: int}
     */
    private function name(int $at): array
    {
        $parts = [];

        while (($part = $this->part($at)) !== null) {
            $parts[] = $part;

            if (!$this->is($at + 1, '.')) {
                return [$parts, $at + 1];
            }

            $at += 2;
        }

        return [$parts, $at];
    }

    private function part(int $at): ?string
    {
        [$kind, $text] = $this->tokens[$at] ?? ['', ''];

        return match ($kind) {
            'word' => mb_strtolower($text),
            'name' => mb_strtolower(str_replace([$text[0] . $text[0]], [$text[0]], substr($text, 1, -1))),
            default => null,
        };
    }

    private function word(int $at): ?string
    {
        return ($this->tokens[$at][0] ?? null) === 'word' ? mb_strtolower($this->tokens[$at][1]) : null;
    }

    private function is(int $at, string $mark): bool
    {
        return ($this->tokens[$at] ?? null) === ['mark', $mark];
    }

    /**
     * @param  Closure(int): bool  $test
     */
    private function some(Closure $test): bool
    {
        return collect($this->tokens)->keys()->contains($test);
    }
}
