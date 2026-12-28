<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Services\Deployment\DeploymentPhases;
use App\Services\Detection\Blocker;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\RepositoryProbe;
use App\Services\Runtime\Stack;
use App\Stacks\GoTooling;

function goFacts(array $files, array $markers = []): RepositoryFacts
{
    $plain = [];
    $goLines = [];

    foreach ($files as $path => $content) {
        if (!str_ends_with($path, '.go')) {
            $plain[$path] = $content;

            continue;
        }

        $goLines[$path] = [];

        foreach (preg_split('/\r\n|\n|\r/', $content) ?: [] as $index => $line) {
            if (preg_match('~' . RepositoryProbe::goPattern($content) . '~', $line) === 1) {
                $goLines[$path][] = [$index + 1, trim($line)];
            }
        }
    }

    return new RepositoryFacts($plain, markers: $markers, complete: true, goLines: $goLines);
}

function goMod(array $requires = [], string $extra = ''): string
{
    $lines = implode("\n", array_map(fn(string $module, string $version): string => "\t{$module} {$version}", array_keys($requires), $requires));

    return "module github.com/acme/shop\n\ngo 1.26\n" . ($requires === [] ? '' : "\nrequire (\n{$lines}\n)\n") . $extra;
}

function goMain(string $body): string
{
    return "package main\n\nimport (\n\t\"net/http\"\n\t\"os\"\n)\n\nfunc main() {\n{$body}\n}\n";
}

function goDetect(RepositoryFacts $facts): ?array
{
    return ApplicationType::Go->language()->detect($facts);
}

function goToolingFor(RepositoryFacts $facts, ?string $main = null, string $framework = 'net-http'): array
{
    return ApplicationType::Go->language()->tooling(new Application(['type' => ApplicationType::Go, 'framework' => $framework, 'main_package' => $main]), $facts);
}

function goBlockers(RepositoryFacts $facts, ?string $main = null, string $framework = 'net-http'): array
{
    return array_map(fn(Blocker $blocker): array => $blocker->toArray(), ApplicationType::Go->language()->checks(new Application(['type' => ApplicationType::Go, 'framework' => $framework, 'main_package' => $main]), $framework, $facts, 'x86_64'));
}

test('a plain net/http app at the module root that reads PORT is ready, and builds one binary named after the module', function () {
    $facts = goFacts(['go.mod' => goMod(), 'main.go' => goMain("\thttp.ListenAndServe(\":\"+os.Getenv(\"PORT\"), nil)")]);

    expect(goDetect($facts))->toBe([
        'type' => 'go', 'framework' => 'net-http', 'js_runtime' => null, 'web' => null,
        'sources' => ['type' => 'From go.mod', 'framework' => 'no web framework in go.mod', 'main_package' => 'the only package main'],
        'unsettled' => [], 'fields' => ['main_package' => '.'], 'options' => ['main_package' => ['.']],
    ])
        ->and(goToolingFor($facts))->toBe(['mains' => ['.' => 'shop'], 'web' => '.', 'vendored' => false, 'templ' => null, 'listen' => [], 'flag' => null, 'grpc' => false, 'goose' => null, 'encore' => null])
        ->and(goBlockers($facts))->toBe([]);
});

test('the framework comes from go.mod, whatever major version it is on', function (array $requires, string $framework, string $evidence) {
    $detected = goDetect(goFacts(['go.mod' => goMod($requires), 'main.go' => goMain("\tr.Run()")]));

    expect($detected['framework'])->toBe($framework)
        ->and($detected['sources']['framework'])->toBe($evidence);
})->with([
    'Gin' => [['github.com/gin-gonic/gin' => 'v1.10.0'], 'gin', 'github.com/gin-gonic/gin in go.mod'],
    'Echo v4' => [['github.com/labstack/echo/v4' => 'v4.13.3'], 'echo', 'github.com/labstack/echo in go.mod'],
    'Fiber v2' => [['github.com/gofiber/fiber/v2' => 'v2.52.6'], 'fiber', 'github.com/gofiber/fiber in go.mod'],
    'Chi v5' => [['github.com/go-chi/chi/v5' => 'v5.2.1'], 'chi', 'github.com/go-chi/chi in go.mod'],
    'Beego v2' => [['github.com/beego/beego/v2' => 'v2.3.4'], 'beego', 'github.com/beego/beego in go.mod'],
    'Laravel Go' => [['go.laravel.com' => 'v0.1.0'], 'laravel-go', 'go.laravel.com in go.mod'],
    'Laravel Go beside Gin' => [['github.com/gin-gonic/gin' => 'v1.10.0', 'go.laravel.com' => 'v0.1.0'], 'laravel-go', 'go.laravel.com in go.mod'],
    'Encore v2 beside Chi' => [['github.com/go-chi/chi/v5' => 'v5.2.1', 'sdk.encore.dev/v2' => 'v2.0.6'], 'encore', 'sdk.encore.dev/v2 in go.mod'],
    'a gRPC client only' => [['google.golang.org/grpc' => 'v1.70.0'], 'net-http', 'no web framework in go.mod'],
]);

