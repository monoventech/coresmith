<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Runtime;

use App\Models\Application;
use App\Services\Deployment\AppShell;
use App\Services\Deployment\StartingEnvironment;
use App\Services\Detection\LaravelSchedule;
use App\Services\SSH\SSHConnection;
use App\Stacks\JsPresets\ServerPreset;
use App\Stacks\OpenApiHeaders;

final class RepositoryProbe
{
    public const DIRECTORY_VARIABLE = 'CORESMITH_PROBE_DIR';

    public const FILES = [
        '.tool-versions', 'composer.json', 'package.json', '.nvmrc', '.node-version', '.ruby-version', 'Gemfile', 'Gemfile.lock', '.dvmrc', 'deno.json', 'deno.jsonc',
        'svelte.config.js', 'svelte.config.ts', 'next.config.js', 'next.config.mjs', 'next.config.ts', 'nuxt.config.ts', 'nuxt.config.js',
        'astro.config.mjs', 'astro.config.ts', 'astro.config.js', 'vite.config.ts', 'vite.config.js', 'vite.config.mts', 'vite.config.mjs', 'vue.config.js', 'pnpm-workspace.yaml', 'angular.json',
        '.python-version', 'runtime.txt', 'pyproject.toml', 'requirements.txt', 'Pipfile', 'Procfile', 'manage.py',
        'app.py', 'main.py', 'wsgi.py', 'asgi.py', 'server.py', 'application.py', 'run.py', 'api.py', 'tasks.py', 'worker.py', 'celery_app.py',
        'go.mod', 'go.work', 'conf/app.conf', 'bootstrap/app.go', 'config/database.yml', 'encore.service.json', 'encore.gateway.json', 'encore.frontend.json',
        'Cargo.toml', 'Cargo.lock', 'rust-toolchain.toml', 'rust-toolchain', 'Rocket.toml', 'Trunk.toml', 'src/app.rs', 'config/production.yaml',
        '.java-version', '.sdkmanrc', 'system.properties', 'pom.xml', 'build.gradle', 'build.gradle.kts', 'settings.gradle', 'settings.gradle.kts', 'gradle/libs.versions.toml', '.yo-rc.json',
        '.npmrc', '.yarnrc.yml', 'bunfig.toml', '.gitmodules',
        ...ServerPreset::ENTRIES,
        ...StartingEnvironment::EXAMPLES,
        ...LaravelSchedule::FILES,
    ];

    public const GLOBS = ['*/settings.py', '*/settings/*.py', '*/wsgi.py', '*/asgi.py', '*/main.py', '*/app.py', '*/__init__.py', '*/api.py', '*/server.py', '*/celery.py', 'requirements/*.txt', 'etc/*.yaml', 'etc/*.yml', '*/pom.xml', '*/build.gradle', '*/build.gradle.kts', '*/Cargo.toml', '*/*/Cargo.toml'];

    public const GO_GLOBS = ['*.go', '*/*.go', '*/*/*.go'];

    public const GO_PATTERN = '^package |^//go:build |^import "C"|^[[:space:]]*"C"$|ListenAndServe|Getenv\\(|LookupEnv\\(|flag\\.|Flags\\(\\)|\\.Run\\(|\\.Start\\(|\\.Listen\\(|\\.Serve\\(|env:"|envconfig:"|AutomaticEnv|BindEnv|grpc\\.NewServer|WithHostPorts|Addr:';

    public const ENCORE_PATTERN = 'sdk\\.encore\\.dev/v2/|NewDatabase\\(|NewBucket\\(|NewTopic\\[|NewOrderedTopic\\[|\\.Named\\[|\\.NamedOrdered\\[|NewSubscription[\\[(]|SubscriptionConfig\\[|^[[:space:]]*[A-Za-z_][A-Za-z0-9_.]*(\\(\\))?,[[:space:]]*"[a-z0-9-]*"|(Filter|Worker|MaxAttempts|MaxConcurrency|AckDeadline|MessageRetention|MinBackoff|MaxBackoff|ExactlyOnce)[[:space:]]*:|^[[:space:]]*\\)[[:space:]]*$|\\.Named\\(|\\.New\\[|Migrations:|NewJob\\(|Path:|Every:|Schedule:|NewServiceClient\\(|\\.Service\\(|\\.Gateway\\(|\\.Frontend\\(|/encore_gen/|^\\}\\)|^[[:space:]]*/\\*|\\*/';

    public const GO_LINES_PER_FILE = 60;

