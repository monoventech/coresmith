<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Services\Detection\Blocker;
use App\Services\Runtime\FrameworkVersion;
use App\Services\Runtime\JsTooling;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\RepositoryProbe;
use App\Stacks\JsPresets\JsPresets;
use App\Stacks\JsPresets\ServerPreset;

function jsServerFacts(array $package, array $files = [], ?string $lockfile = 'bun.lock'): RepositoryFacts
{
    return new RepositoryFacts(
        ['package.json' => (string) json_encode($package), ...($lockfile === null ? [] : [$lockfile => '{}']), ...$files],
        $lockfile === null ? [] : [$lockfile],
        complete: true,
    );
}

function jsServerApp(string $framework, string $runtime, RepositoryFacts $facts): Application
{
    $application = new Application(['type' => ApplicationType::Js, 'framework' => $framework, 'js_runtime' => $runtime, 'node_version' => '24.15.0', 'bun_version' => '1.4.5', 'deno_version' => '2.5.0', 'base_port' => 4300]);
    $application->stack = ['tooling' => JsTooling::for($application, $facts)?->toArray()];

    return $application;
}

function jsServerHono(): string
{
    return "import { Hono } from 'hono'\n\nconst app = new Hono()\n\napp.get('/', (c) => c.text('Hello Hono!'))\n\nexport default app\n";
}

function jsServerReasons(array $blockers): array
{
    return array_map(fn(Blocker $blocker): string => $blocker->reason, $blockers);
}

test('the probe reads the files a server framework starts from', function () {
    expect(array_intersect(ServerPreset::ENTRIES, RepositoryProbe::FILES))->toBe(ServerPreset::ENTRIES);
});

test('Express, Elysia and Hono are framework choices, and Elysia and Hono run on Bun only', function () {
    $choices = collect(app(JsPresets::class)->choices())->keyBy('value');

    expect($choices['express']['runtimes'])->toBe(['bun', 'node', 'deno'])
        ->and($choices['elysia']['runtimes'])->toBe(['bun'])
        ->and($choices['hono']['runtimes'])->toBe(['bun'])
        ->and($choices['express']['label'])->toBe('Express');
});

test('express in package.json is an Express app on the runtime its lockfile names', function (?string $lockfile, string $runtime) {
    $proposal = ApplicationType::Js->language()->detect(jsServerFacts(['scripts' => ['start' => 'node index.js'], 'dependencies' => ['express' => '^5.1.0']], lockfile: $lockfile));

    expect($proposal['framework'])->toBe('express')
        ->and($proposal['js_runtime'])->toBe($runtime)
        ->and($proposal['sources']['framework'])->toBe('express in package.json, started by its start script')
        ->and($proposal['unsettled'])->toBe([]);
})->with([
    'bun.lock' => ['bun.lock', 'bun'],
    'package-lock.json' => ['package-lock.json', 'node'],
    'deno.lock' => ['deno.lock', 'deno'],
    'no lockfile' => [null, 'node'],
]);

test('Elysia and Hono are proposed on Bun whatever the lockfile says, and say why', function (string $package, string $label) {
    $proposal = ApplicationType::Js->language()->detect(jsServerFacts(['scripts' => ['start' => 'bun src/index.ts'], 'dependencies' => [$package => '^1.0.0']], lockfile: 'package-lock.json'));

    expect($proposal['framework'])->toBe($package)
        ->and($proposal['js_runtime'])->toBe('bun')
        ->and($proposal['sources']['js_runtime'])->toBe("{$label} runs on Bun");
})->with([
    'Elysia' => ['elysia', 'Elysia'],
    'Hono' => ['hono', 'Hono'],
]);

test("Hono's Bun template, with only a dev script, starts from src/index.ts on Bun", function () {
    $facts = jsServerFacts(['scripts' => ['dev' => 'bun run --hot src/index.ts'], 'dependencies' => ['hono' => '^4.13.16']], ['src/index.ts' => jsServerHono()]);
    $proposal = ApplicationType::Js->language()->detect($facts);
    $application = jsServerApp('hono', 'bun', $facts);

    expect($proposal['framework'])->toBe('hono')
        ->and($proposal['sources']['framework'])->toBe('hono in package.json, started from src/index.ts')
        ->and(ApplicationType::Js->language()->checks($application, 'hono', $facts, null))->toBe([])
        ->and(ApplicationType::Js->language()->webCommand($application))->toEndWith('/bin/bun src/index.ts');
});