test("Laravel Go's skeleton is read past its one-line require and ignore directive, and runs the module root as app", function () {
    $facts = goFacts([
        'go.mod' => "module app\n\ngo 1.27\n\nignore ./node_modules\n\nrequire go.laravel.com v0.1.0\n\nrequire (\n\tgithub.com/grpc-ecosystem/grpc-gateway/v2 v2.30.0 // indirect\n\tgithub.com/jackc/pgx/v5 v5.12.0 // indirect\n)\n",
        'main.go' => "package main\n\nimport (\n\tlaravel \"go.laravel.com\"\n\n\t\"app/bootstrap\"\n)\n\nfunc main() {\n\tlaravel.Run(bootstrap.Options())\n}\n",
        'bootstrap/app.go' => "package bootstrap\n",
    ]);
    $detected = goDetect($facts);

    expect($detected['framework'])->toBe('laravel-go')
        ->and($detected['sources']['framework'])->toBe('go.laravel.com in go.mod')
        ->and($detected['fields'])->toBe(['main_package' => '.'])
        ->and(goToolingFor($facts, framework: 'laravel-go'))->toMatchArray(['mains' => ['.' => 'app'], 'web' => '.'])
        ->and(goBlockers($facts, framework: 'laravel-go'))->toBe([]);
});

test('a cmd layout runs the package that starts a server, and every package main is built', function () {
    $facts = goFacts([
        'go.mod' => goMod(['github.com/go-chi/chi/v5' => 'v5.2.1']),
        'cmd/api/main.go' => goMain("\thttp.ListenAndServe(\":\"+os.Getenv(\"PORT\"), router())"),
        'cmd/worker/main.go' => goMain("\trunQueue()"),
        'internal/store/store.go' => "package store\n",
    ]);

    expect(goDetect($facts)['fields'])->toBe(['main_package' => 'cmd/api'])
        ->and(goDetect($facts)['options'])->toBe(['main_package' => ['cmd/api', 'cmd/worker']])
        ->and(goToolingFor($facts, framework: 'chi'))->toMatchArray(['mains' => ['cmd/api' => 'api', 'cmd/worker' => 'worker'], 'web' => 'cmd/api']);
});

test('several packages that start a server are left for the person to pick, and so is a module with none', function (array $files, string $unsettled) {
    $detected = goDetect(goFacts(['go.mod' => goMod(), ...$files]));

    expect($detected['unsettled'])->toBe(['main_package' => $unsettled])
        ->and($detected['fields'] ?? [])->toBe(['main_package' => null]);
})->with([
    'two servers' => [['cmd/api/main.go' => goMain("\thttp.ListenAndServe(\":\"+os.Getenv(\"PORT\"), nil)"), 'cmd/admin/main.go' => goMain("\thttp.ListenAndServe(\":\"+os.Getenv(\"ADMIN_PORT\"), nil)")], 'Several packages start a server (cmd/admin, cmd/api). Pick the one that answers web requests.'],
    'two that start nothing Coresmith knows' => [['cmd/migrate/main.go' => goMain("\tmigrate()"), 'cmd/seed/main.go' => goMain("\tseed()")], 'Several packages declare package main (cmd/migrate, cmd/seed) and none starts a server Coresmith recognises. Pick the one that answers web requests.'],
    'none' => [['internal/api/api.go' => "package api\n"], "Coresmith found no package main at the repository's root or two folders below it, so it can't tell what to run. Type the folder of the package that starts the app, such as cmd/server."],
]);

test('examples, tools and files built only as tools are never apps to run', function () {
    $facts = goFacts([
        'go.mod' => goMod(),
        'main.go' => goMain("\thttp.ListenAndServe(\":\"+os.Getenv(\"PORT\"), nil)"),
        'examples/hello/main.go' => goMain("\thttp.ListenAndServe(\":9000\", nil)"),
        'tools/gen/main.go' => goMain("\tgenerate()"),
        'tools.go' => "//go:build tools\n\npackage main\n",
    ]);

    expect(goDetect($facts)['options'])->toBe(['main_package' => ['.']]);
});

test('a port written into the code is refused with the file, the line and the change, unless something reads the port', function () {
    $hardcoded = goFacts(['go.mod' => goMod(), 'main.go' => goMain("\thttp.ListenAndServe(\":8080\", nil)")]);
    $fallback = goFacts(['go.mod' => goMod(), 'main.go' => goMain("\tif os.Getenv(\"PORT\") == \"\" {\n\t\thttp.ListenAndServe(\":8080\", nil)\n\t}")]);
    $other = goFacts(['go.mod' => goMod(), 'main.go' => goMain("\tgo http.ListenAndServe(\"localhost:6060\", nil)\n\thttp.ListenAndServe(os.Getenv(\"MYAPP_LISTEN\"), app())")]);

    expect(goBlockers($hardcoded))->toBe([[
        'field' => 'repository',
        'reason' => 'main.go line 9 listens on port 8080, and Coresmith gives each app its own port in the PORT environment variable.',
        'fix' => 'Listen on ":"+os.Getenv("PORT") there instead of port 8080.',
    ]])
        ->and(goBlockers($fallback))->toBe([])
        ->and(goBlockers($other))->toBe([]);
});

test("Gin's Run() with no address and Viper's AutomaticEnv read PORT, so a debug server on a fixed port beside them is fine", function (string $body) {
    $facts = goFacts(['go.mod' => goMod(['github.com/gin-gonic/gin' => 'v1.10.0']), 'main.go' => goMain("\tgo http.ListenAndServe(\"localhost:6060\", nil)\n{$body}")]);

    expect(goBlockers($facts, framework: 'gin'))->toBe([]);
})->with([
    'Run()' => ["\tr.Run()"],
    'AutomaticEnv' => ["\tviper.AutomaticEnv()\n\tr.Run(viper.GetString(\"addr\"))"],
]);

