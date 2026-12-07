<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Services\Database\RailsDatabases;

const RAILS_DATABASES_DEFAULT = <<<'YAML'
default: &default
  adapter: sqlite3
  max_connections: <%= ENV.fetch("RAILS_MAX_THREADS") { 5 } %>
  timeout: 5000
development:
  <<: *default
  database: storage/development.sqlite3
production:
  primary:
    <<: *default
    database: storage/production.sqlite3
  cache:
    <<: *default
    database: storage/production_cache.sqlite3
    migrations_paths: db/cache_migrate
  queue:
    <<: *default
    database: storage/production_queue.sqlite3
    migrations_paths: db/queue_migrate
YAML;

const RAILS_DATABASES_NO_FILES = <<<'YAML'
default: &default
  adapter: sqlite3
  max_connections: <%= ENV.fetch("RAILS_MAX_THREADS") { 5 } %>
  timeout: 5000
production:
  primary:
    <<: *default
  cache:
    <<: *default
    migrations_paths: db/cache_migrate
  queue:
    <<: *default
    migrations_paths: db/queue_migrate
YAML;

test('a rails 8 app on sqlite keeps every production database in storage, so none needs a file', function () {
    $databases = RailsDatabases::parse(RAILS_DATABASES_DEFAULT);

    expect($databases?->sqlite())->toBeTrue()
        ->and($databases?->engine())->toBeNull()
        ->and($databases?->unkept())->toBe([])
        ->and($databases?->missing())->toBe([])
        ->and($databases?->urls())->toBe([]);
});

test('sqlite databases with no file get one in storage, through the url rails reads for each', function () {
    $databases = RailsDatabases::parse(RAILS_DATABASES_NO_FILES);

    expect($databases?->sqlite())->toBeTrue()
        ->and($databases?->unkept())->toBe(['primary', 'cache', 'queue'])
        ->and($databases?->missing())->toBe(['primary', 'cache', 'queue'])
        ->and($databases?->urls())->toBe([
            'DATABASE_URL' => 'sqlite3:storage/production.sqlite3',
            'CACHE_DATABASE_URL' => 'sqlite3:storage/production_cache.sqlite3',
            'QUEUE_DATABASE_URL' => 'sqlite3:storage/production_queue.sqlite3',
        ]);
});

test('a sqlite file outside storage would be lost on the next deploy, so it is moved into storage', function () {
    $databases = RailsDatabases::parse("production:\n  adapter: sqlite3\n  database: db/production.sqlite3\n");

    expect($databases?->unkept())->toBe(['primary'])
        ->and($databases?->missing())->toBe([])
        ->and($databases?->urls())->toBe(['DATABASE_URL' => 'sqlite3:storage/production.sqlite3']);
});

test('a sqlite database kept elsewhere in the app names where its data is and the setting that moves it to storage', function () {
    $databases = RailsDatabases::parse("production:\n  primary:\n    adapter: sqlite3\n    database: db/production.sqlite3\n  cache:\n    adapter: sqlite3\n    database: storage/production_cache.sqlite3\n  queue:\n    adapter: sqlite3\n  analytics:\n    adapter: sqlite3\n    database: db/analytics.sqlite3\n");

    expect($databases?->moved())->toBe([
        ['from' => 'db/production.sqlite3', 'to' => 'production.sqlite3', 'variable' => 'DATABASE_URL', 'url' => 'sqlite3:storage/production.sqlite3'],
        ['from' => 'db/analytics.sqlite3', 'to' => 'production_analytics.sqlite3', 'variable' => 'ANALYTICS_DATABASE_URL', 'url' => 'sqlite3:storage/production_analytics.sqlite3'],
    ]);
});

test('a path that could leave the app or reach the shell is never copied', function (string $file) {
    expect(RailsDatabases::parse("production:\n  adapter: sqlite3\n  database: \"{$file}\"\n")?->moved())->toBe([]);
})->with([
    'a parent folder' => ['../shared/production.sqlite3'],
    'a folder further up' => ['db/../../production.sqlite3'],
    'a hidden folder' => ['.data/production.sqlite3'],
    'a space' => ['db/my production.sqlite3'],
    'a quote' => ["db/it's.sqlite3"],
    'a dollar sign' => ['db/$HOME.sqlite3'],
]);