test("Elysia's template points module at a file that isn't there, so it starts from the one that is", function () {
    $facts = jsServerFacts(['scripts' => ['dev' => 'bun run --watch src/index.ts'], 'dependencies' => ['elysia' => 'latest'], 'module' => 'src/index.js'], ['src/index.ts' => "import { Elysia } from 'elysia'\n\nnew Elysia().get('/', () => 'Hi').listen(process.env.PORT ?? 3000)\n"]);

    expect(ServerPreset::entryIn($facts))->toBe('src/index.ts')
        ->and(ApplicationType::Js->language()->webCommand(jsServerApp('elysia', 'bun', $facts)))->toEndWith('/bin/bun src/index.ts');
});

test('a main file outside the files Coresmith reads is trusted, as it was before', function () {
    expect(ServerPreset::entryIn(jsServerFacts(['main' => './lib/server.js', 'dependencies' => ['express' => '^5.1.0']])))->toBe('lib/server.js');
});

test('an Express app with a start script keeps starting with it', function () {
    $facts = jsServerFacts(['scripts' => ['start' => 'node index.js'], 'dependencies' => ['express' => '^5.1.0']], ['index.js' => "app.listen(process.env.PORT || 3000)\n"], 'package-lock.json');

    expect(ApplicationType::Js->language()->webCommand(jsServerApp('express', 'node', $facts)))->toEndWith('/bin/npm run start');
});

test('with nothing to start, setup says what to add', function () {
    $facts = jsServerFacts(['scripts' => ['dev' => 'bun --watch src/app.mjs'], 'dependencies' => ['express' => '^5.1.0']]);

    expect(jsServerReasons(ApplicationType::Js->language()->checks(jsServerApp('express', 'bun', $facts), 'express', $facts, null)))
        ->toBe(['There is no start script in package.json and no entry file Coresmith knows, such as src/index.ts or server.js.']);
});

test('a port written into the entry stops setup, naming the file and the line', function (string $source, int $line) {
    $facts = jsServerFacts(['dependencies' => ['express' => '^5.1.0']], ['src/index.ts' => $source]);

    expect(jsServerReasons(ApplicationType::Js->language()->checks(jsServerApp('express', 'bun', $facts), 'express', $facts, null)))
        ->toBe(["src/index.ts listens on port 3000 (line {$line}), but Coresmith gives each app its own port in PORT, so visitors would get a 502."]);
})->with([
    'listen' => ["const app = express()\n\napp.listen(3000, () => console.log('up'))\n", 3],
    'listen options' => ["new Elysia()\n  .get('/', () => 'hi')\n  .listen({ port: 3000 })\n", 3],
    'Bun.serve' => ["Bun.serve({\n  port: 3000,\n  fetch: app.fetch,\n})\n", 2],
    'a default export' => ["export default {\n  port: 3000,\n  fetch: app.fetch,\n}\n", 2],
    'node-server serve' => ["serve({ fetch: app.fetch, port: 3000 })\n", 1],
    'a constant' => ["const port = 3000\n\napp.listen(port)\n", 1],
]);

test('an entry that listens on PORT passes', function (string $source) {
    $facts = jsServerFacts(['dependencies' => ['express' => '^5.1.0']], ['src/index.ts' => $source]);

    expect(ApplicationType::Js->language()->checks(jsServerApp('express', 'bun', $facts), 'express', $facts, null))->toBe([]);
})->with([
    'PORT with a fallback' => ["app.listen(process.env.PORT ?? 3000)\n"],
    'a constant from PORT' => ["const port = process.env.PORT || 3000\napp.listen(port)\n"],
    'a default export Bun serves' => [jsServerHono()],
]);

