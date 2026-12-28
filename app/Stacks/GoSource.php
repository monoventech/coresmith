<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

use App\Services\Deployment\CronExpression;
use App\Services\Runtime\RepositoryFacts;

final readonly class GoSource
{
    public const SKIPPED = ['examples', 'example', '_examples', 'test', 'tests', 'testdata', 'tools', 'scripts', 'hack', 'vendor', 'third_party', 'mocks', 'docs'];

    public const VARIABLES = [
        'HTTP_PORT' => 'port', 'SERVER_PORT' => 'port', 'APP_PORT' => 'port', 'WEB_PORT' => 'port', 'API_PORT' => 'port', 'LISTEN_PORT' => 'port',
        'ADDR' => 'address', 'ADDRESS' => 'address', 'HTTP_ADDR' => 'address', 'HTTP_ADDRESS' => 'address', 'LISTEN_ADDR' => 'address', 'LISTEN_ADDRESS' => 'address',
        'SERVER_ADDR' => 'address', 'SERVER_ADDRESS' => 'address', 'BIND_ADDR' => 'address', 'BIND_ADDRESS' => 'address', 'APP_ADDR' => 'address', 'HTTP_LISTEN_ADDR' => 'address',
    ];

    public const FLAGS = [
        'port' => 'port', 'http-port' => 'port', 'http_port' => 'port',
        'addr' => 'address', 'address' => 'address', 'listen' => 'address', 'http' => 'address', 'bind' => 'address',
        'http-addr' => 'address', 'http-address' => 'address', 'listen-addr' => 'address', 'listen-address' => 'address',
    ];

    private const LISTENS = '/ListenAndServe(?:TLS)?\(|\.Run\(\s*(?:\)|"|[\w.]*(?:addr|Addr|port|Port))|\.Start\(\s*(?:"|[\w.]*(?:addr|Addr|port|Port))|\.Listen\(\s*(?:"|[\w.]*(?:addr|Addr|port|Port))|\.Serve\(|WithHostPorts\(|grpc\.NewServer\(/';

    private const HTTP = '/ListenAndServe(?:TLS)?\(|\.Run\(\s*(?:\)|"|[\w.]*(?:addr|Addr|port|Port))|\.Start\(\s*(?:"|[\w.]*(?:addr|Addr|port|Port))|WithHostPorts\(|http\.Serve\(/';

    private const LITERAL_PORT = '/"(?:[A-Za-z0-9.\-]*|\[[0-9A-Fa-f:]*\])?:(\d{2,5})"/';

    private const ENCORE_IMPORT = '~^(?:import\s+)?(?:([\w.]+)\s+)?"sdk\.encore\.dev/v2/([^"]+)"$~';

    private const ENCORE_PROVIDED = ['storage/postgres', 'storage/redis', 'secrets', 'cron', 'clients', 'env', 'gateway', 'reqctx', 'appruntime/clientrt', 'clients/grpcclient', 'clients/streamclient', 'storage/objects', 'pubsub'];

    /**
     * @param  array<string, list<array{int, string}>>  $lines
     */
    public function __construct(private array $lines) {}

    public static function from(RepositoryFacts $facts): self
    {
        return new self($facts->goLines);
    }

    /**
     * @return list<string>
     */
    public function mains(): array
    {
        $mains = [];

        foreach ($this->packages() as $directory => $package) {
            if ($package['name'] === 'main' && !$this->skipped($directory)) {
                $mains[] = $directory;
            }
        }

        usort($mains, fn(string $a, string $b): int => [$a !== '.', !str_starts_with($a, 'cmd/'), $a] <=> [$b !== '.', !str_starts_with($b, 'cmd/'), $b]);

        return $mains;
    }

    public function serves(string $directory): bool
    {
        return $this->matching($directory, self::LISTENS) !== [];
    }

    public function grpcServer(?string $directory = null): bool
    {
        return $this->matching($directory, '/grpc\.NewServer\(/') !== [];
    }

    public function grpcOnly(string $directory): bool
    {
        return $this->grpcServer($directory) && $this->matching($directory, self::HTTP) === [];
    }

    /**
     * @return list<array{string, int, string}>
     */
    public function hardcoded(string $directory): array
    {
        return array_values(array_filter(
            $this->matching($directory, self::LISTENS),
            fn(array $line): bool => preg_match(self::LITERAL_PORT, $line[2]) === 1 && preg_match('/Getenv|LookupEnv/', $line[2]) !== 1,
        ));
    }

    public function readsPort(): bool
    {
        return $this->matching(null, '/(?:Getenv|LookupEnv)\(\s*"PORT"\s*\)|(?:env|envconfig):"PORT[",]|\.Run\(\s*\)|AutomaticEnv\(/') !== [];
    }

    /**
     * @return array<string, string>
     */
    public function variables(): array
    {
        $found = [];

        foreach ($this->matching(null, '/(?:Getenv|LookupEnv)\(\s*"[A-Z_]+"|(?:env|envconfig):"[A-Z_]+/') as [, , $text]) {
            preg_match_all('/(?:Getenv|LookupEnv)\(\s*"([A-Z_]+)"|(?:env|envconfig):"([A-Z_]+)/', $text, $names, PREG_SET_ORDER);

            foreach ($names as $name) {
                $variable = $name[1] !== '' ? $name[1] : ($name[2] ?? '');

                if (isset(self::VARIABLES[$variable])) {
                    $found[$variable] = self::VARIABLES[$variable];
                }
            }
        }

        ksort($found);

        return $found;
    }

    public function flag(string $directory): ?string
    {
        foreach ($this->matching($directory, '/\bp?flag\.(?:String|Int|Uint)(?:Var)?P?\(/') as [, , $text]) {
            if (preg_match('/\b(p?flag)\.(?:String|Int|Uint)(?:Var)?P?\(\s*(?:&[\w.]+\s*,\s*)?"([\w-]+)"/', $text, $matches) !== 1 || !isset(self::FLAGS[$matches[2]])) {
                continue;
            }

            $dashes = $matches[1] === 'pflag' ? '--' : '-';
            $value = self::FLAGS[$matches[2]] === 'port' ? '${PORT}' : '127.0.0.1:${PORT}';

            return "{$dashes}{$matches[2]}={$value}";
        }

        return null;
    }

    public function mentionsAddress(): bool
    {
        return $this->matching(null, '/(?:Getenv|LookupEnv)\(\s*"[A-Z_]*(?:PORT|ADDR|LISTEN|BIND)[A-Z_]*"|(?:env|envconfig):"[A-Z_]*(?:PORT|ADDR|LISTEN|BIND)[A-Z_]*"|flag\.\w+\((?:&[\w.]+\s*,\s*)?"[\w-]*(?:port|addr|listen|bind)[\w-]*"/i') !== [];
    }

    /**
     * @return array{string, int, string}|null
     */
    public function encoreImport(): ?array
    {
        $used = $this->encoreGeneratedInUse();

        foreach ($this->encoreLines() as [$file, $number, $text]) {
            if (str_starts_with($file, 'encore_gen/') && !in_array(dirname($file), $used, true)) {
                continue;
            }

            if (preg_match(self::ENCORE_IMPORT, $text, $matches) === 1 && !in_array($matches[2], self::ENCORE_PROVIDED, true)) {
                return [$file, $number, 'sdk.encore.dev/v2/' . $matches[2]];
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function encoreGeneratedInUse(): array
    {
        $imports = [];

        foreach ($this->encoreLines() as [$file, , $text]) {
            if (preg_match('~^(?:import\s+)?(?:[\w.]+\s+)?"[^"]*?/(encore_gen/[^"]+)"$~', $text, $matches) === 1) {
                $from = str_starts_with($file, 'encore_gen/') ? dirname($file) : '';
                $imports[$from][] = rtrim($matches[1], '/');
            }
        }

        $used = $imports[''] ?? [];

        for ($next = $used; $next !== [];) {
            $found = [];

            foreach ($next as $directory) {
                foreach ($imports[$directory] ?? [] as $imported) {
                    if (!in_array($imported, $used, true)) {
                        $used[] = $imported;
                        $found[] = $imported;
                    }
                }
            }

            $next = $found;
        }

        return array_values(array_unique($used));
    }

    /**
     * @return array{postgres: list<string>, migrations: ?string, redis: list<string>, secrets: list<string>, cron: list<array{file: string, line: int, id: ?string, path: ?string, every: ?string, schedule: ?string}>, calls: list<string>, gateways: list<string>, buckets: list<string>}
     */
    public function encoreResources(): array
    {
        $aliases = $this->encoreAliases();
        $found = ['postgres' => [], 'migrations' => null, 'redis' => [], 'secrets' => [], 'buckets' => []];
        $jobs = [];
        $calls = [];
        $gateways = [];
        $open = null;

        $declared = null;

        foreach ($this->encoreLines() as [$file, $number, $text]) {
            if (preg_match('/\b(\w+)\.(NewDatabase|Named)\(\s*"([^"]+)"/', $text, $matches) === 1 && in_array($aliases[$matches[1]] ?? null, ['postgres', 'redis'], true)) {
                $found[$aliases[$matches[1]]][] = $matches[3];

                if ($aliases[$matches[1]] === 'postgres' && $matches[2] === 'NewDatabase') {
                    $declared ??= [$file, $number];
                }
            } elseif (preg_match('/\b(\w+)\.New\[[^\]]+\]\(\s*"([^"]+)"/', $text, $matches) === 1 && ($aliases[$matches[1]] ?? null) === 'secrets') {
                $found['secrets'][] = $matches[2];
            } elseif (preg_match('/\b(\w+)\.(NewBucket|Named)\(\s*"([^"]+)"/', $text, $matches) === 1 && ($aliases[$matches[1]] ?? null) === 'objects') {
                $found['buckets'][] = $matches[3];
            }

            if ($found['migrations'] === null && $declared !== null && $file === $declared[0] && $number >= $declared[1] && preg_match('/\bMigrations:\s*"([^"]+)"/', $text, $matches) === 1) {
                $found['migrations'] = self::encorePath(dirname($file), $matches[1]);
            }

            if (preg_match('/\b(\w+)\.(NewServiceClient|Service)\(\s*"([^"]+)"/', $text, $matches) === 1 && in_array($aliases[$matches[1]] ?? null, $matches[2] === 'Service' ? ['env', 'clientrt'] : ['clients'], true)) {
                $calls[] = $matches[3];
            }

            if (preg_match('/\b(\w+)\.Gateway\(\s*"([^"]+)"/', $text, $matches) === 1 && ($aliases[$matches[1]] ?? null) === 'env') {
                $gateways[] = $matches[2];
            }

            if (preg_match('/\b(\w+)\.NewJob\(/', $text, $matches, PREG_OFFSET_CAPTURE) === 1 && ($aliases[$matches[1][0]] ?? null) === 'cron') {
                $text = substr($text, $matches[0][1] + strlen($matches[0][0]));
                $open = count($jobs);
                $jobs[$open] = ['file' => $file, 'line' => $number, 'id' => preg_match('/^\s*"([^"]+)"/', $text, $id) === 1 ? $id[1] : null, 'path' => null, 'every' => null, 'schedule' => null];
            } elseif ($open !== null && ($jobs[$open]['file'] !== $file || $text === '})')) {
                $open = null;
            }

            if ($open === null) {
                continue;
            }

            foreach (['path' => '/\bPath:\s*"([^"]*)"/', 'every' => '/\bEvery:\s*([^,}]+)/', 'schedule' => '/\bSchedule:\s*"([^"]*)"/'] as $field => $pattern) {
                if ($jobs[$open][$field] === null && preg_match($pattern, $text, $matches) === 1) {
                    $jobs[$open][$field] = trim($matches[1]);
                }
            }

            if (str_contains($text, '})')) {
                $open = null;
            }
        }

        return [
            'postgres' => array_values(array_unique($found['postgres'])),
            'migrations' => $found['migrations'],
            'redis' => array_values(array_unique($found['redis'])),
            'secrets' => array_values(array_unique($found['secrets'])),
            'cron' => $jobs,
            'calls' => array_values(array_unique($calls)),
            'gateways' => array_values(array_unique($gateways)),
            'buckets' => array_values(array_unique($found['buckets'])),
        ];
    }

    /**
     * @return array{topics: list<string>, subscriptions: list<array{topic: string, name: string}>, ordered: list<array{string, int, string, bool}>, unresolved: list<array{string, int, string, string}>, unreadable: list<array{string, int, string}>, settings: list<array{string, int, string, string, string}>}
     */
    public function encorePubSub(): array
    {
        $aliases = $this->encoreAliases();
        $lines = $this->encoreLines();
        $topics = [];
        $variables = [];
        $ordered = [];
        $pending = [];
        $unreadable = [];
        $settings = [];
        $open = null;

        foreach ($lines as $index => [$file, $number, $text]) {
            if ($open !== null && ($open[0] !== $file || $text === ')' || str_starts_with($text, '})'))) {
                $open = null;
            }

            if (preg_match('/\b(\w+)\.(NewTopic|NewOrderedTopic|Named|NamedOrdered)\b/', $text, $matches, PREG_OFFSET_CAPTURE) === 1 && ($aliases[$matches[1][0]] ?? null) === 'pubsub') {
                $arguments = self::callArguments(substr($text, $matches[0][1] + strlen($matches[0][0])));
                $open = null;

                if ($arguments === null || preg_match('/^\s*"([^"]*)"/', $arguments, $name) !== 1) {
                    $unreadable[] = [$file, $number, $matches[2][0]];

                    continue;
                }

                $topics[] = $name[1];

                if (preg_match('/^(?:var\s+)?(\w+)\b[^=]*=$/', rtrim(substr($text, 0, $matches[0][1])), $variable) === 1) {
                    $variables[$variable[1]][] = $name[1];
                }

                if (str_contains($matches[2][0], 'Ordered')) {
                    $ordered[] = [$file, $number, $name[1], $matches[2][0] === 'NewOrderedTopic'];
                }

                if (str_starts_with($matches[2][0], 'New')) {
                    $open = [$file, 'topic', $name[1]];
                }
            } elseif (preg_match('/\b(\w+)\.NewSubscription\b/', $text, $matches, PREG_OFFSET_CAPTURE) === 1 && ($aliases[$matches[1][0]] ?? null) === 'pubsub') {
                $arguments = self::callArguments(substr($text, $matches[0][1] + strlen($matches[0][0])));
                $next = $lines[$index + 1] ?? null;
                $open = null;

                if ($arguments === '' && $next !== null && $next[0] === $file && $next[1] === $number + 1) {
                    $arguments = $next[2];
                }

                if ($arguments === null || preg_match('/^\s*([^,]+?)\s*,\s*"([^"]*)"/', $arguments, $subscription) !== 1) {
                    $unreadable[] = [$file, $number, 'NewSubscription'];

                    continue;
                }

                $pending[] = [$file, $number, $subscription[2], $subscription[1]];
                $open = [$file, 'subscription', $subscription[2]];
            }

            if ($open === null) {
                continue;
            }

            $pattern = $open[1] === 'topic' ? '/\b(ExactlyOnce)\s*:\s*true\b/' : '/\b(Filter|Worker|MaxAttempts|MaxConcurrency|AckDeadline|MessageRetention|MinBackoff|MaxBackoff)\s*:/';

            if (preg_match($pattern, $text, $field) === 1) {
                $settings[] = [$file, $number, $open[1], $open[2], $field[1]];
            }

            if (str_ends_with($text, '})') || str_ends_with($text, ')') && !str_ends_with($text, '(')) {
                $open = null;
            }
        }

        $subscriptions = [];
        $unresolved = [];

        foreach ($pending as [$file, $number, $name, $expression]) {
            $candidates = preg_match('/^(?:\w+\.)?(\w+)$/', $expression, $variable) === 1 ? array_values(array_unique($variables[$variable[1]] ?? [])) : [];

            if (count($candidates) === 1) {
                $subscriptions[$candidates[0] . '/' . $name] = ['topic' => $candidates[0], 'name' => $name];
            } else {
                $unresolved[] = [$file, $number, $name, $expression];
            }
        }

        return ['topics' => array_values(array_unique($topics)), 'subscriptions' => array_values($subscriptions), 'ordered' => $ordered, 'unresolved' => $unresolved, 'unreadable' => $unreadable, 'settings' => $settings];
    }

    private static function callArguments(string $text): ?string
    {
        if (str_starts_with($text, '[')) {
            $depth = 0;

            for ($index = 0, $length = strlen($text); $index < $length; $index++) {
                $depth += match ($text[$index]) {
                    '[' => 1,
                    ']' => -1,
                    default => 0,
                };

                if ($depth === 0) {
                    break;
                }
            }

            $text = $depth === 0 ? substr($text, $index + 1) : '';
        }

        return str_starts_with($text, '(') ? trim(substr($text, 1)) : null;
    }

    /**
     * @return list<string>
     */
    public function encoreFrontends(): array
    {
        $aliases = $this->encoreAliases();
        $names = [];

        foreach ($this->encoreLines() as [, , $text]) {
            if (preg_match('/\b(\w+)\.Frontend\(\s*"([^"]+)"/', $text, $matches) === 1 && ($aliases[$matches[1]] ?? null) === 'env') {
                $names[] = $matches[2];
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @return array{string, int}|null
     */
    public function encoreImportOf(string $package): ?array
    {
        foreach ($this->encoreLines() as [$file, $number, $text]) {
            if (preg_match(self::ENCORE_IMPORT, $text, $matches) === 1 && $matches[2] === $package) {
                return [$file, $number];
            }
        }

        return null;
    }

    public function encoreServes(): bool
    {
        $aliases = $this->encoreAliases();

        foreach ($this->encoreLines() as [, , $text]) {
            if (preg_match('/\b(\w+)\.Serve\(/', $text, $matches) === 1 && ($aliases[$matches[1]] ?? null) === 'gateway') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private function encoreAliases(): array
    {
        $aliases = [];

        foreach ($this->encoreLines() as [, , $text]) {
            if (preg_match(self::ENCORE_IMPORT, $text, $matches) === 1 && in_array($matches[2], self::ENCORE_PROVIDED, true)) {
                $aliases[$matches[1] !== '' ? $matches[1] : basename($matches[2])] = basename($matches[2]);
            }
        }

        return $aliases;
    }

    public static function encoreSeconds(?string $every): ?int
    {
        if ($every === null) {
            return null;
        }

        $seconds = 0;

        foreach (explode('+', $every) as $term) {
            $term = trim($term);

            if (preg_match('/^\d+$/', $term) === 1) {
                $seconds += (int) $term;
            } elseif (preg_match('/^(?:(\d+)\s*\*\s*)?\w+\.(Minute|Hour)(?:\s*\*\s*(\d+))?$/', $term, $matches) === 1) {
                $seconds += (int) (($matches[1] ?? '') === '' ? 1 : $matches[1]) * (int) (($matches[3] ?? '') === '' ? 1 : $matches[3]) * ($matches[2] === 'Hour' ? 3600 : 60);
            } else {
                return null;
            }
        }

        return $seconds;
    }

    public static function encoreEvery(?string $every, ?string $schedule): ?int
    {
        $seconds = self::encoreSeconds($every);

        if ($schedule !== null || $seconds === null || $seconds < 60 || $seconds % 60 !== 0 || self::encoreSchedule($every, null) !== null) {
            return null;
        }

        return 1440 % intdiv($seconds, 60) === 0 ? intdiv($seconds, 60) : null;
    }

    public static function encoreSchedule(?string $every, ?string $schedule): ?string
    {
        if ($schedule !== null) {
            return CronExpression::problem($schedule) === null ? $schedule : null;
        }

        $seconds = self::encoreSeconds($every);
        $minutes = $seconds === null || $seconds % 60 !== 0 ? 0 : intdiv($seconds, 60);

        return match (true) {
            $minutes < 1 => null,
            $minutes < 60 && 60 % $minutes === 0 => $minutes === 1 ? '* * * * *' : "*/{$minutes} * * * *",
            $minutes === 1440 => '0 0 * * *',
            $minutes % 60 === 0 && $minutes < 1440 && 24 % intdiv($minutes, 60) === 0 => $minutes === 60 ? '0 * * * *' : '0 */' . intdiv($minutes, 60) . ' * * *',
            default => null,
        };
    }

    private static function encorePath(string $directory, string $path): string
    {
        $path = rtrim((string) preg_replace('~^(?:\./)+~', '', $path), '/');

        return $directory === '.' || $path === '' ? $path : "{$directory}/{$path}";
    }

    /**
     * @return list<array{string, int, string}>
     */
    private function encoreLines(): array
    {
        $lines = [];

        foreach ($this->packages() as $directory => $package) {
            if ($this->skipped($directory)) {
                continue;
            }

            $current = null;
            $comment = false;

            foreach ($package['lines'] as [$file, $number, $text]) {
                if (str_ends_with($file, '_test.go')) {
                    continue;
                }

                if ($file !== $current) {
                    $current = $file;
                    $comment = false;
                }

                $text = trim($text);

                if ($comment || str_starts_with($text, '/*')) {
                    $end = strpos($text, '*/', $comment ? 0 : 2);
                    $comment = $end === false;
                    $text = $end === false ? '' : trim(substr($text, $end + 2));
                }

                $text = self::code($text);

                if ($text !== '') {
                    $lines[] = [$file, $number, $text];
                }
            }
        }

        return $lines;
    }

    private static function code(string $text): string
    {
        $quote = null;

        for ($index = 0, $length = strlen($text); $index < $length; $index++) {
            $character = $text[$index];

            if ($quote !== null) {
                if ($character === '\\' && $quote !== '`') {
                    $index++;
                } elseif ($character === $quote) {
                    $quote = null;
                }
            } elseif ($character === '"' || $character === '`' || $character === "'") {
                $quote = $character;
            } elseif ($character === '/' && ($text[$index + 1] ?? '') === '/') {
                return rtrim(substr($text, 0, $index));
            } elseif ($character === '/' && ($text[$index + 1] ?? '') === '*') {
                $end = strpos($text, '*/', $index + 2);

                return rtrim(rtrim(substr($text, 0, $index)) . ($end === false ? '' : ' ' . self::code(trim(substr($text, $end + 2)))));
            }
        }

        return $text;
    }

    public function cgo(): bool
    {
        return $this->matching(null, '/^import "C"$|^"C"$/') !== [];
    }

    /**
     * @return list<array{string, int, string}>
     */
    private function matching(?string $directory, string $pattern): array
    {
        $found = [];

        foreach ($this->packages() as $name => $package) {
            if ($directory !== null && $name !== $directory) {
                continue;
            }

            foreach ($package['lines'] as $line) {
                if (preg_match($pattern, $line[2]) === 1) {
                    $found[] = $line;
                }
            }
        }

        return $found;
    }

    /**
     * @return array<string, array{name: ?string, lines: list<array{string, int, string}>}>
     */
    private function packages(): array
    {
        $packages = [];

        foreach ($this->lines as $file => $lines) {
            if ($this->ignored($lines)) {
                continue;
            }

            $directory = str_contains($file, '/') ? dirname($file) : '.';
            $packages[$directory] ??= ['name' => null, 'lines' => []];

            foreach ($lines as [$number, $text]) {
                if ($packages[$directory]['name'] === null && preg_match('/^package\s+(\w+)/', $text, $matches) === 1) {
                    $packages[$directory]['name'] = $matches[1];
                }

                $packages[$directory]['lines'][] = [$file, $number, $text];
            }
        }

        return $packages;
    }

    /**
     * @param  list<array{int, string}>  $lines
     */
    private function ignored(array $lines): bool
    {
        foreach ($lines as [, $text]) {
            if (preg_match('~^//go:build\s+(?:ignore|tools)\s*$~', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    private function skipped(string $directory): bool
    {
        return self::skippedFolder($directory);
    }

    public static function skippedFolder(string $directory): bool
    {
        if ($directory === '.') {
            return false;
        }

        foreach (explode('/', $directory) as $part) {
            if (in_array($part, self::SKIPPED, true) || str_starts_with($part, '_') || str_starts_with($part, '.')) {
                return true;
            }
        }

        return false;
    }
}