test('the address variables and listen flags the code reads are set and passed for it', function () {
    $variables = goFacts(['go.mod' => goMod(), 'main.go' => goMain("\thttp.ListenAndServe(os.Getenv(\"LISTEN_ADDR\"), nil)"), 'internal/config/config.go' => "package config\n\ntype Config struct {\n\tPort int `env:\"SERVER_PORT\"`\n}\n"]);
    $flag = goFacts(['go.mod' => goMod(), 'main.go' => goMain("\taddr := flag.String(\"addr\", \":8080\", \"listen address\")\n\tflag.Parse()\n\thttp.ListenAndServe(*addr, nil)")]);
    $pflag = goFacts(['go.mod' => goMod(), 'main.go' => goMain("\tport := pflag.Int(\"port\", 8080, \"port\")\n\tpflag.Parse()\n\tserve(*port)")]);

    expect(goToolingFor($variables)['listen'])->toBe(['LISTEN_ADDR' => 'address', 'SERVER_PORT' => 'port'])
        ->and(goToolingFor($flag)['flag'])->toBe('-addr=127.0.0.1:${PORT}')
        ->and(goToolingFor($pflag)['flag'])->toBe('--port=${PORT}')
        ->and(goBlockers($flag))->toBe([]);
});

test('a gRPC service with no HTTP server is proxied over HTTP/2, and one with a gateway is not', function () {
    $grpc = goFacts(['go.mod' => goMod(['google.golang.org/grpc' => 'v1.70.0']), 'main.go' => goMain("\tlis, _ := net.Listen(\"tcp\", \":\"+os.Getenv(\"PORT\"))\n\ts := grpc.NewServer()\n\ts.Serve(lis)")]);
    $gateway = goFacts(['go.mod' => goMod(['google.golang.org/grpc' => 'v1.70.0']), 'main.go' => goMain("\ts := grpc.NewServer()\n\thttp.ListenAndServe(\":\"+os.Getenv(\"PORT\"), mux)")]);

    expect(goDetect($grpc)['framework'])->toBe('grpc')
        ->and(goToolingFor($grpc, framework: 'grpc')['grpc'])->toBeTrue()
        ->and(goToolingFor($gateway, framework: 'grpc')['grpc'])->toBeFalse();
});

test('templ, goose and vendored modules are read from go.mod and the vendor folder', function () {
    $tool = goFacts(['go.mod' => goMod(['github.com/a-h/templ' => 'v0.3.857'], "\ntool github.com/a-h/templ/cmd/templ\n"), 'main.go' => goMain("\thttp.ListenAndServe(\":\"+os.Getenv(\"PORT\"), nil)")], ['vendor/modules.txt']);
    $required = goFacts(['go.mod' => goMod(['github.com/a-h/templ' => 'v0.3.857', 'github.com/pressly/goose/v3' => 'v3.24.1']), 'main.go' => goMain("\thttp.ListenAndServe(\":\"+os.Getenv(\"PORT\"), nil)")]);

    expect(goToolingFor($tool))->toMatchArray(['templ' => 'tool', 'vendored' => true, 'goose' => null])
        ->and(goToolingFor($required))->toMatchArray(['templ' => 'v0.3.857', 'vendored' => false, 'goose' => 'v3.24.1']);
});

test('a main package typed by hand is built and run even when the scan did not reach it', function () {
    $facts = goFacts(['go.mod' => goMod(), 'internal/api/api.go' => "package api\n"]);

    expect(goToolingFor($facts, 'cmd/shop/server'))->toMatchArray(['mains' => ['cmd/shop/server' => 'server'], 'web' => 'cmd/shop/server']);
});

test('apps Coresmith cannot build with go build are refused with the reason', function (array $files, string $reason) {
    expect(goBlockers(goFacts($files))[0]['reason'] ?? null)->toBe($reason);
})->with([
    'Encore v1' => [['go.mod' => goMod(['encore.dev' => 'v1.46.0']), 'main.go' => goMain('')], "This is an Encore v1 app, which builds only with Encore's own compiler, and Coresmith builds Go apps with go build."],
    'Revel' => [['go.mod' => goMod(['github.com/revel/revel' => 'v1.1.0']), 'app/init.go' => "package app\n"], "This is a Revel app. Revel writes the app's main package during revel build, and Coresmith builds Go apps with go build."],
]);

test('an Encore v2 service on the SDK alone is claimed as Encore and has nothing in its way', function () {
    $facts = goFacts([
        'go.mod' => "module hello\n\ngo 1.27.0\n\nrequire sdk.encore.dev/v2 v2.0.6\n",
        'encore.service.json' => "{\"name\": \"hello\", \"lang\": \"go\"}\n",
        'main.go' => "package main\n\nimport (\n\t\"net/http\"\n\n\tencore \"sdk.encore.dev/v2\"\n)\n\nfunc main() {\n\tif err := encore.Run(http.NewServeMux()); err != nil {\n\t\tpanic(err)\n\t}\n}\n",
    ], ['go.sum']);

    expect(goDetect($facts)['framework'])->toBe('encore')
        ->and(goToolingFor($facts, framework: 'encore'))->toMatchArray(['mains' => ['.' => 'hello'], 'web' => '.'])
        ->and(goBlockers($facts, framework: 'encore'))->toBe([]);
});

