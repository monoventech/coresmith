<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

final readonly class EngineFacts
{
    /**
     * @param  array<string, int>  $least
     * @param  list<string>  $extensions
     * @param  array<string, string>  $notes
     */
    private function __construct(
        public string $processor,
        public string $library,
        public int $disk,
        public int $used,
        public ?int $major,
        public bool $follows,
        public int $bytes,
        public int $folders,
        public string $records,
        public array $least,
        public array $extensions,
        public bool $elsewhere,
        public bool $mounted,
        public int $copy,
        public array $notes,
    ) {}

    public static function from(string $output): self
    {
        $machine = preg_match('/^@@facts (\S+) (\S+)$/m', $output, $said) === 1 ? $said : [null, '', ''];
        $disk = preg_match('/^@@disk (\d+) (\d+)$/m', $output, $said) === 1 ? $said : [null, 0, 0];
        $engine = preg_match('/^@@engine (\d+) ([01]) (\d+) (\d+) (\w+)$/m', $output, $said) === 1 ? $said : null;
        preg_match_all('/^@@least (\w+) (\d+)$/m', $output, $least);
        preg_match_all('/^@@extension ([a-z][a-z0-9_-]*)$/m', $output, $extensions);
        preg_match_all('/^@@note (\w+) (.+)$/m', $output, $notes);

        return new self(
            processor: $machine[1],
            library: $machine[2],
            disk: (int) $disk[1],
            used: (int) $disk[2],
            major: $engine === null ? null : (int) $engine[1],
            follows: ($engine[2] ?? '0') === '1',
            bytes: (int) ($engine[3] ?? 0),
            folders: (int) ($engine[4] ?? 0),
            records: $engine[5] ?? '',
            least: array_map(intval(...), array_combine($least[1], $least[2])),
            extensions: $extensions[1],
            elsewhere: preg_match('/^@@elsewhere$/m', $output) === 1,
            mounted: preg_match('/^@@mounted$/m', $output) === 1,
            copy: preg_match('/^@@copy (\d+)$/m', $output, $said) === 1 ? (int) $said[1] : 0,
            notes: array_combine($notes[1], array_map(trim(...), $notes[2])),
        );
    }

    public function diskMb(): int
    {
        return intdiv($this->disk, 1024 ** 2);
    }

    public function roomWithin(int $percent): int
    {
        return max(0, intdiv($this->disk, 100) * $percent - $this->used);
    }
}
