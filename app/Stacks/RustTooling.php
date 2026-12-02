<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

final readonly class RustTooling
{
    public const NAME = '/^[A-Za-z0-9_][A-Za-z0-9_-]*\z/';

    public const FLAG = '/^--[a-z][\w-]* (?:127\.0\.0\.1:)?\$\{PORT\}\z/';

    public const FILE = '/^[A-Za-z0-9_][A-Za-z0-9._-]*\z/';

    /**
     * @param  array<string, string>  $binaries
     * @param  array<string, string>  $listen
     */
    public function __construct(
        public array $binaries,
        public ?string $web,
        public bool $locked,
        public array $listen,
        public ?string $flag,
        public bool $grpc,
        public bool $site = false,
        public ?string $hash = null,
    ) {}

    /**
     * @param  array<string, mixed>|null  $data
     */
    public static function fromArray(?array $data): ?self
    {
        if (!is_array($data) || !is_array($data['binaries'] ?? null)) {
            return null;
        }

        $binaries = [];

        foreach ($data['binaries'] as $binary => $package) {
            if (is_string($binary) && is_string($package) && preg_match(self::NAME, $binary) === 1 && preg_match(self::NAME, $package) === 1) {
                $binaries[$binary] = $package;
            }
        }

        $web = is_string($data['web'] ?? null) && isset($binaries[$data['web']]) ? $data['web'] : null;
        $listen = array_filter((array) ($data['listen'] ?? []), fn(mixed $kind, int|string $name): bool => is_string($name) && isset(GoSource::VARIABLES[$name]) && $kind === GoSource::VARIABLES[$name], ARRAY_FILTER_USE_BOTH);
        $flag = is_string($data['flag'] ?? null) && preg_match(self::FLAG, $data['flag']) === 1 ? $data['flag'] : null;

        $site = ($data['site'] ?? false) === true && $web !== null;
        $hash = $site && is_string($data['hash'] ?? null) && preg_match(self::FILE, $data['hash']) === 1 ? $data['hash'] : null;

        return new self($binaries, $web, ($data['locked'] ?? false) === true, $listen, $flag, ($data['grpc'] ?? false) === true, $site, $hash);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'binaries' => $this->binaries,
            'web' => $this->web,
            'locked' => $this->locked,
            'listen' => $this->listen,
            'flag' => $this->flag,
            'grpc' => $this->grpc,
            'site' => $this->site,
            'hash' => $this->hash,
        ];
    }
}