test("an Encore app's root, which has no go.mod of its own, is pointed at a service's folder", function () {
    expect(goBlockers(goFacts([], ['encore.app.json'])))->toBe([[
        'field' => 'repository',
        'reason' => "This is an Encore app, and each of its services is a Go module in its own folder, so there is no go.mod at the repository's root.",
        'fix' => "Set Folder to one service's folder, with its encore.service.json and go.mod, or to a gateway's folder, with its encore.gateway.json.",
    ]]);
});

function goEncoreService(string $declarations, string $imports): RepositoryFacts
{
    return goFacts([
        'go.mod' => "module urls\n\ngo 1.27.0\n\nrequire sdk.encore.dev/v2 v2.0.6\n",
        'main.go' => "package main\n\nimport (\n\t\"net/http\"\n\n\tencore \"sdk.encore.dev/v2\"\n{$imports})\n\n{$declarations}\nfunc main() {\n\tencore.Run(http.NewServeMux())\n}\n",
    ], ['go.sum']);
}

test('an Encore v2 service records the Postgres and Redis databases and secrets it declares, and has nothing in its way', function () {
    $facts = goEncoreService(
        "var db = postgres.NewDatabase(\"urls\", postgres.DatabaseConfig{\n\tMigrations: \"migrations\",\n})\n\nvar Sessions = cache.NewDatabase(\"sessions\", cache.DatabaseConfig{})\n\nvar apiKey = secrets.New[string](\"APIKey\")\nvar webhook = secrets.New[string](\"WebhookSecret\")\n",
        "\t\"sdk.encore.dev/v2/secrets\"\n\t\"sdk.encore.dev/v2/storage/postgres\"\n\tcache \"sdk.encore.dev/v2/storage/redis\"\n",
    );

    expect(goToolingFor($facts, framework: 'encore')['encore'])->toBe(['postgres' => 'urls', 'migrations' => 'migrations', 'redis' => 'sessions', 'secrets' => ['APIKey', 'WebhookSecret'], 'cron' => [], 'service' => null, 'calls' => [], 'gateway' => null, 'expose' => [], 'gateways' => [], 'generated' => false, 'headers' => []])
        ->and(goBlockers($facts, framework: 'encore'))->toBe([]);
});

test('an Encore v2 service on the SDK alone records no infrastructure', function () {
    expect(goToolingFor(goEncoreService('', ''), framework: 'encore')['encore'])->toBe(['postgres' => null, 'migrations' => null, 'redis' => null, 'secrets' => [], 'cron' => [], 'service' => null, 'calls' => [], 'gateway' => null, 'expose' => [], 'gateways' => [], 'generated' => false, 'headers' => []])
        ->and(goToolingFor(goFacts(['go.mod' => goMod(), 'main.go' => goMain('')]))['encore'])->toBeNull();
});

test('an Encore v2 service with two databases of one kind is refused, naming both', function (string $declarations, string $imports, string $reason) {
    expect(goBlockers(goEncoreService($declarations, $imports), framework: 'encore'))->toBe([[
        'field' => 'framework',
        'reason' => $reason,
        'fix' => 'Keep one in this service and move the other into a service of its own.',
    ]]);
})->with([
    'Postgres' => [
        "var db = postgres.NewDatabase(\"urls\", postgres.DatabaseConfig{})\nvar audit = postgres.NewDatabase(\"audit\", postgres.DatabaseConfig{})\n",
        "\t\"sdk.encore.dev/v2/storage/postgres\"\n",
        'This service declares two Postgres databases, urls and audit, and Coresmith gives an Encore service one.',
    ],
    'Redis' => [
        "var a = redis.NewDatabase(\"sessions\", redis.DatabaseConfig{})\nvar b = redis.NewDatabase(\"rates\", redis.DatabaseConfig{})\n",
        "\t\"sdk.encore.dev/v2/storage/redis\"\n",
        'This service declares two Redis databases, sessions and rates, and Coresmith gives an Encore service one.',
    ],
]);

test('an Encore v2 service with no go.sum is asked to pin its SDK', function () {
    $facts = goFacts([
        'go.mod' => "module hello\n\ngo 1.27.0\n\nrequire sdk.encore.dev/v2 v2.0.0\n",
        'main.go' => "package main\n\nimport encore \"sdk.encore.dev/v2\"\n\nfunc main() {\n\tencore.Run(nil)\n}\n",
    ]);

    expect(goBlockers($facts, framework: 'encore'))->toBe([[
        'field' => 'repository',
        'reason' => "There is no go.sum at the repository's root, and an Encore service needs its SDK pinned there to build with go build.",
        'fix' => "In the service's folder, run go get sdk.encore.dev/v2@latest and go mod tidy, then commit go.mod and go.sum.",
    ]]);
});

test('an Encore v2 service that imports more of the SDK than its root is refused at that line', function (string $import, string $package) {
    $facts = goFacts([
        'go.mod' => "module urls\n\ngo 1.27.0\n\nrequire sdk.encore.dev/v2 v2.0.6\n",
        'main.go' => "package main\n\nimport (\n\t\"net/http\"\n\n\tencore \"sdk.encore.dev/v2\"\n\t{$import}\n)\n\nfunc main() {\n\tencore.Run(http.NewServeMux())\n}\n",
    ]);

    expect(goBlockers($facts, framework: 'encore'))->toBe([[
        'field' => 'framework',
        'reason' => "main.go line 7 imports {$package}, and Coresmith gives an Encore service only Postgres, Redis, secrets, cron jobs, gateways, Request Context and calls to its other services.",
        'fix' => "Deploy this service with Encore, or remove what uses {$package}.",
    ]]);
})->with([
    'object storage' => ['"sdk.encore.dev/v2/storage/objects"', 'sdk.encore.dev/v2/storage/objects'],
    'Pub/Sub under another name' => ['ps "sdk.encore.dev/v2/pubsub"', 'sdk.encore.dev/v2/pubsub'],
    'Pub/Sub with a comment' => ['"sdk.encore.dev/v2/pubsub" // events', 'sdk.encore.dev/v2/pubsub'],
]);

