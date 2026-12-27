<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DatabaseType;
use App\Services\Deployment\StartingEnvironment;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\RepositoryProbe;

function startingFacts(array $files): RepositoryFacts
{
    return new RepositoryFacts($files, complete: true);
}

function startingLaravelExample(): string
{
    return implode("\n", [
        'APP_NAME=Laravel',
        'APP_ENV=local',
        'APP_KEY=',
        'APP_DEBUG=true',
        'APP_URL=http://localhost',
        '',
        'LOG_CHANNEL=stack',
        'DB_CONNECTION=sqlite',
        '# DB_HOST=127.0.0.1',
        '# DB_PORT=3306',
        'SESSION_DRIVER=database',
        'CACHE_STORE=database',
        'QUEUE_CONNECTION=database',
        'REDIS_HOST=127.0.0.1',
        'REDIS_PASSWORD=null',
        'REDIS_PORT=6379',
        'MAIL_MAILER=log',
        'MAIL_PASSWORD=null',
        'VITE_APP_NAME="${APP_NAME}"',
        'REVERB_HOST="localhost"',
        'REVERB_PORT=8080',
    ]) . "\n";
}

test('a Laravel app without an example file starts with its name, its secret and the settings production needs', function () {
    $variables = app(StartingEnvironment::class)->variables(startingFacts([]), ApplicationType::Php, 'laravel', 'shop.example.com', 'Shop');

    expect(array_keys($variables))->toBe(['APP_NAME', 'LOG_CHANNEL', 'LOG_LEVEL', 'APP_KEY', 'APP_ENV', 'APP_DEBUG', 'APP_URL'])
        ->and($variables)->toMatchArray(['APP_NAME' => 'Shop', 'LOG_CHANNEL' => 'stack', 'LOG_LEVEL' => 'error', 'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_URL' => 'https://shop.example.com'])
        ->and($variables['APP_KEY'])->toStartWith('base64:');
});

test('another stack without an example file starts with only its generated secret, as before', function () {
    $variables = app(StartingEnvironment::class)->variables(startingFacts([]), ApplicationType::Ruby, 'rails', 'shop.example.com', 'Shop');

    expect(array_keys($variables))->toBe(['SECRET_KEY_BASE']);
});

test('a Laravel app starts from its .env.example, set for production, with its connection and Reverb settings left to Coresmith', function () {
    $variables = app(StartingEnvironment::class)->variables(startingFacts(['.env.example' => startingLaravelExample()]), ApplicationType::Php, 'laravel', 'shop.example.com');

    expect(array_keys($variables))->toBe(['APP_NAME', 'APP_KEY', 'APP_URL', 'LOG_CHANNEL', 'SESSION_DRIVER', 'CACHE_STORE', 'QUEUE_CONNECTION', 'MAIL_MAILER', 'MAIL_PASSWORD', 'VITE_APP_NAME', 'APP_ENV', 'APP_DEBUG'])
        ->and($variables['APP_ENV'])->toBe('production')
        ->and($variables['APP_DEBUG'])->toBe('false')
        ->and($variables['APP_URL'])->toBe('https://shop.example.com')
        ->and($variables['APP_KEY'])->toStartWith('base64:')
        ->and($variables['MAIL_PASSWORD'])->toBe('')
        ->and($variables['VITE_APP_NAME'])->toBe('Laravel');
});

test('a wildcard domain never becomes APP_URL, so the example\'s stands until the app has a domain without one', function () {
    $variables = app(StartingEnvironment::class)->variables(startingFacts(['.env.example' => startingLaravelExample()]), ApplicationType::Php, 'laravel', '*.shop.example.com');

    expect($variables['APP_URL'])->toBe('http://localhost');
});

test('a secret the example commits is never carried into production, and a placeholder arrives empty', function () {
    $example = "APP_KEY=base64:c29tZWJvZHkgY29tbWl0dGVkIHRoaXMga2V5IGFsbCB5ZWFyIQ==\nSTRIPE_SECRET=sk_test_placeholder\nAWS_ACCESS_KEY_ID=AKIAEXAMPLE\nKEY_PREFIX=shop\n";
    $variables = app(StartingEnvironment::class)->variables(startingFacts(['.env.example' => $example]), ApplicationType::Php, 'laravel', null);

    expect($variables['APP_KEY'])->not->toBe('base64:c29tZWJvZHkgY29tbWl0dGVkIHRoaXMga2V5IGFsbCB5ZWFyIQ==')
        ->and($variables['STRIPE_SECRET'])->toBe('')
        ->and($variables['AWS_ACCESS_KEY_ID'])->toBe('')
        ->and($variables['KEY_PREFIX'])->toBe('shop')
        ->and($variables)->not->toHaveKey('APP_URL');
});