    public const ENCORE_LINES_PER_FILE = 120;

    public const ENCORE_FILES = 100;

    public const RUST_GLOBS = ['src/main.rs', 'src/bin/*.rs', 'src/bin/*/main.rs', '*/src/main.rs', '*/src/bin/*.rs', '*/*/src/main.rs', '*/*/src/bin/*.rs'];

    public const RUST_PATTERN = 'TcpListener|HttpServer::new|\\.bind\\(|\\.listen\\(|warp::serve|axum::serve|Server::|SocketAddr|"[^"]*:[0-9]{2,5}"|env::var|dotenvy?::var|#\\[(arg|clap|structopt)\\(|^[[:space:]]*(pub[[:space:]]+)?[a-z_]*(port|addr|address|listen|bind)[a-z_]*[[:space:]]*:|#\\[(launch|rocket::main|shuttle_runtime::main|tokio::main)\\]|laravel::|loco_rs::|leptos_axum|leptos_actix|dioxus::|tonic::|fn main';

    public const RUST_LINES_PER_FILE = 60;

    public const LOCKFILES = ['bun.lock', 'bun.lockb', 'package-lock.json', 'pnpm-lock.yaml', 'yarn.lock', 'deno.lock'];

    public const MARKERS = [
        'artisan', 'bin/rails', 'bin/console', 'config.ru', 'Rakefile', 'index.php', 'public/index.php', 'web/index.php',
        'index.html', 'public/index.html', 'main.ts', 'config/master.key', 'config/database.yml', 'symfony.lock', 'config/bundles.php', 'server.js', 'ace.js',
        'uv.lock', 'poetry.lock', 'Pipfile.lock', 'alembic.ini', 'vendor/modules.txt', 'mvnw', 'gradlew', 'config.yml', 'encore.app.json', 'go.sum',
    ];

    public const ENV_SECRETS = ['APP_KEY', 'APP_SECRET', 'SECRET_KEY_BASE', 'RAILS_MASTER_KEY', 'SECRET_KEY'];

    public const MAX_BYTES = 262144;

    public const COMPOSER_LOCK = 'composer.lock';

    public const COMPOSER_LOCK_MAX_BYTES = 8388608;