test('an Encore cron job Coresmith cannot read is refused instead of dropped, naming what to change', function (string $declaration, string $imports, string $reason, string $fix) {
    expect(goBlockers(goEncoreService($declaration, $imports), framework: 'encore'))->toBe([['field' => 'framework', 'reason' => $reason, 'fix' => $fix]]);
})->with([
    'an ID on the next line' => [
        "var job = cron.NewJob(\n\t\"sync\",\n\tcron.JobConfig{Path: \"/internal/sync\", Every: cron.Hour},\n)\n",
        "\t\"sdk.encore.dev/v2/cron\"\n",
        "main.go line 10 declares a cron job, and Coresmith couldn't read its ID there.",
        'Write the ID on that line, like cron.NewJob("sync", cron.JobConfig{...}).',
    ],
    'an ID that is not kebab-case' => [
        "var job = cron.NewJob(\"send_email\", cron.JobConfig{Path: \"/internal/send\", Every: cron.Hour})\n",
        "\t\"sdk.encore.dev/v2/cron\"\n",
        "The cron job send_email has an ID Encore doesn't accept.",
        'Use lowercase letters, digits and dashes, starting with a letter and ending with a letter or digit, like send-email.',
    ],
    'no path' => [
        "var job = cron.NewJob(\"sync\", cron.JobConfig{\n\tEvery: cron.Hour,\n})\n\nvar routes = []Route{\n\t{Path: \"/users\"},\n}\n",
        "\t\"sdk.encore.dev/v2/cron\"\n",
        "Coresmith couldn't read the path the cron job sync calls.",
        'Write its Path as a string that starts with /, like Path: "/internal/sync".',
    ],
    'a path from a constant' => [
        "var job = cron.NewJob(\"sync\", cron.JobConfig{Path: syncPath, Every: cron.Hour})\n",
        "\t\"sdk.encore.dev/v2/cron\"\n",
        "Coresmith couldn't read the path the cron job sync calls.",
        'Write its Path as a string that starts with /, like Path: "/internal/sync".',
    ],
    'a path with a query string' => [
        "var job = cron.NewJob(\"sync\", cron.JobConfig{Path: \"/internal/sync?full=1\", Every: cron.Hour})\n",
        "\t\"sdk.encore.dev/v2/cron\"\n",
        "Coresmith couldn't read the path the cron job sync calls.",
        'Write its Path as a string that starts with /, like Path: "/internal/sync".',
    ],
    'both Every and Schedule' => [
        "var job = cron.NewJob(\"sync\", cron.JobConfig{\n\tPath:     \"/internal/sync\",\n\tEvery:    cron.Hour,\n\tSchedule: \"0 4 * * *\",\n})\n",
        "\t\"sdk.encore.dev/v2/cron\"\n",
        'The cron job sync has both an Every and a Schedule, and Encore allows only one.',
        'Keep the one you mean and remove the other.',
    ],
]);

test("an Encore cron job's fields come only from its own declaration, not from comments or later code", function (string $declaration, array $jobs) {
    $facts = goEncoreService($declaration, "\t\"sdk.encore.dev/v2/cron\" // scheduled work\n");

    expect(goToolingFor($facts, framework: 'encore')['encore']['cron'])->toBe($jobs)
        ->and(goBlockers($facts, framework: 'encore'))->toBe([]);
})->with([
    'a Schedule in a later struct' => [
        "var job = cron.NewJob(\"cleanup\", cron.JobConfig{\n\tPath:  \"/internal/cleanup\",\n\tEvery: 2 * cron.Hour,\n})\n\nvar report = Report{Schedule: \"0 9 * * 1\"}\n",
        [['id' => 'cleanup', 'path' => '/internal/cleanup', 'schedule' => '0 */2 * * *']],
    ],
    'a Schedule in a comment' => [
        "var job = cron.NewJob(\"cleanup\", cron.JobConfig{\n\tPath:  \"/internal/cleanup\", // not Path: \"/old\"\n\tEvery: 2 * cron.Hour, // was Schedule: \"0 4 * * *\"\n})\n",
        [['id' => 'cleanup', 'path' => '/internal/cleanup', 'schedule' => '0 */2 * * *']],
    ],
    'a job in a block comment' => [
        "/*\nvar old = cron.NewJob(\"old\", cron.JobConfig{\n\tPath:  \"/internal/old\",\n\tEvery: cron.Hour,\n})\n*/\n\nvar job = cron.NewJob(\"cleanup\", cron.JobConfig{Path: \"/internal/cleanup\", Every: cron.Hour})\n",
        [['id' => 'cleanup', 'path' => '/internal/cleanup', 'schedule' => '0 * * * *']],
    ],
    'an interval as a sum, or with two factors' => [
        "var a = cron.NewJob(\"half-day\", cron.JobConfig{Path: \"/a\", Every: 2 * cron.Hour * 6})\nvar b = cron.NewJob(\"hour-and-a-half\", cron.JobConfig{Path: \"/b\", Every: cron.Hour + 30*cron.Minute + 30*cron.Minute})\nvar c = cron.NewJob(\"seconds\", cron.JobConfig{Path: \"/c\", Every: 3600})\n",
        [
            ['id' => 'half-day', 'path' => '/a', 'schedule' => '0 */12 * * *'],
            ['id' => 'hour-and-a-half', 'path' => '/b', 'schedule' => '0 */2 * * *'],
            ['id' => 'seconds', 'path' => '/c', 'schedule' => '0 * * * *'],
        ],
    ],
]);