test('a run mode, port or host from the example never overrides what Coresmith sets for the stack', function () {
    $example = "NODE_ENV=development\nPORT=3000\nHOST=0.0.0.0\nHOSTNAME=localhost\nDEBUG=true\nAPI_BASE=https://api.example.com\n";

    expect(app(StartingEnvironment::class)->variables(startingFacts(['.env.example' => $example]), ApplicationType::Js, null, null))->toBe(['API_BASE' => 'https://api.example.com'])
        ->and(app(StartingEnvironment::class)->variables(startingFacts(['.env.example' => "RAILS_ENV=development\nRAILS_MAX_THREADS=5\n"]), ApplicationType::Ruby, 'rails', null))->toHaveKeys(['RAILS_MAX_THREADS', 'SECRET_KEY_BASE'])
        ->not->toHaveKey('RAILS_ENV');
});

test('the first example file found is used, in the order .env.example, .env.sample, .env.dist, .env.template', function () {
    $starting = app(StartingEnvironment::class);

    expect($starting->example(startingFacts(['.env.template' => "A=1\n", '.env.sample' => "B=2\n"])))->toBe('.env.sample')
        ->and($starting->variables(startingFacts(['.env.dist' => "NODE_OPTIONS=--max-old-space-size=512\n"]), ApplicationType::Js, null, null))->toBe(['NODE_OPTIONS' => '--max-old-space-size=512']);
});

test('the example says which database and whether Redis the app expects', function (string $example, ?DatabaseType $database, bool $redis) {
    $facts = startingFacts(['.env.example' => $example]);
    $starting = app(StartingEnvironment::class);

    expect($starting->database($facts))->toBe($database)
        ->and($starting->wantsRedis($facts))->toBe($redis);
})->with([
    'PostgreSQL' => ["DB_CONNECTION=pgsql\n", DatabaseType::Postgresql, false],
    'MySQL with a Redis queue' => ["DB_CONNECTION=mysql\nQUEUE_CONNECTION=redis\n", DatabaseType::Mysql, true],
    'MariaDB with a Redis cache' => ["DB_CONNECTION=mariadb\nCACHE_STORE=redis\n", DatabaseType::Mysql, true],
    'SQLite with Redis settings it does not use' => ["DB_CONNECTION=sqlite\nREDIS_HOST=127.0.0.1\n", null, false],
    'PostgreSQL named only by DATABASE_URL' => ["DATABASE_URL=postgres://postgres@127.0.0.1/laravel\n", DatabaseType::Postgresql, false],
    'MySQL named only by DATABASE_URL' => ["DATABASE_URL=mysql://root@127.0.0.1/shop\n", DatabaseType::Mysql, false],
    'DB_CONNECTION over DATABASE_URL' => ["DB_CONNECTION=sqlite\nDATABASE_URL=postgres://postgres@127.0.0.1/laravel\n", null, false],
    'a SQLite DATABASE_URL' => ["DATABASE_URL=sqlite:///var/data/shop.sqlite\n", null, false],
    'nothing' => ["APP_NAME=Shop\n", null, false],
]);

test('the suggestion names the setting its database came from, so the form can say where', function () {
    $starting = app(StartingEnvironment::class);

    expect($starting->suggestion(startingFacts(['.env.example' => "DATABASE_URL=postgres://postgres@127.0.0.1/laravel\n"])))->toBe(['example' => '.env.example', 'database' => 'postgresql', 'database_setting' => 'DATABASE_URL', 'sqlite' => false, 'unkept' => [], 'missing' => [], 'redis' => false, 'encore' => null])
        ->and($starting->suggestion(startingFacts(['.env.example' => "DB_CONNECTION=mysql\nDATABASE_URL=postgres://postgres@127.0.0.1/laravel\n"]))['database_setting'])->toBe('DB_CONNECTION')
        ->and($starting->suggestion(startingFacts(['.env.example' => "DB_CONNECTION=sqlite\n"]))['database_setting'])->toBeNull();
});