    private const SCRIPT = <<<'BASH'
    cd "$CORESMITH_PROBE_DIR" 2>/dev/null || exit 0
    for f in {files}; do
      if [ -f "$f" ] && [ ! -L "$f" ]; then printf '@@file %s ' "$f"; head -c {bytes} "$f" | base64 | tr -d '\n'; printf '\n'; fi
    done
    for f in {globs}; do
      if [ -f "$f" ] && [ ! -L "$f" ]; then printf '@@file %s ' "$f"; head -c {bytes} "$f" | base64 | tr -d '\n'; printf '\n'; fi
    done
    if [ -f encore.service.json ] && [ ! -L encore.service.json ]; then
      grep -o '"spec"[[:space:]]*:[[:space:]]*"[^"]*"' encore.service.json | sed -e 's/^"spec"[[:space:]]*:[[:space:]]*"//' -e 's/"$//' -e 's#\\/#/#g' | head -n {specs} | while IFS= read -r f; do
        f=${f#./}
        case "$f" in ''|/*|-*|*..*) continue ;; *.[Yy][Aa][Mm][Ll]|*.[Yy][Mm][Ll]|*.[Jj][Ss][Oo][Nn]) ;; *) continue ;; esac
        if [ -f "$f" ] && [ ! -L "$f" ]; then printf '@@file %s ' "$f"; head -c {bytes} "$f" | base64 | tr -d '\n'; printf '\n'; fi
      done
    fi
    for f in {lockfiles}; do
      if [ -f "$f" ]; then printf '@@lock %s\n' "$f"; fi
    done
    for f in {markers}; do
      if [ -f "$f" ] && [ ! -L "$f" ]; then printf '@@has %s\n' "$f"; fi
    done
    if [ -f .env ] && [ ! -L .env ]; then
      for k in {secrets}; do
        if grep -Eq "^[[:space:]]*(export[[:space:]]+)?${k}=[\"']?[^\"'[:space:]#]" .env; then printf '@@envkey %s\n' "$k"; fi
      done
    fi
    if [ -f composer.lock ] && [ ! -L composer.lock ]; then
      printf '@@file composer.lock '; head -c {lockbytes} composer.lock | base64 | tr -d '\n'; printf '\n'
      grep -A1 -E '"name": "(laravel/framework|symfony/framework-bundle)",' composer.lock | awk -F'"' '/"name"/ {n=$4} /"version"/ {print "@@locked " n " " $4}'
    fi
    if [ -f Gemfile.lock ] && [ ! -L Gemfile.lock ]; then
      sed -n 's/^    rails (\([^)]*\))$/@@locked rails \1/p' Gemfile.lock | head -n 1
      sed -n 's/^    sidekiq (\([^)]*\))$/@@locked sidekiq \1/p' Gemfile.lock | head -n 1
      sed -n 's/^    solid_queue (\([^)]*\))$/@@locked solid_queue \1/p' Gemfile.lock | head -n 1
    fi
    if [ -f go.mod ] && [ ! -L go.mod ]; then
      encore=""
      if [ -f encore.service.json ] && [ ! -L encore.service.json ]; then
        encore=$(grep -rlF --include='*.go' --exclude-dir=.git --exclude-dir=vendor --exclude-dir=node_modules --exclude-dir=testdata 'sdk.encore.dev/v2' . 2>/dev/null | sed 's|^\./||' | head -n {encorefiles})
      fi
      for f in $(printf '%s\n' {goglobs} $encore | awk '!seen[$0]++'); do
        case "/$f" in */vendor/*|*/testdata/*|*/examples/*|*/example/*|*/_examples/*|*/.*|*_test.go) continue ;; esac
        if [ -f "$f" ] && [ ! -L "$f" ]; then
          printf '@@gofile %s\n' "$f"
          if grep -qF 'sdk.encore.dev/v2' "$f"; then pattern={encorepattern}; lines={encorelines}; else pattern={gopattern}; lines={golines}; fi
          grep -nE "$pattern" "$f" 2>/dev/null | head -n "$lines" | while IFS= read -r line; do printf '@@goline %s %s\n' "$f" "$(printf '%s' "$line" | base64 | tr -d '\n')"; done
        fi
      done
    fi
    if [ -f Cargo.toml ] && [ ! -L Cargo.toml ]; then
      for f in {rustglobs}; do
        case "/$f" in */target/*|*/examples/*|*/tests/*|*/benches/*|*/.*) continue ;; esac
        if [ -f "$f" ] && [ ! -L "$f" ]; then
          printf '@@rsfile %s\n' "$f"
          grep -nE {rustpattern} "$f" 2>/dev/null | head -n {rustlines} | while IFS= read -r line; do printf '@@rsline %s %s\n' "$f" "$(printf '%s' "$line" | base64 | tr -d '\n')"; done
        fi
      done
    fi
    printf '@@done\n'
    exit 0
    BASH;

    public function read(SSHConnection $connection, string $directory, ?Application $as = null, string $folder = ''): RepositoryFacts
    {
        $command = 'echo ' . escapeshellarg(base64_encode($this->script())) . ' | base64 -d | '
            . self::DIRECTORY_VARIABLE . '=' . escapeshellarg($directory) . ' bash -s';

        if ($as === null) {
            return $this->parse($connection->execute($command)->output, $folder);
        }

        return $this->parse($connection->execute(app(AppShell::class)->run($as, $command, $directory), sudo: true)->output, $folder);
    }

    public function script(): string
    {
        return strtr(self::SCRIPT, [
            '{files}' => implode(' ', self::FILES),
            '{globs}' => implode(' ', self::GLOBS),
            '{lockfiles}' => implode(' ', self::LOCKFILES),
            '{markers}' => implode(' ', self::MARKERS),
            '{secrets}' => implode(' ', self::ENV_SECRETS),
            '{bytes}' => (string) self::MAX_BYTES,
            '{specs}' => (string) OpenApiHeaders::MAX_SPECS,
            '{lockbytes}' => (string) self::COMPOSER_LOCK_MAX_BYTES,
            '{goglobs}' => implode(' ', self::GO_GLOBS),
            '{gopattern}' => escapeshellarg(self::GO_PATTERN),
            '{golines}' => (string) self::GO_LINES_PER_FILE,
            '{encorepattern}' => escapeshellarg(self::GO_PATTERN . '|' . self::ENCORE_PATTERN),
            '{encorelines}' => (string) self::ENCORE_LINES_PER_FILE,
            '{encorefiles}' => (string) self::ENCORE_FILES,
            '{rustglobs}' => implode(' ', self::RUST_GLOBS),
            '{rustpattern}' => escapeshellarg(self::RUST_PATTERN),
            '{rustlines}' => (string) self::RUST_LINES_PER_FILE,
        ]) . "\n";
    }

    public static function goFile(string $path): bool
    {
        return preg_match('~^(?:[A-Za-z0-9_][A-Za-z0-9_.-]*/){0,8}[A-Za-z0-9_][A-Za-z0-9_.-]*\.go\z~', $path) === 1 && !str_contains($path, '..');
    }

    public static function goPattern(string $content): string
    {
        return str_contains($content, 'sdk.encore.dev/v2') ? self::GO_PATTERN . '|' . self::ENCORE_PATTERN : self::GO_PATTERN;
    }

    public static function rustFile(string $path): bool
    {
        return preg_match('~^(?:[A-Za-z0-9_][A-Za-z0-9_.-]*/){0,4}[A-Za-z0-9_][A-Za-z0-9_.-]*\.rs\z~', $path) === 1 && !str_contains($path, '..');
    }

    public function parse(string $output, string $folder = ''): RepositoryFacts
    {
        $files = [];
        $lockfiles = [];
        $locked = [];
        $markers = [];
        $envKeys = [];
        $goLines = [];
        $rustLines = [];
        $complete = false;

        foreach (preg_split('/\r\n|\n|\r/', $output) ?: [] as $line) {
            if (preg_match('~^@@file (\S+) ([A-Za-z0-9+/=]*)$~', $line, $matches) === 1 && (in_array($matches[1], [...self::FILES, self::COMPOSER_LOCK], true) || self::globbed($matches[1]) || self::spec($matches[1], $files))) {
                $content = base64_decode($matches[2], true);

                if ($content !== false) {
                    $files[$matches[1]] = $content;
                }
            } elseif (preg_match('/^@@lock (\S+)$/', $line, $matches) === 1 && in_array($matches[1], self::LOCKFILES, true)) {
                $lockfiles[] = $matches[1];
            } elseif (preg_match('/^@@locked (\S+) v?(\d[\w.+-]*)$/', $line, $matches) === 1) {
                $locked[$matches[1]] = $matches[2];
            } elseif ($line === '@@done') {
                $complete = true;
            } elseif (preg_match('/^@@has (\S+)$/', $line, $matches) === 1 && in_array($matches[1], self::MARKERS, true)) {
                $markers[] = $matches[1];
            } elseif (preg_match('/^@@envkey (\S+)$/', $line, $matches) === 1 && in_array($matches[1], self::ENV_SECRETS, true)) {
                $envKeys[] = $matches[1];
            } elseif (preg_match('~^@@gofile (\S+)$~', $line, $matches) === 1 && self::goFile($matches[1])) {
                $goLines[$matches[1]] ??= [];
            } elseif (preg_match('~^@@goline (\S+) ([A-Za-z0-9+/=]*)$~', $line, $matches) === 1 && isset($goLines[$matches[1]])) {
                $decoded = base64_decode($matches[2], true);

                if ($decoded !== false && preg_match('/^(\d+):(.*)$/s', $decoded, $parts) === 1) {
                    $goLines[$matches[1]][] = [(int) $parts[1], trim($parts[2])];
                }
            } elseif (preg_match('~^@@rsfile (\S+)$~', $line, $matches) === 1 && self::rustFile($matches[1])) {
                $rustLines[$matches[1]] ??= [];
            } elseif (preg_match('~^@@rsline (\S+) ([A-Za-z0-9+/=]*)$~', $line, $matches) === 1 && isset($rustLines[$matches[1]])) {
                $decoded = base64_decode($matches[2], true);

                if ($decoded !== false && preg_match('/^(\d+):(.*)$/s', $decoded, $parts) === 1) {
                    $rustLines[$matches[1]][] = [(int) $parts[1], trim($parts[2])];
                }
            }
        }

        return new RepositoryFacts($files, array_values(array_unique($lockfiles)), $locked, array_values(array_unique($markers)), array_values(array_unique($envKeys)), $complete, $folder, $goLines, $rustLines);
    }

    /**
     * @param  array<string, string>  $files
     */
    private static function spec(string $path, array $files): bool
    {
        return in_array($path, OpenApiHeaders::specs(RepositoryFacts::decode($files['encore.service.json'] ?? '')), true);
    }

    public static function globbed(string $path): bool
    {
        foreach (self::GLOBS as $pattern) {
            if (fnmatch($pattern, $path, FNM_PATHNAME)) {
                return true;
            }
        }

        return false;
    }
}
