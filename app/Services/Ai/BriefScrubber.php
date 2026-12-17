<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use App\Models\Application;
use App\Services\Deployment\EnvironmentFile;
use App\Services\Deployment\LogSanitizer;

final class BriefScrubber
{
    public const LINE_BYTES = 2000;

    private const SHORTEST_SECRET = 3;

    private const NO_SECRET = ['null', 'true', 'false', 'none', 'yes', 'off'];

    /** @var array<array-key, string> */
    private array $shortSecrets;

    public function __construct(private readonly ?Application $application)
    {
        $secrets = array_filter(
            $application === null ? [] : LogSanitizer::known($application),
            fn(string $key, string|int $value): bool => strlen((string) $value) >= self::SHORTEST_SECRET && !in_array(strtolower((string) $value), self::NO_SECRET, true) && preg_match(LogSanitizer::SECRET_NAME, $key) === 1,
            ARRAY_FILTER_USE_BOTH,
        );

        uksort($secrets, static fn(string|int $a, string|int $b): int => strlen((string) $b) <=> strlen((string) $a));
        $this->shortSecrets = $secrets;
    }

    /**
     * @return list<string>
     */
    public function variableNames(): array
    {
        if ($this->application === null) {
            return [];
        }

        return array_keys(app(EnvironmentFile::class)->parse((string) $this->application->env_variables));
    }

    public function text(string $text, int $bytes = PHP_INT_MAX): string
    {
        $text = app(LogSanitizer::class)->sanitize($text, $this->application);

        foreach ($this->shortSecrets as $value => $key) {
            $text = str_replace((string) $value, "[REDACTED:{$key}]", $text);
        }

        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);

        if (strlen($text) > $bytes) {
            $text = mb_strcut($text, 0, $bytes, 'UTF-8') . ' [cut]';
        }

        return mb_scrub($text, 'UTF-8');
    }

    /**
     * @param  array<int, string>  $lines
     * @return array<int, string>
     */
    public function lines(array $lines): array
    {
        $short = array_filter($lines, fn(string $line): bool => strlen($line) <= self::LINE_BYTES);
        $joined = $short === [] ? [] : explode("\n", $this->text(implode("\n", $short)));
        $clean = count($joined) === count($short) ? array_combine(array_keys($short), $joined) : array_map(fn(string $line): string => $this->text($line), $short);

        foreach (array_diff_key($lines, $short) as $number => $line) {
            $clean[$number] = mb_strcut($this->text($line), 0, self::LINE_BYTES, 'UTF-8') . ' [line cut]';
        }

        ksort($clean);

        return array_map(fn(string $line): string => str_replace(["\r", "\n"], ' ', $line), $clean);
    }
}
