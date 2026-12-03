<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Services\Runtime\RepositoryFacts;
use App\Stacks\ProxyTrust;

test('a Laravel Rust or Laravel Go app whose code trusts no proxy is told the file and the line to add', function (ApplicationType $type, string $framework, array $files, ?array $missing) {
    expect(ProxyTrust::missing($type, $framework, new RepositoryFacts($files, complete: true)))->toBe($missing);
})->with([
    'Laravel Rust without trust_proxies' => [ApplicationType::Rust, 'laravel-rust', ['src/app.rs' => "Application::configure()\n"], ['file' => 'src/app.rs', 'line' => 'middleware.trust_proxies(["127.0.0.1"])']],
    'Laravel Rust that trusts a proxy' => [ApplicationType::Rust, 'laravel-rust', ['src/app.rs' => "middleware.trust_proxies([\"127.0.0.1\"]);\n"], null],
    'Laravel Rust without src/app.rs' => [ApplicationType::Rust, 'laravel-rust', [], null],
    'Laravel Go without Proxies' => [ApplicationType::Go, 'laravel-go', ['bootstrap/app.go' => "Middleware: func(m *laravel.Middleware, cfg *config.Config) {},\n"], ['file' => 'bootstrap/app.go', 'line' => 'm.Proxies = []string{"127.0.0.1"}']],
    'Laravel Go that trusts a proxy' => [ApplicationType::Go, 'laravel-go', ['bootstrap/app.go' => "m.Proxies = []string{\"127.0.0.1\"}\n"], null],
    'another Rust framework' => [ApplicationType::Rust, 'axum', ['src/app.rs' => "Router::new()\n"], null],
    'a Laravel Rust name on a Go app' => [ApplicationType::Go, 'laravel-rust', ['src/app.rs' => "Application::configure()\n"], null],
    'a PHP Laravel app' => [ApplicationType::Php, 'laravel', ['bootstrap/app.go' => "package bootstrap\n"], null],
]);