test("a port set in Beego's or go-zero's config file is refused with the framework's way to read PORT", function (string $framework, array $files, string $fix) {
    expect(goBlockers(goFacts(['go.mod' => goMod(), 'main.go' => goMain("\tbeego.Run()"), ...$files]), framework: $framework)[0]['fix'] ?? null)->toBe($fix);
})->with([
    'Beego' => ['beego', ['conf/app.conf' => "appname = shop\nhttpport = 8080\nrunmode = prod\n"], 'Change it to httpport = ${PORT||8080}, which Beego reads from the environment.'],
    'go-zero' => ['go-zero', ['etc/shop-api.yaml' => "Name: shop-api\nHost: 0.0.0.0\nPort: 8888\n"], 'Set Port: ${PORT}, and load the file with conf.MustLoad(*configFile, &c, conf.UseEnv()) so go-zero reads it from the environment.'],
]);

test("an Encore service's migrations folder is read in Encore's other forms, from the folder of the file that declares the database", function (array $files, ?string $migrations) {
    $facts = goFacts(['go.mod' => "module urls\n\ngo 1.27.0\n\nrequire sdk.encore.dev/v2 v2.0.6\n", ...$files], ['go.sum']);

    expect(goToolingFor($facts, framework: 'encore')['encore']['migrations'])->toBe($migrations);
})->with([
    'a leading ./' => [['main.go' => "package main\n\nimport \"sdk.encore.dev/v2/storage/postgres\"\n\nvar db = postgres.NewDatabase(\"urls\", postgres.DatabaseConfig{\n\tMigrations: \"./migrations/\",\n})\n"], 'migrations'],
    'on the declaring line' => [['main.go' => "package main\n\nimport \"sdk.encore.dev/v2/storage/postgres\"\n\nvar db = postgres.NewDatabase(\"urls\", postgres.DatabaseConfig{Migrations: \"migrations\"})\n"], 'migrations'],
    'declared in another package' => [['main.go' => "package main\n\nfunc main() {}\n", 'db/db.go' => "package db\n\nimport \"sdk.encore.dev/v2/storage/postgres\"\n\nvar DB = postgres.NewDatabase(\"urls\", postgres.DatabaseConfig{\n\tMigrations: \"migrations\",\n})\n"], 'db/migrations'],
]);

test('commented-out Encore declarations and a name declared twice count once', function () {
    $facts = goEncoreService(
        "// var legacy = postgres.NewDatabase(\"legacy\", postgres.DatabaseConfig{})\nvar db = postgres.NewDatabase(\"urls\", postgres.DatabaseConfig{})\nvar again = postgres.NewDatabase(\"urls\", postgres.DatabaseConfig{})\n",
        "\t\"sdk.encore.dev/v2/storage/postgres\"\n",
    );

    expect(goToolingFor($facts, framework: 'encore')['encore']['postgres'])->toBe('urls')
        ->and(goBlockers($facts, framework: 'encore'))->toBe([]);
});

test("an Encore service that reaches another service's database by name declares it too", function () {
    $facts = goEncoreService("var todo = postgres.Named(\"todo\")\nvar cache = redis.Named(\"sessions\")\n", "\t\"sdk.encore.dev/v2/storage/postgres\"\n\t\"sdk.encore.dev/v2/storage/redis\"\n");

    expect(goToolingFor($facts, framework: 'encore')['encore'])->toBe(['postgres' => 'todo', 'migrations' => null, 'redis' => 'sessions', 'secrets' => [], 'cron' => [], 'service' => null, 'calls' => [], 'gateway' => null, 'expose' => [], 'gateways' => [], 'generated' => false, 'headers' => []]);
});

test('an Encore service records the cron jobs it declares, with each interval as a cron schedule', function () {
    $facts = goEncoreService(
        "var cleanup = cron.NewJob(\"cleanup\", cron.JobConfig{\n\tTitle: \"Clean up\",\n\tPath:  \"/internal/cleanup\",\n\tEvery: 2 * cron.Hour,\n})\n\nvar digest = cron.NewJob(\"daily-digest\", cron.JobConfig{\n\tPath:     \"/internal/digest\",\n\tSchedule: \"30 6 * * 1-5\",\n})\n\nvar tick = cron.NewJob(\"tick\", cron.JobConfig{Path: \"/internal/tick\", Every: 10 * cron.Minute})\nvar hourly = cron.NewJob(\"hourly\", cron.JobConfig{Path: \"/internal/hourly\", Every: cron.Hour})\n",
        "\t\"sdk.encore.dev/v2/cron\"\n",
    );

    expect(goToolingFor($facts, framework: 'encore')['encore']['cron'])->toBe([
        ['id' => 'cleanup', 'path' => '/internal/cleanup', 'schedule' => '0 */2 * * *'],
        ['id' => 'daily-digest', 'path' => '/internal/digest', 'schedule' => '30 6 * * 1-5'],
        ['id' => 'tick', 'path' => '/internal/tick', 'schedule' => '*/10 * * * *'],
        ['id' => 'hourly', 'path' => '/internal/hourly', 'schedule' => '0 * * * *'],
    ])->and(goBlockers($facts, framework: 'encore'))->toBe([]);
});

