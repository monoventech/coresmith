<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

use App\Enums\ApplicationType;
use App\Enums\DatabaseType;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Services\Cron\CronUtc;
use App\Services\Deployment\DeploymentPhases;
use App\Services\Deployment\EncoreFrontends;
use App\Services\Deployment\EncoreGateways;
use App\Services\Deployment\EncoreServices;
use App\Services\Deployment\ReleasePaths;
use App\Services\Detection\Blocker;
use App\Services\Runtime\AsdfManager;
use App\Services\Runtime\NativeGoTools;
use App\Services\Runtime\NativeTools;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\ResolvedRuntime;
use App\Services\Runtime\Stack;
use App\Services\SSH\Contracts\SSHTransport;

final readonly class Go implements Language
{
    public const BIN = '.coresmith/bin';

    private const MIGRATE = 'v4.20.1';

    private const GATEWAY_CLASH = 'The folder with encore.gateway.json also has Go code, which would clash with the program Coresmith writes for the gateway. Move encore.gateway.json to a folder with no Go code, or host the gateway in a service.';

    private const GATEWAY_PROGRAM = "package main\n\nimport (\n\t\"log\"\n\n\t\"sdk.encore.dev/v2/gateway\"\n)\n\nfunc main() {\n\tif err := gateway.Serve(); err != nil {\n\t\tlog.Fatal(err)\n\t}\n}\n";

    public function __construct(private AsdfManager $asdf, private JsCommands $js, private GoDetection $detection, private GoChecks $checks) {}

    public function install(Application $application, Stack $stack): array
    {
        $tooling = GoTooling::fromArray($stack->languageTooling);
        $go = $this->go($stack);

        if ($tooling === null || $go === null) {
            return [];
        }

        if (($tooling->encore['generated'] ?? false) === true) {
            $name = (string) ($tooling->encore['service'] ?? 'gateway');
            $minor = implode('.', array_slice(explode('.', (string) ($stack->versions()['go'] ?? '')), 0, 2));
            $module = "module coresmith.gateway/{$name}\n\ngo {$minor}\n\nrequire sdk.encore.dev/v2 " . EncoreGateway::SDK . "\n";
            $code = "find . \\( -name '.?*' -o -name '_*' -o -name testdata \\) -prune -o -type f -name '*.go' ! -path ./main.go -print | while IFS= read -r f; do d=\${f%/*}; while [ \"\$d\" != . ] && [ ! -f \"\$d/go.mod\" ]; do d=\${d%/*}; done; [ \"\$d\" = . ] && echo \"\$f\"; done";
            $guard = "if [ -n \"\$({$code})\" ] || { [ -f main.go ] && [ \"\$(cat main.go)\" != \"\$(printf %s " . escapeshellarg(self::GATEWAY_PROGRAM) . ')" ]; }; then echo ' . escapeshellarg(self::GATEWAY_CLASH) . ' >&2; exit 1; fi';

            return [$guard, 'printf %s ' . escapeshellarg($module) . ' > go.mod', 'printf %s ' . escapeshellarg(self::GATEWAY_PROGRAM) . ' > main.go', "GOWORK=off {$go} mod tidy"];
        }

        return [...($tooling->vendored ? [] : ["case \"\$({$go} env GOWORK)\" in ''|off) {$go} mod download ;; esac"]), ...$this->js->install($stack)];
    }

    public function build(Application $application, Stack $stack): array
    {
        $tooling = GoTooling::fromArray($stack->languageTooling);
        $go = $this->go($stack);

        if ($tooling === null || $go === null) {
            return [];
        }

        $templ = match ($tooling->templ) {
            null => [],
            'tool' => ["{$go} tool templ generate"],
            default => ["{$go} run github.com/a-h/templ/cmd/templ@{$tooling->templ} generate"],
        };

        $tags = ($tooling->encore['gateway'] ?? null) === null ? '' : ' -tags encore_gateway';
        $go = ($tooling->encore['generated'] ?? false) === true ? "GOWORK=off {$go}" : $go;

        $binaries = array_map(
            fn(string $package, string $binary): string => "{$go} build{$tags} -trimpath -o " . self::BIN . "/{$binary} " . escapeshellarg($package === '.' ? '.' : './' . $package),
            array_keys($tooling->mains),
            $tooling->mains,
        );

        return [...$this->js->build($application, $stack), ...$templ, ...$binaries];
    }

    public function migrations(Application $application, Stack $stack): array
    {
        $tooling = GoTooling::fromArray($stack->languageTooling);
        $migration = GoFrameworks::migration((string) $application->framework);

        if ($migration !== '') {
            $binary = $tooling?->webBinary();

            return $binary === null ? [] : [self::BIN . '/' . escapeshellarg($binary) . ' ' . $migration];
        }

        $go = $this->go($stack);
        $encore = $tooling?->encore;

        if ($encore !== null && $encore['postgres'] !== null && $encore['migrations'] !== null) {
            return $go === null || !$application->databases()->where('type', DatabaseType::Postgresql->value)->exists() ? [] : ["{$go} run -tags pgx5 github.com/golang-migrate/migrate/v4/cmd/migrate@" . self::MIGRATE . ' -path ' . escapeshellarg($encore['migrations']) . " -database 'pgx5:///' up"];
        }

        $environment = (string) $application->env_variables;

        if ($tooling?->goose === null || $go === null || preg_match('/^GOOSE_DBSTRING=\S/m', $environment) !== 1 || preg_match('/^GOOSE_DRIVER=\S/m', $environment) !== 1) {
            return [];
        }

        return ["{$go} run github.com/pressly/goose/v3/cmd/goose@{$tooling->goose} -dir \"\${GOOSE_MIGRATION_DIR:-migrations}\" up"];
    }

    public function releaseChecks(Application $application, ReleasePaths $paths, string $release): array
    {
        $binary = $this->saved($application)?->webBinary();

        return $binary === null ? [] : [self::BIN . "/{$binary}" => 'test -x ' . escapeshellarg($paths->appDirectory($release) . '/' . self::BIN . "/{$binary}")];
    }

    public function webCommand(Application $application): ?string
    {
        $tooling = $this->saved($application);
        $binary = $tooling?->webBinary();

        if ($tooling === null || $binary === null) {
            return null;
        }

        $paths = new ReleasePaths($application);

        return $paths->appDirectory($paths->current()) . '/' . self::BIN . "/{$binary}" . ($tooling->flag === null ? '' : ' ' . $tooling->flag);
    }

    public function usesFpm(): bool
    {
        return false;
    }

    public function stepSeconds(): int
    {
        return SSHTransport::COMMAND_SECONDS;
    }

    public function route(Application $application): Route
    {
        return match (true) {
            $this->saved($application)?->grpc === true => Route::ReverseProxyHttp2,
            $application->framework === GoFrameworks::ENCORE => Route::ReverseProxyWithGrpc,
            default => Route::ReverseProxy,
        };
    }

    public function storageSeed(Application $application): StorageSeed
    {
        return $application->framework === GoFrameworks::LARAVEL ? StorageSeed::FromRelease : StorageSeed::None;
    }

    public function initialEnvironment(?string $framework): array
    {
        return $framework === GoFrameworks::LARAVEL ? ['APP_KEY' => 'base64:' . base64_encode(random_bytes(32))] : [];
    }

    public function processEnvironment(Application $application): array
    {
        return GoFrameworks::environment((string) $application->framework);
    }

    public function listenEnvironment(Application $application): array
    {
        $port = (string) $application->base_port;
        $values = ['host' => '127.0.0.1', 'port' => $port, 'address' => "127.0.0.1:{$port}"];
        $listen = [...($this->saved($application)?->listen ?? []), ...GoFrameworks::listen((string) $application->framework)];

        return [
            'PORT' => $port,
            'HOST' => '127.0.0.1',
            ...array_map(fn(string $kind): string => $values[$kind] ?? $port, $listen),
            ...(($this->saved($application)?->encore['gateway'] ?? null) === null ? [] : ['ENCORE_GATEWAY_LISTEN' => "tcp:127.0.0.1:{$port}"]),
        ];
    }

    public function detect(RepositoryFacts $facts): ?array
    {
        return $this->detection->detect($facts);
    }

    public function checks(Application $choice, string $framework, RepositoryFacts $facts, ?string $arch): array
    {
        $main = $choice->main_package;

        $blockers = $this->checks->checks(is_string($main) && $main !== '' ? $main : null, $framework, $facts);

        if ($blockers !== [] || !$choice->exists || $framework !== GoFrameworks::ENCORE || (GoModule::from($facts)?->requires('sdk.encore.dev/v2') === null && !EncoreGateway::from($facts)->codeless())) {
            return $blockers;
        }

        $resources = GoSource::from($facts)->encoreResources();

        foreach (self::encoreCalls($resources, $facts) as $name) {
            $blocker = $this->call($choice, $name);

            if ($blocker !== null) {
                return [$blocker];
            }
        }

        $gateways = app(EncoreGateways::class);

        foreach ($resources['gateways'] as $name) {
            $blocker = $gateways->lookup($choice, $name);

            if ($blocker !== null) {
                return [$blocker];
            }
        }

        $clash = EncoreWorkers::clash($choice, $facts);

        if ($clash !== null) {
            return [$clash];
        }

        foreach (GoSource::from($facts)->encoreFrontends() as $frontend) {
            $blocker = app(EncoreFrontends::class)->lookup($choice, $frontend);

            if ($blocker !== null) {
                return [$blocker];
            }
        }

        $file = EncoreGateway::from($facts);
        $name = $file->name() ?? EncoreServices::name($choice);
        $gateway = $file->gateway();
        $blocker = $gateway === null ? null : $gateways->problem($choice, $gateway['routes'], $name);
        $blocker ??= $name === null ? null : $gateways->clashes($choice, $file->expose(), $name);
        $elsewhere = $choice->activeMove === null ? $this->topicElsewhere($choice, GoSource::from($facts)->encorePubSub()['topics']) : null;
        $blocker ??= $elsewhere === null ? null : new Blocker('framework', "{$elsewhere[0]->name} also uses the topic {$elsewhere[1]} and runs on {$elsewhere[0]->server->name}. Each server keeps its own topics, so messages between the two would never arrive.", "Run both on one server: move {$elsewhere[0]->name} to {$choice->server->name}, or move this app to {$elsewhere[0]->server->name}.");

        return $blocker === null ? [] : [$blocker];
    }

    /**
     * @param  list<string>  $topics
     * @return array{Application, string}|null
     */
    private function topicElsewhere(Application $choice, array $topics): ?array
    {
        if ($topics === []) {
            return null;
        }

        $scope = EncoreServices::scope($choice);

        foreach (app(EncoreServices::class)->siblings($choice) as $other) {
            $shared = array_values(array_intersect($topics, GoTooling::fromArray(((array) $other->stack)['language_tooling'] ?? null)?->encore['pubsub']['topics'] ?? []));

            if ($shared !== [] && $other->current_release !== null && $other->server_id !== $choice->server_id && EncoreServices::scope($other) === $scope) {
                return [$other, $shared[0]];
            }
        }

        return null;
    }

    /**
     * @param  array{calls: list<string>}  $resources
     * @return list<string>
     */
    private static function encoreCalls(array $resources, RepositoryFacts $facts): array
    {
        $clients = array_filter((array) ($facts->json('encore.service.json')['clients'] ?? []), fn(mixed $name): bool => is_string($name) && preg_match(GoTooling::ENCORE_NAME, $name) === 1);

        return array_values(array_unique([...$resources['calls'], ...$clients]));
    }

    private function call(Application $caller, string $name): ?Blocker
    {
        $services = app(EncoreServices::class);
        $target = $services->target($caller, $name);
        $tied = $services->tied($caller, $name);

        return match (true) {
            $target === null => new Blocker('framework', "This service calls {$name}, and no app on this team is the {$name} service from this repository.", "Add {$name} as an app from this repository, with Folder set to its folder, then deploy again."),
            $tied !== [] => new Blocker('framework', "This service calls {$name}, and more than one app on this team is that service from " . ($caller->repository_branch === null ? 'this repository' : "this repository's {$caller->repository_branch} branch") . ': ' . collect($tied)->map->name->join(', ', ' and ') . '.', 'Remove one, or run it from another branch.'),
            $services->url($caller, $target) === null => new Blocker('framework', "This service calls {$name}, which runs on another server and has no domain, so this service can't reach it.", "Give {$target->name} a domain, or move it to the same server as this service."),
            default => null,
        };
    }

    public function versionDoubt(RepositoryFacts $facts, ?ResolvedRuntime $runtime): ?string
    {
        return null;
    }

    public function cronExample(Application $application): string
    {
        $tooling = $this->saved($application);
        $others = array_values(array_diff_key($tooling?->mains ?? [], [(string) $tooling?->web => true]));

        return $others[0] ?? 'go run ./cmd/cleanup';
    }

    public function tooling(Application $application, RepositoryFacts $facts): array
    {
        $codeless = EncoreGateway::from($facts);

        if ($codeless->codeless()) {
            $name = $codeless->name() ?? 'gateway';

            return (new GoTooling(['.' => $name], '.', false, null, [], null, false, null, GoTooling::encore(['service' => $codeless->name(), 'gateway' => $codeless->gateway(), 'generated' => true])))->toArray();
        }

        $module = GoModule::from($facts);
        $source = GoSource::from($facts);
        $chosen = is_string($application->main_package) && preg_match(GoTooling::PACKAGE, $application->main_package) === 1 && !str_contains($application->main_package, '..') ? $application->main_package : null;
        $mains = $source->mains();

        if ($chosen !== null && !in_array($chosen, $mains, true)) {
            $mains[] = $chosen;
        }

        $web = $chosen ?? $this->detection->web($source, $mains, $facts)[0];
        $templ = $module?->hasTool('github.com/a-h/templ/cmd/templ') === true ? 'tool' : $module?->requires('github.com/a-h/templ');

        return (new GoTooling(
            GoTooling::binaries($mains, $module?->name() ?? 'app'),
            $web,
            $facts->exists('vendor/modules.txt'),
            $templ,
            $source->variables(),
            $web === null ? null : $source->flag($web),
            $web !== null && $source->grpcOnly($web),
            $module?->requires('github.com/pressly/goose'),
            $module?->requires('sdk.encore.dev/v2') === null ? null : $this->encore($source, $facts),
        ))->toArray();
    }

    public function pathDirectories(string $appDirectory): array
    {
        return [$appDirectory . '/' . self::BIN];
    }

    public function nativeTools(): ?NativeTools
    {
        return app(NativeGoTools::class);
    }

    public function frameworkLabel(string $framework): ?string
    {
        return GoFrameworks::label($framework);
    }

    public function explain(string $phase, string $output, Stack $stack): ?string
    {
        if ($phase === DeploymentPhases::DEPENDENCIES && str_contains($output, self::GATEWAY_CLASH)) {
            return self::GATEWAY_CLASH;
        }

        if ($phase === DeploymentPhases::BUILD && preg_match('~^\.?/?[\w./-]+\.go:\d+:\d+: .*?([\w.-]+(?:/[\w.-]+)*/encore_gen/[\w./-]+?)(?:[\s;(]|$)~m', $output, $generated) === 1) {
            return "The Go build couldn't find {$generated[1]}, which Encore generates. Run encore gen clients in the service's folder and commit encore_gen, taking it out of .gitignore if it's listed there, then deploy again.";
        }

        if ($phase === DeploymentPhases::BUILD && preg_match('/^\.?\/?([\w.\/-]+\.go):(\d+):\d+: (.+)$/m', $output, $error) === 1) {
            return "The Go build stopped at {$error[1]} line {$error[2]}: {$error[3]}. Fix it, then deploy again.";
        }

        if ($phase === DeploymentPhases::BUILD && preg_match('/fatal error: ([\w.\/-]+\.h): No such file or directory/', $output, $header) === 1) {
            return "The build needs the C header {$header[1]}, which isn't on the server. Install the library's development package on the server, then deploy again.";
        }

        if ($phase === DeploymentPhases::DEPENDENCIES && preg_match('/^go: ([\w.\/-]+)@[\w.+-]+: /m', $output, $module) === 1 && preg_match('/terminal prompts disabled|could not read Username|Repository not found|410 Gone|404 Not Found/', $output) === 1) {
            return "Go couldn't download {$module[1]}, which looks private. Commit the app's dependencies with go mod vendor, so the deploy needs no access to them, then deploy again.";
        }

        return null;
    }

    public function deployNotes(Application $application, RepositoryFacts $facts): array
    {
        $missing = ProxyTrust::missing(ApplicationType::Go, $application->framework, $facts);
        $notes = $missing === null ? [] : ["laravel go: {$missing['file']} trusts no proxy, so the app sees every visitor as 127.0.0.1 and builds http:// links. Add {$missing['line']} to its Middleware option, then deploy."];

        return [...$notes, ...$this->encoreNotes($application, $facts)];
    }

    /**
     * @return array{postgres: ?string, migrations: ?string, redis: ?string, secrets: list<string>, cron: list<array{id: string, path: string, schedule: string, every?: int}>, service: ?string, calls: list<string>, gateway: array{routes: list<array{service: string, path: string, service_path?: string}>, settings: array<string, mixed>, auto: array{allow_headers: bool, expose_headers: bool}}|null, expose: list<array{gateway: string, path: string, service_path?: string}>, gateways: list<string>, headers: list<array{path: string, request: list<string>, response: list<string>}>, buckets: list<string>, pubsub: array{topics: list<string>, subscriptions: list<array{topic: string, name: string}>}, frontends: list<string>, workers: list<array{name: string, binary: string, args: list<string>, stop: ?int}>}|null
     */
    private function encore(GoSource $source, RepositoryFacts $facts): ?array
    {
        $resources = $source->encoreResources();

        $cron = array_map(function (array $job): array {
            $every = GoSource::encoreEvery($job['every'], $job['schedule']);

            return ['id' => $job['id'], 'path' => $job['path'], 'schedule' => $every === null ? GoSource::encoreSchedule($job['every'], $job['schedule']) : CronUtc::covering($every), ...($every === null ? [] : ['every' => $every])];
        }, $resources['cron']);

        $file = EncoreGateway::from($facts);
        $pubsub = $source->encorePubSub();

        return GoTooling::encore(['postgres' => $resources['postgres'][0] ?? null, 'migrations' => $resources['migrations'], 'redis' => $resources['redis'][0] ?? null, 'secrets' => $resources['secrets'], 'cron' => $cron, 'service' => $facts->json('encore.service.json')['name'] ?? null, 'calls' => self::encoreCalls($resources, $facts), 'gateway' => $file->gateway(), 'expose' => $file->expose(), 'gateways' => $resources['gateways'], 'headers' => OpenApiHeaders::service($facts)['headers'], 'buckets' => $resources['buckets'], 'pubsub' => ['topics' => $pubsub['topics'], 'subscriptions' => $pubsub['subscriptions']], 'frontends' => $source->encoreFrontends(), 'workers' => EncoreWorkers::tooling($facts, GoTooling::binaries($source->mains(), GoModule::from($facts)?->name() ?? 'app'))]);
    }

    /**
     * @return list<string>
     */
    private function encoreNotes(Application $application, RepositoryFacts $facts): array
    {
        if ($application->framework !== GoFrameworks::ENCORE || (GoModule::from($facts)?->requires('sdk.encore.dev/v2') === null && !EncoreGateway::from($facts)->codeless())) {
            return [];
        }

        $resources = GoSource::from($facts)->encoreResources();
        $connected = $application->databases()->get()->map(fn(ManagedDatabase $database): ?DatabaseType => $database->type)->all();
        $notes = [];

        foreach (['postgres' => [DatabaseType::Postgresql, 'Postgres', 'PostgreSQL'], 'redis' => [DatabaseType::Redis, 'Redis', 'Redis']] as $kind => [$type, $declared, $engine]) {
            $name = $resources[$kind][0] ?? null;

            if ($name !== null && !in_array($type, $connected, true)) {
                $notes[] = "encore: the service declares the {$declared} database {$name}, and no {$engine} database is connected to the app, so the service can't reach it. Connect one on the app's page, then deploy again.";
            }
        }

        $buckets = array_values(array_unique($resources['buckets']));

        if ($buckets !== [] && $application->exists && !$application->bucket()->exists()) {
            $names = collect($buckets)->join(', ', ' and ');
            $notes[] = count($buckets) === 1
                ? "encore: the service declares the bucket {$names}, and no object storage is connected to the app, so the service can't reach it. Connect a bucket on the app's page, then deploy again."
                : "encore: the service declares the buckets {$names}, and no object storage is connected to the app, so the service can't reach them. Connect a bucket on the app's page, then deploy again.";
        }

        $specs = OpenApiHeaders::service($facts);

        foreach ($specs['unreadable'] as $spec) {
            $notes[] = "encore: Coresmith couldn't read {$spec} as an OpenAPI 3 document, so gateways won't allow the headers it declares. Check that the file is there, in YAML or JSON and under 256 KB, or list its headers in the gateway's allow_headers and expose_headers.";
        }

        foreach ($specs['refused'] as $spec) {
            $notes[] = "encore: Coresmith reads an OpenAPI spec only from a .yaml, .yml or .json file inside the service's folder, with letters, digits, dots, dashes, underscores and slashes in its path, so it skipped {$spec}. Rename or move it, or list its headers in the gateway's allow_headers and expose_headers.";
        }

        $elsewhere = $application->exists && $application->activeMove !== null ? $this->topicElsewhere($application, GoSource::from($facts)->encorePubSub()['topics']) : null;

        if ($elsewhere !== null) {
            $notes[] = "encore: {$elsewhere[0]->name} also uses the topic {$elsewhere[1]} and runs on {$elsewhere[0]->server->name}. Until both run on one server, messages between the two are lost.";
        }

        if (($facts->json('encore.service.json')['type'] ?? null) === 'encore-api') {
            $notes[] = "encore: Coresmith doesn't read Expose lists in Go code, so gateways don't route the endpoints they name. If this service has them, list those routes under api.expose in encore.service.json.";
        }

        $file = EncoreGateway::from($facts);
        $gateway = $file->gateway();

        if ($facts->has('encore.gateway.json') && !$file->codeless()) {
            $stray = $facts->json('encore.gateway.json')['name'] ?? null;
            $label = is_string($stray) && preg_match(GoTooling::ENCORE_NAME, $stray) === 1 ? "the gateway {$stray}" : 'the gateway';
            $service = $file->name() ?? EncoreServices::name($application);
            $notes[] = "encore: {$label} in encore.gateway.json doesn't run, because Coresmith deploys this folder as the " . ($service === null ? 'service' : "{$service} service") . '. Move encore.gateway.json to a folder of its own, then add that folder as an app.';
        }

        if ($gateway !== null && $application->exists) {
            $name = $file->name() ?? EncoreServices::name($application);
            $routes = app(EncoreGateways::class)->routes($application, $gateway['routes'], $name);
            $notes[] = $routes === []
                ? "encore: the gateway {$name} has no routes yet, so it answers every request with 404. Expose paths on it in " . ($file->codeless() ? 'encore.gateway.json' : 'its gateway section') . " or in its services' encore.service.json."
                : "encore: the gateway {$name} routes " . collect($routes)->map(fn(array $route): string => "{$route['path']} to {$route['service']}")->join(', ', ' and ') . '.';
        }

        if (!$application->exists) {
            return $notes;
        }

        $domain = $application->openableDomain();
        $kind = $gateway === null ? 'service' : 'gateway';
        $notes[] = "encore: other apps on this server can't open port {$application->base_port}" . ($domain === null ? ", and this {$kind} has no domain. Give it one to reach it from other apps, or test it on the server with sudo." : ". Reach this {$kind} at {$domain}, or test it on the server with sudo.");

        if (GoSource::from($facts)->encoreImportOf('reqctx') === null) {
            return $notes;
        }

        $services = app(EncoreServices::class);
        $targets = [...self::encoreCalls($resources, $facts), ...array_column($gateway === null ? [] : app(EncoreGateways::class)->routes($application, $gateway['routes'], $file->name() ?? EncoreServices::name($application)), 'service')];
        $elsewhere = collect(array_values(array_unique($targets)))->filter(fn(string $target): bool => ($found = $services->target($application, $target)) !== null && $found->server_id !== $application->server_id)->values();

        if ($elsewhere->isNotEmpty()) {
            $notes[] = "encore: Request Context doesn't reach " . $elsewhere->join(', ', ' and ') . ($elsewhere->count() === 1 ? ', which runs on another server.' : ', which run on other servers.');
        }

        return $notes;
    }

    private function go(Stack $stack): ?string
    {
        $version = $stack->versions()['go'] ?? null;

        return $version === null ? null : 'GOTOOLCHAIN=local ' . $this->asdf->binaryPath('go', $version);
    }

    private function saved(Application $application): ?GoTooling
    {
        $data = ((array) $application->stack)['language_tooling'] ?? null;

        return GoTooling::fromArray(is_array($data) ? $data : null);
    }
}