test('a database the app places itself is left alone', function (string $database) {
    $databases = RailsDatabases::parse("production:\n  adapter: sqlite3\n  {$database}\n");

    expect($databases?->sqlite())->toBeTrue()
        ->and($databases?->unkept())->toBe([]);
})->with([
    'an absolute path' => ['database: /var/lib/shop/production.sqlite3'],
    'a path from the environment' => ['database: <%= ENV["DATABASE_PATH"] %>'],
    'a url' => ['url: <%= ENV["DATABASE_URL"] %>'],
]);

test('a postgresql or mysql app names its engine and needs no sqlite files', function (string $adapter, DatabaseType $engine) {
    $databases = RailsDatabases::parse("production:\n  primary:\n    adapter: {$adapter}\n    database: shop_production\n  cache:\n    adapter: {$adapter}\n    database: shop_cache\n");

    expect($databases?->engine())->toBe($engine)
        ->and($databases?->sqlite())->toBeFalse()
        ->and($databases?->unkept())->toBe([])
        ->and($databases?->urls())->toBe([]);
})->with([
    'postgresql' => ['postgresql', DatabaseType::Postgresql],
    'postgis' => ['postgis', DatabaseType::Postgresql],
    'mysql2' => ['mysql2', DatabaseType::Mysql],
    'trilogy' => ['trilogy', DatabaseType::Mysql],
]);

test('a config whose primary database uses postgresql or mysql says why sqlite would change nothing', function (string $adapter, ?string $refusal) {
    expect(RailsDatabases::parse("production:\n  adapter: {$adapter}\n  database: shop_production\n")?->sqliteRefusal())->toBe($refusal);
})->with([
    'postgresql' => ['postgresql', "config/database.yml uses PostgreSQL in production, so the app wouldn't use SQLite. Pick a PostgreSQL database, or switch config/database.yml to SQLite first."],
    'mysql2' => ['mysql2', "config/database.yml uses MySQL in production, so the app wouldn't use SQLite. Pick a MySQL database, or switch config/database.yml to SQLite first."],
    'sqlite3' => ['sqlite3', null],
    'an adapter from the environment' => ['<%= ENV["DB_ADAPTER"] %>', null],
]);

test('a config coresmith cannot read says nothing about the databases', function (string $yaml) {
    expect(RailsDatabases::parse($yaml))->toBeNull();
})->with([
    'broken yaml' => ["production:\n  adapter: [sqlite3\n"],
    'no production section' => ["development:\n  adapter: sqlite3\n"],
    'a production section that is not a map' => ["production: sqlite3\n"],
]);

test('only names rails can turn into a url setting are kept', function () {
    $databases = RailsDatabases::parse("production:\n  primary:\n    adapter: sqlite3\n  \"bad name\":\n    adapter: sqlite3\n");

    expect($databases?->unkept())->toBe(['primary']);
});

test('the databases keep their order through a column that sorts JSON keys, so the first one stays primary', function () {
    $stored = RailsDatabases::parse("production:\n  main:\n    adapter: sqlite3\n  analytics:\n    adapter: postgresql\n    database: shop_analytics\n")?->toArray() ?? [];
    ksort($stored);
    $stored = array_map(function (array $database): array {
        ksort($database);

        return $database;
    }, $stored);

    expect(RailsDatabases::fromArray($stored)?->sqlite())->toBeTrue()
        ->and(RailsDatabases::fromArray($stored)?->unkept())->toBe(['main']);
});

test('the databases survive being stored on the app and read back', function () {
    $databases = RailsDatabases::parse(RAILS_DATABASES_NO_FILES);

    expect(RailsDatabases::fromArray($databases?->toArray())?->urls())->toBe($databases?->urls())
        ->and(RailsDatabases::fromArray(null))->toBeNull()
        ->and(RailsDatabases::fromArray(['primary' => 'sqlite3']))->toBeNull();
});