test('an Encore cron job whose interval divides a day but fits no single cron line keeps its interval, on a line that covers every run', function () {
    $facts = goEncoreService(
        "var sync = cron.NewJob(\"sync\", cron.JobConfig{Path: \"/internal/sync\", Every: cron.Hour + 30*cron.Minute})\nvar pulse = cron.NewJob(\"pulse\", cron.JobConfig{Path: \"/internal/pulse\", Every: 45 * cron.Minute})\n",
        "\t\"sdk.encore.dev/v2/cron\"\n",
    );

    expect(goToolingFor($facts, framework: 'encore')['encore']['cron'])->toBe([
        ['id' => 'sync', 'path' => '/internal/sync', 'schedule' => '0,30 0,1,3,4,6,7,9,10,12,13,15,16,18,19,21,22 * * *', 'every' => 90],
        ['id' => 'pulse', 'path' => '/internal/pulse', 'schedule' => '0,15,30,45 * * * *', 'every' => 45],
    ])->and(goBlockers($facts, framework: 'encore'))->toBe([]);
});

test('a stored Encore cron job keeps its interval only when the interval divides a day', function () {
    expect(GoTooling::encore(['cron' => [
        ['id' => 'sync', 'path' => '/internal/sync', 'schedule' => '0,30 * * * *', 'every' => 90],
        ['id' => 'odd', 'path' => '/internal/odd', 'schedule' => '0 * * * *', 'every' => 7],
        ['id' => 'text', 'path' => '/internal/text', 'schedule' => '0 * * * *', 'every' => '90'],
        ['id' => 'hourly', 'path' => '/internal/hourly', 'schedule' => '0 * * * *'],
    ]])['cron'])->toBe([
        ['id' => 'sync', 'path' => '/internal/sync', 'schedule' => '0,30 * * * *', 'every' => 90],
        ['id' => 'hourly', 'path' => '/internal/hourly', 'schedule' => '0 * * * *'],
    ]);
});

function goEncoreCaller(string $body, string $imports, array $files = []): RepositoryFacts
{
    return goFacts([
        'go.mod' => "module orders\n\ngo 1.27.0\n\nrequire sdk.encore.dev/v2 v2.0.6\n",
        'encore.service.json' => "{\"name\": \"orders\", \"lang\": \"go\"}\n",
        'main.go' => "package main\n\nimport (\n\t\"net/http\"\n\n\tencore \"sdk.encore.dev/v2\"\n{$imports})\n\n{$body}\nfunc main() {\n\tencore.Run(http.NewServeMux())\n}\n",
        ...$files,
    ], ['go.sum']);
}

test('an Encore service records its own name and the services it calls', function () {
    $facts = goEncoreCaller(
        "var billing = clients.NewServiceClient(\"billing\")\n\nvar users = env.Service(\"users\").URL\nvar again = clients.NewServiceClient(\"billing\")\n",
        "\t\"sdk.encore.dev/v2/clients\"\n\t\"sdk.encore.dev/v2/env\"\n",
    );

    expect(goToolingFor($facts, framework: 'encore')['encore'])->toMatchArray(['service' => 'orders', 'calls' => ['billing', 'users']]);
});

test('an Encore service that calls others through the clients Encore generates records those services and has nothing in its way', function () {
    $facts = goEncoreCaller(
        "func charge(ctx context.Context) {\n\tbillingopenapi.Charge(ctx)\n}\n",
        "\t\"orders/encore_gen/clients/billingopenapi\"\n",
        [
            'encore.service.json' => "{\"name\": \"orders\", \"lang\": \"go\", \"clients\": [\"billing\", \"users\", \"Not A Name\"]}\n",
            'encore_gen/clients/billingopenapi/client.go' => "package billingopenapi\n\nimport (\n\t\"context\"\n\n\t\"sdk.encore.dev/v2/appruntime/clientrt\"\n\t\"sdk.encore.dev/v2/clients\"\n)\n\nvar service = clientrt.Service(\"billing\")\n\nfunc Charge(ctx context.Context, opts ...clients.CallOption) ([]byte, error) {\n\treturn clientrt.CallBytes(ctx, service, nil, opts, &clientrt.Request{Method: \"POST\", Path: \"/charge\"})\n}\n",
        ],
    );

    expect(goToolingFor($facts, framework: 'encore')['encore']['calls'])->toBe(['billing', 'users'])
        ->and(goBlockers($facts, framework: 'encore'))->toBe([]);
});

function goGeneratedGrpc(string $main): RepositoryFacts
{
    return goEncoreCaller(
        $main,
        '',
        ['encore_gen/clients/billinggrpc/client.go' => "package billinggrpc\n\nimport (\n\t\"sdk.encore.dev/v2/appruntime/clientrt\"\n\t\"sdk.encore.dev/v2/clients/grpcclient\"\n)\n\nvar service = clientrt.Service(\"billing\")\nvar conn = grpcclient.Dial\n"],
    );
}

