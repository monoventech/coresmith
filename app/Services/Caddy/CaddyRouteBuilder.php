<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Caddy;

use App\Enums\PowerState;
use App\Exceptions\InvalidRouteConfigException;
use App\Models\Application;
use App\Models\ServerFrontDoor;
use App\Services\Address\DomainTwins;
use App\Services\Deployment\EncoreDispatcher;
use App\Services\Deployment\EncoreFrontends;
use App\Services\Monitors\AppAnswers;
use App\Services\Panel\Reverb;
use App\Services\Process\WakeOnVisit;
use App\Services\SafeName;
use App\Services\Tunnel\EdgeRedirects;
use App\Stacks\GoFrameworks;
use App\Stacks\Route;
use stdClass;

final class CaddyRouteBuilder
{
    public const APPS_ROOT = '/var/coresmith/apps';

    public const BUILT_FILES = ['*.js', '*.mjs', '*.css', '*.map', '*.json', '*.wasm', '*.woff', '*.woff2', '*.ttf', '*.otf', '*.eot', '*.svg', '*.png', '*.jpg', '*.jpeg', '*.gif', '*.webp', '*.avif', '*.ico'];

    public const REVALIDATE_PAGES = [
        'handler' => 'headers',
        'response' => [
            'require' => ['headers' => ['Cache-Control' => null, 'Content-Type' => ['text/html*']]],
            'set' => ['Cache-Control' => ['no-cache']],
        ],
    ];

    private const SECURITY_HEADERS = [
        'X-Frame-Options' => 'SAMEORIGIN',
        'X-Content-Type-Options' => 'nosniff',
        'X-XSS-Protection' => '1; mode=block',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
        'Strict-Transport-Security' => 'max-age=31536000; includeSubDomains; preload',
    ];

    private const ENCORE_HEADERS = ['handler' => 'headers', 'request' => ['delete' => ['X-Encore-Cron-Execution', 'X-Encore-Cron-Trigger', 'X-Encore-Meta-Ctx-*']]];

    public static function doorRouteId(ServerFrontDoor $frontDoor): string
    {
        return 'door-' . $frontDoor->server_id;
    }

    /**
     * @param  list<string>  $hosts
     * @return array<string, mixed>
     */
    public function door(ServerFrontDoor $frontDoor, array $hosts): array
    {
        $home = (string) $frontDoor->home_address;

        return [
            '@id' => self::doorRouteId($frontDoor),
            'match' => [['host' => $hosts]],
            'handle' => [[
                'handler' => 'subroute',
                'routes' => [
                    [
                        'match' => [['path' => ['/.well-known/acme-challenge/*']]],
                        'handle' => [['handler' => 'reverse_proxy', 'upstreams' => [['dial' => "{$home}:80"]]]],
                        'terminal' => true,
                    ],
                    [
                        'handle' => [[
                            'handler' => 'reverse_proxy',
                            'upstreams' => [['dial' => "{$home}:443"]],
                            'headers' => ['request' => ['set' => ['Host' => ['{http.request.host}']]]],
                            'transport' => ['protocol' => 'http', 'tls' => ['insecure_skip_verify' => true, 'server_name' => '{http.request.host}']],
                        ]],
                    ],
                ],
            ]],
            'terminal' => true,
        ];
    }

    public static function routeId(Application $application): string
    {
        return self::routeIdFor((string) $application->getKey());
    }

    public static function routeIdFor(string $applicationId): string
    {
        return 'app-' . $applicationId;
    }

    /**
     * @return array<string, mixed>
     */
    public function build(Application $application): array
    {
        $twins = $this->twins($application);

        return [
            '@id' => self::routeId($application),
            'match' => [
                ['host' => [...$this->domains($application), ...array_keys($twins)]],
            ],
            'handle' => $this->handle($application, $twins),
            'terminal' => true,
        ];
    }

    /**
     * @return list<string>
     */
    public function hosts(Application $application): array
    {
        return [...$this->domains($application), ...array_keys($this->twins($application))];
    }

    /**
     * @return array<string, string>
     */
    public function twins(Application $application): array
    {
        $twins = app(DomainTwins::class)->for($application);

        foreach (array_keys($twins) as $twin) {
            SafeName::assertDomain($twin);
        }

        return $twins;
    }

    /**
     * @return array<string, mixed>
     */
    public function addressServer(Application $application, string $listen, string $kind): array
    {
        return [
            '@id' => self::addressServerId($application, $kind),
            'listen' => [$listen],
            'automatic_https' => ['disable' => true],
            'routes' => [['handle' => $this->handle($application), 'terminal' => true]],
            'logs' => new stdClass,
        ];
    }

