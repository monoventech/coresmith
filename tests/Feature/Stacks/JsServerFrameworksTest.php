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

test('Express, Elysia and Hono are framework choices, and Elysia runs on Bun only', function () {
    $choices = collect(app(JsPresets::class)->choices())->keyBy('value');

    expect($choices['express']['runtimes'])->toBe(['bun', 'node', 'deno'])
        ->and($choices['elysia']['runtimes'])->toBe(['bun'])
        ->and($choices['hono']['runtimes'])->toBe(['bun', 'node', 'deno'])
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

test('Elysia is proposed on Bun whatever the lockfile says, and says why', function () {
    $proposal = ApplicationType::Js->language()->detect(jsServerFacts(['scripts' => ['start' => 'bun src/index.ts'], 'dependencies' => ['elysia' => '^1.3.0']], lockfile: 'package-lock.json'));

    expect($proposal['framework'])->toBe('elysia')
        ->and($proposal['js_runtime'])->toBe('bun')
        ->and($proposal['sources']['js_runtime'])->toBe('Elysia runs on Bun');
});

test('Hono runs on the runtime its lockfile names, like Express', function (string $lockfile, string $runtime) {
    $proposal = ApplicationType::Js->language()->detect(jsServerFacts(['scripts' => ['start' => 'node dist/index.js'], 'dependencies' => ['hono' => '^4.13.16']], lockfile: $lockfile));

    expect($proposal['framework'])->toBe('hono')
        ->and($proposal['js_runtime'])->toBe($runtime);
})->with([
    'package-lock.json' => ['package-lock.json', 'node'],
    'bun.lock' => ['bun.lock', 'bun'],
    'deno.lock' => ['deno.lock', 'deno'],
]);

test('with no lockfile, a server app that uses Bun is proposed on Bun, and one that does not on Node', function (array $package, string $runtime, string $source) {
    $proposal = ApplicationType::Js->language()->detect(jsServerFacts($package, ['src/index.ts' => jsServerHono()], lockfile: null));

    expect($proposal['js_runtime'])->toBe($runtime)
        ->and($proposal['sources']['js_runtime'])->toBe($source);
})->with([
    "Hono's Bun template" => [['scripts' => ['dev' => 'bun run --hot src/index.ts'], 'dependencies' => ['hono' => '^4.13.16'], 'devDependencies' => ['@types/bun' => 'latest']], 'bun', 'No lockfile, and the app uses Bun'],
    'Bun types only' => [['dependencies' => ['express' => '^5.1.0'], 'devDependencies' => ['@types/bun' => 'latest']], 'bun', 'No lockfile, and the app uses Bun'],
    'nothing that names Bun' => [['scripts' => ['dev' => 'tsx watch src/index.ts'], 'dependencies' => ['hono' => '^4.13.16']], 'node', 'No lockfile, so Node, which every npm package supports'],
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

test('Elysia on Node or Deno is refused with the runtime to pick', function (string $runtime) {
    $facts = jsServerFacts(['dependencies' => ['elysia' => '^1.3.0']], ['src/index.ts' => "new Elysia().listen(process.env.PORT ?? 3000)\n"]);
    $blockers = ApplicationType::Js->language()->checks(jsServerApp('elysia', $runtime, $facts), 'elysia', $facts, null);

    expect($blockers)->toHaveCount(1)
        ->and($blockers[0]->field)->toBe('js_runtime')
        ->and($blockers[0]->reason)->toBe('Elysia runs on Bun.')
        ->and($blockers[0]->fix)->toBe('Pick Bun.');
})->with(['node', 'deno']);

test("a start script that runs a build Coresmith can't read has its source entry checked for a port, as in Hono's Node template", function () {
    $facts = jsServerFacts(
        ['scripts' => ['dev' => 'tsx watch src/index.ts', 'build' => 'tsc', 'start' => 'node dist/index.js'], 'dependencies' => ['hono' => '^4.13.16', '@hono/node-server' => '^1.19.0']],
        ['src/index.ts' => "import { serve } from '@hono/node-server'\nimport { Hono } from 'hono'\n\nconst app = new Hono()\n\nserve({\n  fetch: app.fetch,\n  port: 3000\n})\n"],
        'package-lock.json',
    );

    expect(jsServerReasons(ApplicationType::Js->language()->checks(jsServerApp('hono', 'node', $facts), 'hono', $facts, null)))
        ->toBe(['src/index.ts listens on port 3000 (line 8), but Coresmith gives each app its own port in PORT, so visitors would get a 502.']);
});

test('Express started from TypeScript needs a build on Node, and runs as it is on Bun', function () {
    $facts = jsServerFacts(['dependencies' => ['express' => '^5.1.0']], ['src/index.ts' => "app.listen(process.env.PORT)\n"]);

    expect(jsServerReasons(ApplicationType::Js->language()->checks(jsServerApp('express', 'node', $facts), 'express', $facts, null)))
        ->toBe(["src/index.ts is TypeScript, and Node doesn't run it without a build."])
        ->and(ApplicationType::Js->language()->checks(jsServerApp('express', 'bun', $facts), 'express', $facts, null))->toBe([]);
});

test('Express on Deno runs its entry, or the file its start script names, with Deno itself, since Deno apps have no node', function () {
    $module = "import express from 'express'\nconst app = express()\napp.listen(process.env.PORT)\n";
    $entry = jsServerFacts(['type' => 'module', 'dependencies' => ['express' => '^5.1.0']], ['index.js' => $module], 'deno.lock');
    $script = jsServerFacts(['type' => 'module', 'scripts' => ['start' => 'node index.js'], 'dependencies' => ['express' => '^5.1.0']], ['index.js' => $module], 'deno.lock');

    expect(ApplicationType::Js->language()->checks(jsServerApp('express', 'deno', $entry), 'express', $entry, null))->toBe([])
        ->and(ApplicationType::Js->language()->webCommand(jsServerApp('express', 'deno', $entry)))->toEndWith('/bin/deno run --allow-net --allow-read --allow-env index.js')
        ->and(ApplicationType::Js->language()->checks(jsServerApp('express', 'deno', $script), 'express', $script, null))->toBe([])
        ->and(ApplicationType::Js->language()->webCommand(jsServerApp('express', 'deno', $script)))->toEndWith('/bin/deno run --allow-net --allow-read --allow-env index.js');
});

test('CommonJS on Deno needs package.json to say so', function () {
    $source = "const express = require('express')\nconst app = express()\napp.listen(process.env.PORT)\n";
    $plain = jsServerFacts(['scripts' => ['start' => 'node index.js'], 'dependencies' => ['express' => '^5.1.0']], ['index.js' => $source], 'deno.lock');
    $commonjs = jsServerFacts(['type' => 'commonjs', 'scripts' => ['start' => 'node index.js'], 'dependencies' => ['express' => '^5.1.0']], ['index.js' => $source], 'deno.lock');

    expect(jsServerReasons(ApplicationType::Js->language()->checks(jsServerApp('express', 'deno', $plain), 'express', $plain, null)))
        ->toBe(['index.js uses require, and Deno runs a .js file as an ES module unless package.json says "type": "commonjs".'])
        ->and(ApplicationType::Js->language()->checks(jsServerApp('express', 'deno', $commonjs), 'express', $commonjs, null))->toBe([]);
});

test('a Hono app that only exports itself runs under deno serve on Deno, and is refused on Node, which would not serve it', function () {
    $facts = jsServerFacts(['dependencies' => ['hono' => '^4.13.16']], ['src/index.js' => "import { Hono } from 'hono'\nconst app = new Hono()\nexport default app\n"], 'deno.lock');

    expect(ApplicationType::Js->language()->checks(jsServerApp('hono', 'deno', $facts), 'hono', $facts, null))->toBe([])
        ->and(ApplicationType::Js->language()->webCommand(jsServerApp('hono', 'deno', $facts)))->toEndWith('/bin/deno serve --allow-net --allow-read --allow-env src/index.js')
        ->and(jsServerReasons(ApplicationType::Js->language()->checks(jsServerApp('hono', 'node', $facts), 'hono', $facts, null)))
        ->toBe(["src/index.js exports the app for the runtime to serve, which Node doesn't do."]);
});

test('on Deno, a tsc build is skipped and the source runs, but a build that needs Node is refused', function () {
    $source = ['src/index.ts' => "Deno.serve(app.fetch)\n"];
    $tsc = jsServerFacts(['scripts' => ['build' => 'tsc', 'start' => 'node dist/index.js'], 'dependencies' => ['hono' => '^4.13.16']], $source, 'deno.lock');
    $vite = jsServerFacts(['scripts' => ['build' => 'vite build', 'start' => 'node dist/index.js'], 'dependencies' => ['hono' => '^4.13.16']], $source, 'deno.lock');
    $application = jsServerApp('hono', 'deno', $tsc);

    expect(ApplicationType::Js->language()->checks($application, 'hono', $tsc, null))->toBe([])
        ->and($application->stack['tooling']['build'])->toBeFalse()
        ->and(ApplicationType::Js->language()->webCommand($application))->toEndWith('/bin/deno run --allow-net --allow-read --allow-env src/index.ts')
        ->and(jsServerReasons(ApplicationType::Js->language()->checks(jsServerApp('hono', 'deno', $vite), 'hono', $vite, null)))
        ->toBe(['The build script runs vite build, which needs Node, and Deno runs TypeScript as it is.']);
});

test("Hono's Deno template, with no package.json, is Hono on Deno and starts with its task", function () {
    $facts = new RepositoryFacts(['deno.json' => (string) json_encode(['imports' => ['hono' => 'jsr:@hono/hono@^4.13.16'], 'tasks' => ['start' => 'deno run --allow-net main.ts']]), 'main.ts' => "Deno.serve(app.fetch)\n"], ['deno.lock'], markers: ['main.ts'], complete: true);
    $proposal = ApplicationType::Js->language()->detect($facts);
    $application = jsServerApp('hono', 'deno', $facts);

    expect($proposal['framework'])->toBe('hono')
        ->and($proposal['js_runtime'])->toBe('deno')
        ->and($proposal['sources']['framework'])->toBe('hono in deno.json')
        ->and(ApplicationType::Js->language()->checks($application, 'hono', $facts, null))->toBe([])
        ->and(ApplicationType::Js->language()->webCommand($application))->toEndWith('/bin/deno task start');
});

test('on Deno, a port written into the entry passes, since Deno answers on the address Coresmith gives it', function (string $framework, string $source) {
    $facts = jsServerFacts(['type' => 'module', 'dependencies' => [$framework => '^4.0.0']], ['src/index.ts' => $source], 'deno.lock');

    expect(ApplicationType::Js->language()->checks(jsServerApp($framework, 'deno', $facts), $framework, $facts, null))->toBe([])
        ->and(jsServerReasons(ApplicationType::Js->language()->checks(jsServerApp($framework, 'bun', $facts), $framework, $facts, null))[0])->toStartWith('src/index.ts listens on port 3000');
})->with([
    'Express listen' => ['express', "const app = express()\napp.listen(3000)\n"],
    'Deno.serve' => ['hono', "Deno.serve({ port: 3000 }, app.fetch)\n"],
    'a default export' => ['hono', "export default { port: 3000, fetch: app.fetch }\n"],
    'node-server serve' => ['hono', "serve({ fetch: app.fetch, port: 3000 })\n"],
]);

test('a Deno app is told its address for Deno.serve as well as its PORT, and other runtimes get PORT alone', function () {
    $facts = jsServerFacts(['dependencies' => ['hono' => '^4.13.16']]);

    expect(ApplicationType::Js->language()->listenEnvironment(jsServerApp('hono', 'deno', $facts)))->toBe(['PORT' => '4300', 'HOST' => '127.0.0.1', 'HOSTNAME' => '127.0.0.1', 'DENO_SERVE_ADDRESS' => 'tcp:127.0.0.1:4300'])
        ->and(ApplicationType::Js->language()->listenEnvironment(jsServerApp('hono', 'node', $facts)))->toBe(['PORT' => '4300', 'HOST' => '127.0.0.1', 'HOSTNAME' => '127.0.0.1']);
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
