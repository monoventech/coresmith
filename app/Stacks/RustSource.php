<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

final readonly class RustSource
{
    public const FLAGS = [
        'port' => 'port', 'http-port' => 'port',
        'addr' => 'address', 'address' => 'address', 'listen' => 'address', 'bind' => 'address', 'listen-addr' => 'address', 'listen-address' => 'address', 'http-addr' => 'address',
    ];

    private const LISTENS = '/TcpListener::(?:bind|new)\(|HttpServer::new\(|\.bind\(|\.listen\(|warp::serve\(|axum::serve\(|Server::(?:bind|new|builder)\(|\.run\(\s*\(?\s*\[|\.serve\(\s*(?:\w+\.parse|"|\(?\s*\[)|SocketAddr::(?:from|new)\(|"[^"]*:\d{2,5}"\s*\.parse/';

    private const LITERALS = [
        '/"(?:[A-Za-z0-9.\-]+|\[[0-9A-Fa-f:]*\]):(\d{2,5})"/',
        '/\(\s*"[^"]*"\s*,\s*(\d{2,5})\s*\)/',
        '/\(\s*\[\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*\]\s*,\s*(\d{2,5})\s*\)/',
        '/SocketAddr::new\([^)]*\)\s*,\s*(\d{2,5})\s*\)/',
    ];

    private const ENV_READ = '/(?:env::var(?:_os)?|dotenvy::var|dotenv::var|std::env::var(?:_os)?)\(\s*"([A-Z0-9_]+)"\s*\)|\benv\s*=\s*"([A-Z0-9_]+)"/';

    /**
     * @param  array<string, list<array{int, string}>>  $lines
     */
    public function __construct(private array $lines) {}

    public function readsPort(): bool
    {
        return in_array('PORT', $this->readVariables(), true);
    }

    /**
     * @return array<string, string>
     */
    public function variables(): array
    {
        $found = [];

        foreach ($this->readVariables() as $variable) {
            $kind = GoSource::VARIABLES[$variable] ?? null;

            if ($kind !== null) {
                $found[$variable] = $kind;
            }
        }

        ksort($found);

        return $found;
    }

    /**
     * @return list<array{string, int, string, string}>
     */
    public function hardcoded(?string $file = null): array
    {
        $found = [];

        foreach ($this->matching($file, self::LISTENS) as [$path, $number, $text]) {
            if (preg_match(self::ENV_READ, $text) === 1) {
                continue;
            }

            foreach (self::LITERALS as $literal) {
                if (preg_match($literal, $text, $port) === 1) {
                    $found[] = [$path, $number, $text, $port[1]];

                    break;
                }
            }
        }

        return $found;
    }

    public function flag(?string $file = null): ?string
    {
        foreach ($this->matching($file, '/#\[(?:arg|clap|structopt)\([^]]*\blong\b/') as [$path, $number, $text]) {
            $next = $this->line($path, $number + 1) ?? '';

            if (preg_match('/\blong\s*=\s*"([\w-]+)"/', $text, $named) === 1) {
                $name = $named[1];
            } elseif (preg_match('/\)\]\s*(?:pub\s+)?(\w+)\s*:/', $text, $field) === 1 || preg_match('/^\s*(?:pub\s+)?(\w+)\s*:/', $next, $field) === 1) {
                $name = str_replace('_', '-', $field[1]);
            } else {
                continue;
            }

            if (isset(self::FLAGS[$name]) && preg_match('/\benv\s*=/', $text) !== 1) {
                return '--' . $name . ' ' . (self::FLAGS[$name] === 'port' ? '${PORT}' : '127.0.0.1:${PORT}');
            }
        }

        return null;
    }

    public function serves(string $file): bool
    {
        return $this->matching($file, self::LISTENS) !== [] || $this->matching($file, '/#\[(?:launch|rocket::main|shuttle_runtime::main)\]|\blaravel::|\bloco_rs::cli::main|leptos_axum::|dioxus::(?:launch|LaunchBuilder)/') !== [];
    }

    public function grpcOnly(string $file): bool
    {
        return $this->matching($file, '/tonic::transport::Server|Server::builder\(\)/') !== []
            && $this->matching($file, '/axum::serve|HttpServer::new|warp::serve|Router::new\(\)\s*\.route|\.into_router\(\)/') === [];
    }

    /**
     * @return list<string>
     */
    private function readVariables(): array
    {
        $found = [];

        foreach ($this->matching(null, self::ENV_READ) as [, , $text]) {
            preg_match_all(self::ENV_READ, $text, $names, PREG_SET_ORDER);

            foreach ($names as $name) {
                $variable = ($name[1] ?? '') !== '' ? $name[1] : ($name[2] ?? '');

                if ($variable !== '' && !in_array($variable, $found, true)) {
                    $found[] = $variable;
                }
            }
        }

        return $found;
    }

    private function line(string $path, int $number): ?string
    {
        foreach ($this->lines[$path] ?? [] as [$at, $text]) {
            if ($at === $number) {
                return $text;
            }
        }

        return null;
    }

    /**
     * @return list<array{string, int, string}>
     */
    private function matching(?string $file, string $pattern): array
    {
        $found = [];

        foreach ($this->lines as $path => $lines) {
            if ($file !== null && $path !== $file) {
                continue;
            }

            foreach ($lines as [$number, $text]) {
                if (preg_match($pattern, $text) === 1) {
                    $found[] = [$path, $number, $text];
                }
            }
        }

        return $found;
    }
}