test('a start script running a development tool stops setup', function () {
    $facts = jsServerFacts(['scripts' => ['start' => 'nodemon index.js'], 'dependencies' => ['express' => '^5.1.0']]);

    expect(jsServerReasons(ApplicationType::Js->language()->checks(jsServerApp('express', 'node', $facts), 'express', $facts, null))[0])
        ->toStartWith("The start script runs nodemon, which isn't a production server.");
});

test('Elysia and Hono on Node or Deno are refused with the runtime to pick', function (string $framework, string $label, string $runtime) {
    $facts = jsServerFacts(['dependencies' => [$framework => '^1.0.0']], ['src/index.ts' => jsServerHono()]);
    $blockers = ApplicationType::Js->language()->checks(jsServerApp($framework, $runtime, $facts), $framework, $facts, null);

    expect($blockers)->toHaveCount(1)
        ->and($blockers[0]->field)->toBe('js_runtime')
        ->and($blockers[0]->reason)->toBe("{$label} runs on Bun.")
        ->and($blockers[0]->fix)->toBe('Pick Bun.');
})->with([
    'Elysia on Node' => ['elysia', 'Elysia', 'node'],
    'Hono on Deno' => ['hono', 'Hono', 'deno'],
]);

test('Express started from TypeScript needs a build on Node, and runs as it is on Bun', function () {
    $facts = jsServerFacts(['dependencies' => ['express' => '^5.1.0']], ['src/index.ts' => "app.listen(process.env.PORT)\n"]);

    expect(jsServerReasons(ApplicationType::Js->language()->checks(jsServerApp('express', 'node', $facts), 'express', $facts, null)))
        ->toBe(["src/index.ts is TypeScript, and Node doesn't run it without a build."])
        ->and(ApplicationType::Js->language()->checks(jsServerApp('express', 'bun', $facts), 'express', $facts, null))->toBe([]);
});

test('Express on Deno runs its entry with Deno, or its start script as a task', function () {
    $entry = jsServerFacts(['dependencies' => ['express' => '^5.1.0']], ['index.js' => "app.listen(process.env.PORT)\n"], 'deno.lock');
    $script = jsServerFacts(['scripts' => ['start' => 'node index.js'], 'dependencies' => ['express' => '^5.1.0']], ['index.js' => "app.listen(process.env.PORT)\n"], 'deno.lock');

    expect(ApplicationType::Js->language()->checks(jsServerApp('express', 'deno', $entry), 'express', $entry, null))->toBe([])
        ->and(ApplicationType::Js->language()->webCommand(jsServerApp('express', 'deno', $entry)))->toEndWith('/bin/deno run --allow-net --allow-read --allow-env index.js')
        ->and(ApplicationType::Js->language()->webCommand(jsServerApp('express', 'deno', $script)))->toEndWith('/bin/deno task start');
});

test('a Deno app with no framework still starts main.ts', function () {
    $facts = new RepositoryFacts(['deno.json' => '{}'], ['deno.lock'], markers: ['main.ts'], complete: true);

    expect(ApplicationType::Js->language()->webCommand(jsServerApp('', 'deno', $facts)))->toEndWith('/bin/deno run --allow-net --allow-read --allow-env main.ts');
});

test('a NestJS app that also lists express is not taken for an Express app', function () {
    $proposal = ApplicationType::Js->language()->detect(jsServerFacts(['scripts' => ['start:prod' => 'node dist/main'], 'dependencies' => ['@nestjs/core' => '^11.0.0', 'express' => '^5.1.0']]));

    expect($proposal['framework'])->not->toBe('express');
});

test('the version of an Express, Elysia or Hono app comes from package.json', function (string $framework, string $range, int $major) {
    $facts = jsServerFacts(['dependencies' => [$framework => $range]]);

    expect(app(FrameworkVersion::class)->detect(new Application(['type' => ApplicationType::Js, 'framework' => $framework]), $facts))->toBe(['name' => $framework, 'major' => $major]);
})->with([
    'Express' => ['express', '^5.1.0', 5],
    'Elysia' => ['elysia', '1.3.21', 1],
    'Hono' => ['hono', '^4.13.16', 4],
]);
