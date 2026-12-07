<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Services\Runtime\RepositoryFacts;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final readonly class RailsDatabases
{
    public const FILE = 'config/database.yml';

    private const ENGINES = [
        'postgresql' => DatabaseType::Postgresql,
        'postgis' => DatabaseType::Postgresql,
        'mysql2' => DatabaseType::Mysql,
        'trilogy' => DatabaseType::Mysql,
    ];

    private const SET_ELSEWHERE = '<erb>';

    private const NAME = '/^[A-Za-z][A-Za-z0-9_]*$/';

    private const RELATIVE = '#^[A-Za-z0-9_][A-Za-z0-9._-]*(/[A-Za-z0-9_][A-Za-z0-9._-]*)*$#';

    /**
     * @param  array<string, array{adapter: string, file: ?string}>  $databases
     */
    private function __construct(private array $databases) {}

    public static function fromFacts(?RepositoryFacts $facts): ?self
    {
        $yaml = $facts?->file(self::FILE);

        return $yaml === null ? null : self::parse($yaml);
    }

    public static function parse(string $yaml): ?self
    {
        try {
            $config = Yaml::parse((string) preg_replace(['/<%=.*?%>/s', '/^[ \t]*<%.*?%>[ \t]*$/m'], [self::SET_ELSEWHERE, ''], $yaml));
        } catch (ParseException) {
            return null;
        }

        $production = is_array($config) ? ($config['production'] ?? null) : null;

        if (!is_array($production)) {
            return null;
        }

        $entries = array_intersect(array_keys($production), ['adapter', 'database', 'url']) !== [] ? ['primary' => $production] : $production;
        $databases = [];

        foreach ($entries as $name => $entry) {
            if (is_string($name) && preg_match(self::NAME, $name) === 1 && is_array($entry)) {
                $databases[$name] = ['adapter' => strtolower(trim((string) ($entry['adapter'] ?? ''))), 'file' => self::source($entry)];
            }
        }

        return $databases === [] ? null : new self($databases);
    }

    public static function fromArray(mixed $stored): ?self
    {
        if (!is_array($stored) || $stored === [] || !array_is_list($stored)) {
            return null;
        }

        $databases = [];

        foreach ($stored as $database) {
            $name = is_array($database) ? ($database['name'] ?? null) : null;
            $file = is_array($database) ? ($database['file'] ?? null) : null;

            if (!is_string($name) || preg_match(self::NAME, $name) !== 1 || isset($databases[$name]) || !is_string($database['adapter'] ?? null) || !(is_string($file) || $file === null)) {
                return null;
            }

            $databases[$name] = ['adapter' => $database['adapter'], 'file' => $file];
        }

        return new self($databases);
    }

    /**
     * @return list<array{name: string, adapter: string, file: ?string}>
     */
    public function toArray(): array
    {
        return array_map(fn(string $name, array $database): array => ['name' => $name, ...$database], array_keys($this->databases), array_values($this->databases));
    }

    public function sqlite(): bool
    {
        return $this->primary()['adapter'] === 'sqlite3';
    }

    public function engine(): ?DatabaseType
    {
        return self::ENGINES[$this->primary()['adapter']] ?? null;
    }

    public function sqliteRefusal(): ?string
    {
        $engine = match ($this->engine()) {
            DatabaseType::Postgresql => 'PostgreSQL',
            DatabaseType::Mysql => 'MySQL',
            default => null,
        };

        return $engine === null ? null : "config/database.yml uses {$engine} in production, so the app wouldn't use SQLite. Pick a {$engine} database, or switch config/database.yml to SQLite first.";
    }

    /**
     * @return list<string>
     */
    public function unkept(): array
    {
        return array_keys(array_filter($this->databases, fn(array $database): bool => $database['adapter'] === 'sqlite3' && !self::kept($database['file'])));
    }

    /**
     * @return list<string>
     */
    public function missing(): array
    {
        return array_keys(array_filter($this->databases, fn(array $database): bool => $database['adapter'] === 'sqlite3' && $database['file'] === null));
    }

    /**
     * @return array<string, string>
     */
    public function urls(): array
    {
        $urls = [];

        foreach ($this->unkept() as $name) {
            $urls[$this->variable($name)] = 'sqlite3:storage/' . $this->storedAs($name);
        }

        return $urls;
    }

    /**
     * @return list<array{from: string, to: string, variable: string, url: string}>
     */
    public function moved(): array
    {
        $moved = [];

        foreach ($this->unkept() as $name) {
            $file = $this->databases[$name]['file'];

            if ($file !== null && preg_match(self::RELATIVE, $file) === 1) {
                $moved[] = ['from' => $file, 'to' => $this->storedAs($name), 'variable' => $this->variable($name), 'url' => 'sqlite3:storage/' . $this->storedAs($name)];
            }
        }

        return $moved;
    }

    private function variable(string $name): string
    {
        return $name === 'primary' ? 'DATABASE_URL' : strtoupper($name) . '_DATABASE_URL';
    }

    private function storedAs(string $name): string
    {
        return 'production' . ($name === 'primary' ? '' : '_' . $name) . '.sqlite3';
    }

    /**
     * @return array{adapter: string, file: ?string}
     */
    private function primary(): array
    {
        return $this->databases['primary'] ?? $this->databases[array_key_first($this->databases)];
    }

    /**
     * @param  array<mixed>  $entry
     */
    private static function source(array $entry): ?string
    {
        foreach (['url', 'database'] as $key) {
            $value = $entry[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                return $key === 'url' ? self::SET_ELSEWHERE : trim($value);
            }
        }

        return null;
    }

    private static function kept(?string $file): bool
    {
        return $file !== null && (str_contains($file, self::SET_ELSEWHERE) || str_starts_with($file, '/') || str_starts_with($file, 'storage/'));
    }
}