    /**
     * @param  array<string, string>  $twins
     * @return list<array<string, mixed>>
     */
    private function handle(Application $application, array $twins = []): array
    {
        return [
            [
                'handler' => 'subroute',
                'routes' => [
                    ...$this->redirectTwins($twins),
                    ...match (true) {
                        $this->offline($application) => [$this->serveMaintenancePage($application)],
                        $application->power_state === PowerState::Sleeping => [$this->wakeOnVisit($application)],
                        default => [
                            $this->blockSensitivePaths(),
                            ...$this->serveApplication($application),
                        ],
                    },
                ],
            ],
        ];
    }

    /**
     * @param  array<string, string>  $twins
     * @return list<array<string, mixed>>
     */
    private function redirectTwins(array $twins): array
    {
        $routes = [];

        foreach ($twins as $twin => $target) {
            $routes[] = [
                'match' => [['host' => [$twin]]],
                'handle' => [[
                    'handler' => 'static_response',
                    'status_code' => 308,
                    'headers' => ['Location' => ['https://' . $target . '{http.request.uri}']],
                ]],
                'terminal' => true,
            ];
        }

        return $routes;
    }

    public static function addressServerId(Application $application, string $kind): string
    {
        return 'coresmith-app-' . $application->slug . '-' . $kind;
    }

    /**
     * @return list<string>
     */
    public function domains(Application $application): array
    {
        $domains = $application->allDomains();

        if ($domains === []) {
            throw InvalidRouteConfigException::missingDomain();
        }

        return array_map(SafeName::assertDomain(...), $domains);
    }

    public function offline(Application $application): bool
    {
        return $application->power_state === PowerState::Stopped || $this->maintenanceMode($application);
    }