test('a Laravel Go app starts from its .env.example with an APP_KEY of its own, and never its local run mode, listen port or connection', function () {
    $example = "APP_NAME=Laravel\nAPP_ENV=local\nAPP_KEY=\nAPP_DEBUG=true\nLOG_CHANNEL=stderr\nDATABASE_URL=postgres://postgres@127.0.0.1/laravel\nSESSION_DRIVER=database\nQUEUE_CONNECTION=database\nSERVER_PORT=8000\n";
    $variables = app(StartingEnvironment::class)->variables(startingFacts(['.env.example' => $example]), ApplicationType::Go, 'laravel-go', 'shop.example.com');

    expect($variables)->toMatchArray(['APP_NAME' => 'Laravel', 'LOG_CHANNEL' => 'stderr', 'SESSION_DRIVER' => 'database', 'QUEUE_CONNECTION' => 'database'])
        ->and($variables['APP_KEY'])->toStartWith('base64:')
        ->and($variables)->not->toHaveKey('APP_ENV')
        ->and($variables)->not->toHaveKey('APP_DEBUG')
        ->and($variables)->not->toHaveKey('DATABASE_URL')
        ->and($variables)->not->toHaveKey('SERVER_PORT');
});

test('the repository read collects the example files', function () {
    $output = '@@file .env.example ' . base64_encode("APP_NAME=Shop\n") . "\n@@done\n";

    expect(app(RepositoryProbe::class)->parse($output)->file('.env.example'))->toBe("APP_NAME=Shop\n")
        ->and(RepositoryProbe::FILES)->toContain('.env.sample', '.env.dist', '.env.template');
});

test("a laravel rust or laravel go app leaves INERTIA_SSR to its switch, while other apps keep the example's line", function (ApplicationType $type, string $framework) {
    $example = "APP_NAME=Ledger\nINERTIA_SSR=false\n";

    expect(app(StartingEnvironment::class)->variables(startingFacts(['.env.example' => $example]), $type, $framework, 'ledger.example.com'))->not->toHaveKey('INERTIA_SSR')
        ->toHaveKey('APP_NAME')
        ->and(app(StartingEnvironment::class)->variables(startingFacts(['.env.example' => $example]), ApplicationType::Js, null, null))->toMatchArray(['INERTIA_SSR' => 'false']);
})->with([
    'laravel rust' => [ApplicationType::Rust, 'laravel-rust'],
    'laravel go' => [ApplicationType::Go, 'laravel-go'],
]);

test("an Encore service's declared Postgres and Redis databases are suggested when its env example names neither", function () {
    $lines = ['main.go' => [[1, 'package main'], [6, '"sdk.encore.dev/v2/storage/postgres"'], [7, 'cache "sdk.encore.dev/v2/storage/redis"'], [10, 'var db = postgres.NewDatabase("urls", postgres.DatabaseConfig{'], [14, 'var Sessions = cache.NewDatabase("sessions", cache.DatabaseConfig{})']]];
    $module = "module urls\n\ngo 1.27.0\n\nrequire sdk.encore.dev/v2 v2.0.6\n";
    $declared = new RepositoryFacts(['go.mod' => $module], markers: ['go.sum'], complete: true, goLines: $lines);
    $named = new RepositoryFacts(['go.mod' => $module, '.env.example' => "DATABASE_URL=mysql://root@127.0.0.1/shop\nCACHE_STORE=redis\n"], markers: ['go.sum'], complete: true, goLines: $lines);

    expect(app(StartingEnvironment::class)->suggestion($declared))->toMatchArray(['database' => 'postgresql', 'database_setting' => null, 'redis' => true, 'encore' => ['postgres' => 'urls', 'redis' => 'sessions']])
        ->and(app(StartingEnvironment::class)->suggestion($named))->toMatchArray(['database' => 'mysql', 'database_setting' => 'DATABASE_URL', 'redis' => true, 'encore' => null])
        ->and(app(StartingEnvironment::class)->suggestion(new RepositoryFacts([], complete: true)))->toMatchArray(['encore' => null]);
});