test('a service that reaches another only through a generated client records it from the client code', function () {
    $facts = goEncoreCaller('', '', ['encore_gen/clients/usersopenapi/client.go' => "package usersopenapi\n\nimport \"sdk.encore.dev/v2/appruntime/clientrt\"\n\nvar service = clientrt.Service(\"users\")\n"]);

    expect(goToolingFor($facts, framework: 'encore')['encore']['calls'])->toBe(['users']);
});

test("a generated client the repository doesn't have is left to the build, which then says how to make it", function () {
    $facts = goEncoreCaller("func charge() {\n\tbillingapi.Charge(nil, nil)\n}\n", "\t\"orders/encore_gen/clients/billingapi\"\n");
    $output = "main.go:7:2: package orders/encore_gen/clients/billingapi is not in std (/usr/local/go/src/orders/encore_gen/clients/billingapi)\n";

    expect(goBlockers($facts, framework: 'encore'))->toBe([])
        ->and(ApplicationType::Go->language()->explain(DeploymentPhases::BUILD, $output, new Stack([])))->toBe("The Go build couldn't find orders/encore_gen/clients/billingapi, which Encore generates. Run encore gen clients in the service's folder and commit encore_gen, taking it out of .gitignore if it's listed there, then deploy again.");
});

test('a generated gRPC client the service never imports is left alone, and one it does import is refused', function () {
    expect(goBlockers(goGeneratedGrpc(''), framework: 'encore'))->toBe([])
        ->and(goBlockers(goGeneratedGrpc("func pay() {\n\tbillinggrpc.Pay()\n}\n\nvar _ = \"orders/encore_gen/clients/billinggrpc\"\n"), framework: 'encore'))->toBe([])
        ->and(goBlockers(goEncoreCaller("func pay() {\n\tbillinggrpc.Pay()\n}\n", "\t\"orders/encore_gen/clients/billinggrpc\"\n", ['encore_gen/clients/billinggrpc/client.go' => "package billinggrpc\n\nimport (\n\t\"sdk.encore.dev/v2/appruntime/clientrt\"\n\t\"sdk.encore.dev/v2/clients/grpcclient\"\n)\n\nvar service = clientrt.Service(\"billing\")\nvar conn = grpcclient.Dial\n"]), framework: 'encore'))->toBe([[
            'field' => 'framework',
            'reason' => "encore_gen/clients/billinggrpc/client.go line 5 imports sdk.encore.dev/v2/clients/grpcclient, and Coresmith doesn't carry gRPC or streaming calls between Encore services yet.",
            'fix' => 'Call the service through its HTTP client or clients.NewServiceClient, or deploy with Encore.',
        ]]);
});

test('an Encore service that needs what Coresmith cannot give it yet is refused at that line', function (string $body, string $imports, string $reason, string $fix) {
    expect(goBlockers(goEncoreCaller($body, $imports), framework: 'encore'))->toBe([['field' => 'framework', 'reason' => $reason, 'fix' => $fix]]);
})->with([
    'a frontend' => [
        "var web = env.Frontend(\"web\").URL\n",
        "\t\"sdk.encore.dev/v2/env\"\n",
        "main.go line 10 looks up the frontend web, and Coresmith can't run Encore frontends yet.",
        'Deploy the frontend as an app of its own and give this service its address in a variable, or deploy this service with Encore.',
    ],
]);

test('an Encore cron job Coresmith cannot schedule is refused, naming it', function (string $config, string $reason, string $fix) {
    $facts = goEncoreService("var job = cron.NewJob(\"sync\", cron.JobConfig{Path: \"/internal/sync\", {$config}})\n", "\t\"sdk.encore.dev/v2/cron\"\n");

    expect(goBlockers($facts, framework: 'encore'))->toBe([['field' => 'framework', 'reason' => $reason, 'fix' => $fix]]);
})->with([
    'every 7 hours' => ['Every: 7 * cron.Hour', "The cron job sync runs every 7 hours, which doesn't divide 24 hours, and Encore needs it to.", 'Give it an Every that divides 24 hours, such as 6 * cron.Hour, or a Schedule.'],
    'every 50 minutes as a sum' => ['Every: 20*cron.Minute + 30*cron.Minute', "The cron job sync runs every 50 minutes, which doesn't divide 24 hours, and Encore needs it to.", 'Give it an Every that divides 24 hours, such as 6 * cron.Hour, or a Schedule.'],
    'every 90 seconds' => ['Every: 90', 'The cron job sync runs every 90 seconds, and cron runs a job at most once a minute.', 'Give it an Every of whole minutes, or a Schedule.'],
    'an interval from elsewhere' => ['Every: syncEvery', "Coresmith couldn't read how often the cron job sync runs.", 'Write its Every as a number times cron.Minute or cron.Hour, or give it a Schedule.'],
    'a schedule that is not five fields' => ['Schedule: "@daily"', "The cron job sync has the schedule @daily, which Coresmith can't schedule. Write five fields separated by single spaces, using only digits and * / , - in each, such as */5 * * * *.", 'Change its Schedule, then deploy again.'],
    'an hour past the last' => ['Schedule: "0 24 * * *"', "The cron job sync has the schedule 0 24 * * *, which Coresmith can't schedule. 24 isn't an hour. Hours run from 0 to 23.", 'Change its Schedule, then deploy again.'],
    'a step with no range' => ['Schedule: "0/15 * * * *"', "The cron job sync has the schedule 0/15 * * * *, which Coresmith can't schedule. 0/15 has a step but no range. Write */15 or 0-59/15 instead.", 'Change its Schedule, then deploy again.'],
]);