    public function maintenanceMode(Application $application): bool
    {
        return (bool) (((array) $application->toggles)['maintenance_mode'] ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    private function serveMaintenancePage(Application $application): array
    {
        $message = $application->power_state === PowerState::Stopped
            ? 'Its owner has stopped it for now.'
            : 'It is down for maintenance and will be back shortly.';

        return $this->holdingPage('300', $this->holdingBody($application, 'is unavailable', $message, false));
    }

    /**
     * @return array<string, mixed>
     */
    private function serveStartingPage(Application $application): array
    {
        return $this->holdingPage('5', $this->holdingBody($application, 'is starting', 'It was idle and is starting up. This page reloads by itself in a few seconds.', true));
    }

    /**
     * @return array<string, mixed>
     */
    private function wakeOnVisit(Application $application): array
    {
        $armed = ['root' => WakeOnVisit::DIRECTORY, 'try_files' => ['/' . SafeName::assertSlug($application->slug)]];

        return [
            'handle' => [[
                'handler' => 'subroute',
                'routes' => [
                    [
                        'match' => [['file' => $armed, 'header' => ['User-Agent' => [AppAnswers::USER_AGENT, EdgeRedirects::AGENT]]]],
                        ...$this->serveStartingPage($application),
                        'terminal' => true,
                    ],
                    ['match' => [['file' => $armed]], 'handle' => [$this->wakeCall($application)]],
                    $this->blockSensitivePaths(),
                    ...$this->serveApplication($application),
                ],
                'errors' => ['routes' => [$this->serveStartingPage($application)]],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function wakeCall(Application $application): array
    {
        return [
            'handler' => 'reverse_proxy',
            'rewrite' => ['method' => 'GET', 'uri' => '/'],
            'headers' => ['request' => [
                'set' => [WakeOnVisit::HEADER => [SafeName::assertSlug($application->slug)]],
                'delete' => ['Cookie', 'Authorization', 'Upgrade'],
            ]],
            'transport' => ['protocol' => 'http', 'response_header_timeout' => '30s'],
            'upstreams' => [['dial' => 'unix/' . WakeOnVisit::SOCKET]],
            'handle_response' => [
                ['match' => ['status_code' => [2]], 'routes' => [['handle' => [['handler' => 'headers', 'request' => ['delete' => [WakeOnVisit::HEADER]]]]]]],
                ['routes' => [$this->serveStartingPage($application)]],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function holdingPage(string $retryAfter, string $body): array
    {
        return [
            'handle' => [
                ...$this->securityHeaders(),
                [
                    'handler' => 'headers',
                    'response' => ['set' => [
                        'Content-Type' => ['text/html; charset=utf-8'],
                        'Cache-Control' => ['no-store'],
                        'Retry-After' => [$retryAfter],
                    ]],
                ],
                [
                    'handler' => 'static_response',
                    'status_code' => 503,
                    'body' => $body,
                ],
            ],
        ];
    }

    private function holdingBody(Application $application, string $state, string $message, bool $reloads): string
    {
        $name = htmlspecialchars($application->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $refresh = $reloads ? "\n<meta http-equiv=\"refresh\" content=\"5\">" : '';

        return <<<HTML
            <!doctype html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="robots" content="noindex">{$refresh}
            <title>{$name} {$state}</title>
            <style>
            :root{color-scheme:light dark}
            body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0b0b0c;color:#e8e8ea;font:16px/1.6 ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif}
            main{max-width:32rem;padding:2rem;text-align:center}
            h1{margin:0 0 .5rem;font-size:1.25rem;font-weight:600}
            p{margin:0;color:#a1a1aa}
            @media(prefers-color-scheme:light){body{background:#fafafa;color:#18181b}p{color:#52525b}}
            </style>
            </head>
            <body><main><h1>{$name} {$state}</h1><p>{$message}</p></main></body>
            </html>
            HTML;
    }

    /**
     * @return array<string, mixed>
     */
    private function blockSensitivePaths(): array
    {
        return [
            'match' => [
                ['path' => SensitivePaths::PATHS],
            ],
            'handle' => [
                ['handler' => 'static_response', 'status_code' => 404],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serveApplication(Application $application): array
    {
        $route = $application->type->language()->route($application);

        return [
            ...($route === Route::ReverseProxyWithGrpc ? [['match' => [EncoreDispatcher::GRPC], 'handle' => [self::ENCORE_HEADERS, ['handler' => 'reverse_proxy', 'transport' => ['protocol' => 'http', 'versions' => ['h2c', '2']], 'upstreams' => [['dial' => '127.0.0.1:' . $application->base_port]]]], 'terminal' => true]] : []),
            [
                'handle' => [
                    ...($application->framework === GoFrameworks::ENCORE ? [self::ENCORE_HEADERS] : []),
                    ...($route->servesFiles() ? [['handler' => 'vars', 'root' => $this->documentRoot($application)]] : []),
                    ...$this->securityHeaders(),
                    ...(in_array($route, [Route::FileServer, Route::SinglePage, Route::EncoreFrontend], true) ? [self::REVALIDATE_PAGES] : []),
                    ['handler' => 'encode', 'encodings' => ['gzip' => (object) [], 'zstd' => (object) []], 'prefer' => ['gzip', 'zstd']],
                ],
            ],
            ...$this->reverbRoutes($application),
            ...$this->applicationRoutes($application, $route),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function reverbRoutes(Application $application): array
    {
        $reverb = app(Reverb::class);
        $credentials = $reverb->credentials($application);

        if (!$reverb->live($application) || $credentials === null || preg_match(Reverb::ID_PATTERN, $credentials['id']) !== 1 || preg_match(Reverb::ID_PATTERN, $credentials['key']) !== 1) {
            return [];
        }

        $proxy = [['handler' => 'reverse_proxy', 'upstreams' => [['dial' => '127.0.0.1:' . $reverb->port($application)]]]];

        return [
            ['match' => [['path' => ['/app/' . $credentials['key']], 'header' => ['Upgrade' => ['websocket']]]], 'handle' => $proxy],
            ['match' => [['path' => ['/apps/' . $credentials['id'] . '/*']]], 'handle' => $proxy],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function securityHeaders(): array
    {
        $defaults = [];

        foreach (self::SECURITY_HEADERS as $name => $value) {
            $defaults[] = [
                'handler' => 'headers',
                'response' => [
                    'require' => ['headers' => [$name => null]],
                    'set' => [$name => [$value]],
                ],
            ];
        }

        return [
            ...$defaults,
            [
                'handler' => 'headers',
                'response' => [
                    'delete' => ['Server', 'X-Powered-By'],
                    'deferred' => true,
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function applicationRoutes(Application $application, Route $route): array
    {
        return match ($route) {
            Route::PhpFastcgi => [
                $this->previousFiles($application),
                [
                    'match' => [['file' => ['try_files' => ['{http.request.uri.path}/index.php']], 'not' => [['path' => ['*/']]]]],
                    'handle' => [[
                        'handler' => 'static_response',
                        'headers' => ['Location' => ['{http.request.orig_uri.path}/{http.request.orig_uri.prefixed_query}']],
                        'status_code' => 308,
                    ]],
                ],
                [
                    'match' => [['file' => [
                        'try_files' => ['{http.request.uri.path}', '{http.request.uri.path}/index.php', 'index.php'],
                        'try_policy' => 'first_exist_fallback',
                        'split_path' => ['.php'],
                    ]]],
                    'handle' => [['handler' => 'rewrite', 'uri' => '{http.matchers.file.relative}']],
                ],
                [
                    'match' => [['path' => ['*.php']]],
                    'handle' => [[
                        'handler' => 'reverse_proxy',
                        'transport' => ['protocol' => 'fastcgi', 'resolve_root_symlink' => true, 'split_path' => ['.php']],
                        'upstreams' => [['dial' => 'unix/' . $this->fpmSocket($application)]],
                    ]],
                ],
                ['handle' => [['handler' => 'file_server']]],
            ],
            Route::FileServer => [
                [
                    'match' => [['file' => ['try_files' => ['{http.request.uri.path}', '{http.request.uri.path}.html', '{http.request.uri.path}/index.html']]]],
                    'handle' => [['handler' => 'rewrite', 'uri' => '{http.matchers.file.relative}'], ['handler' => 'file_server']],
                    'terminal' => true,
                ],
                $this->previousFiles($application),
                [
                    'match' => [['file' => ['try_files' => ['/404.html']]]],
                    'handle' => [['handler' => 'rewrite', 'uri' => '/404.html'], ['handler' => 'file_server', 'status_code' => 404]],
                    'terminal' => true,
                ],
                ['handle' => [['handler' => 'file_server']]],
            ],
            Route::SinglePage => [
                $this->previousFiles($application),
                [
                    'match' => [['file' => ['try_files' => ['{http.request.uri.path}', '{http.request.uri.path}/', '/index.html']]]],
                    'handle' => [['handler' => 'rewrite', 'uri' => '{http.matchers.file.relative}']],
                ],
                ['handle' => [['handler' => 'file_server']]],
            ],
            Route::EncoreFrontend => [
                ['match' => [['path_regexp' => ['pattern' => '/\\.'], 'not' => [['path' => ['/.well-known/*']]]]], 'handle' => [['handler' => 'static_response', 'status_code' => 404]], 'terminal' => true],
                $this->previousFiles($application),
                [
                    'match' => [['file' => ['try_files' => ['{http.request.uri.path}', '{http.request.uri.path}.html', '{http.request.uri.path}/index.html']]]],
                    'handle' => [['handler' => 'rewrite', 'uri' => '{http.matchers.file.relative}'], ['handler' => 'file_server']],
                    'terminal' => true,
                ],
                ...(EncoreFrontends::tooling($application)['fallback'] ?? null) === 'index' ? [] : [
                    [
                        'match' => [['file' => ['try_files' => ['/404.html']]]],
                        'handle' => [['handler' => 'rewrite', 'uri' => '/404.html'], ['handler' => 'file_server', 'status_code' => 404]],
                        'terminal' => true,
                    ],
                ],
                [
                    'match' => [['not' => [['path' => (EncoreFrontends::tooling($application)['fallback'] ?? null) === 'index' ? ['/.well-known/*'] : ['/assets/*', '/.well-known/*']]]]],
                    'handle' => [['handler' => 'rewrite', 'uri' => '/index.html'], ['handler' => 'file_server']],
                    'terminal' => true,
                ],
                ['handle' => [['handler' => 'file_server']]],
            ],
            Route::ReverseProxy, Route::ReverseProxyWithGrpc => [
                ['handle' => [[
                    'handler' => 'reverse_proxy',
                    'upstreams' => [['dial' => '127.0.0.1:' . $application->base_port]],
                ]]],
            ],
            Route::ReverseProxyHttp2 => [
                ['handle' => [[
                    'handler' => 'reverse_proxy',
                    'transport' => ['protocol' => 'http', 'versions' => ['h2c', '2']],
                    'upstreams' => [['dial' => '127.0.0.1:' . $application->base_port]],
                ]]],
            ],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function previousFiles(Application $application): array
    {
        $path = '{http.request.uri.path}';
        $previous = $this->previousRoot($application);

        return [
            'match' => [[
                'path' => self::BUILT_FILES,
                'not' => [['file' => ['try_files' => [$path]]]],
                'file' => ['root' => $previous, 'try_files' => [$path]],
            ]],
            'handle' => [['handler' => 'file_server', 'root' => $previous]],
            'terminal' => true,
        ];
    }

    public function documentRoot(Application $application): string
    {
        return $this->root($application, 'current');
    }

    public function previousRoot(Application $application): string
    {
        return $this->root($application, 'previous');
    }

    private function root(Application $application, string $release): string
    {
        $base = self::APPS_ROOT . '/' . SafeName::assertSlug($application->slug) . '/' . $release;
        $directory = trim((string) $application->directory, '/');
        $web = trim((string) $application->web_directory, '/');

        $path = $base;

        if ($directory !== '') {
            $path .= '/' . $directory;
        }

        if ($web !== '') {
            $path .= '/' . $web;
        }

        return $path;
    }

    public function fpmSocket(Application $application): string
    {
        return '/var/run/php/coresmith-app-' . SafeName::assertSlug($application->slug) . '-fpm.sock';
    }
}
