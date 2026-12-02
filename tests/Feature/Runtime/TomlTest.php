<?php

declare(strict_types=1);

use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\Toml;

test('a table gives its keys with strings decoded, from either kind of quote', function () {
    $document = <<<'TOML'
    name = "top"

    [project]
    name = "shop"
    requires-python = '>=3.11'
    description = "A \"quoted\" shop\tand a tab"
    version = 1

    [tool.ruff]
    line-length = 100
    TOML;

    expect(Toml::table($document, 'project'))->toBe([
        'name' => 'shop',
        'requires-python' => '>=3.11',
        'description' => "A \"quoted\" shop\tand a tab",
        'version' => '1',
    ])->and(Toml::table($document, ''))->toBe(['name' => 'top']);
});

test('arrays of strings span lines, keep their order and ignore comments and trailing commas', function () {
    $document = <<<'TOML'
    [project]
    dependencies = [
        "django>=5.1", # the framework
        'gunicorn',
        "psycopg[binary]>=3.2",
    ]
    TOML;

    expect(Toml::table($document, 'project')['dependencies'])->toBe(['django>=5.1', 'gunicorn', 'psycopg[binary]>=3.2']);
});

test('dotted and quoted table names match their plain spelling', function () {
    $document = <<<'TOML'
    [ tool . "poetry" . dependencies ]
    python = "^3.12"
    "django" = { version = "^5.1", extras = ["argon2"] }
    celery = {version="^5.4"}  # workers

    [[tool.poetry.source]]
    name = "private"
    TOML;

    expect(Toml::table($document, 'tool.poetry.dependencies'))->toBe([
        'python' => '^3.12',
        'django' => '{ version = "^5.1", extras = ["argon2"] }',
        'celery' => '{version="^5.4"}',
    ]);
});

test('a sub-table is a table of its own', function () {
    $document = "[project]\nname = \"shop\"\n[tool.uv]\ndev-dependencies = []\n[project.scripts]\nshop = \"shop:main\"\n";

    expect(Toml::table($document, 'project'))->toBe(['name' => 'shop'])
        ->and(Toml::table($document, 'project.scripts'))->toBe(['shop' => 'shop:main']);
});

test('a broken document gives what was read before it broke, and never throws', function () {
    expect(Toml::table("[project]\nname = \"shop\"\nrequires-python = \">=3.11", 'project'))->toBe(['name' => 'shop'])
        ->and(Toml::table("[project\nname = 'x'", 'project'))->toBe([])
        ->and(Toml::table('', 'project'))->toBe([]);
});

test('repository facts read a table from a TOML file they hold', function () {
    $facts = new RepositoryFacts(['pyproject.toml' => "[project]\nrequires-python = \">=3.12\"\n"], complete: true);

    expect($facts->toml('pyproject.toml', 'project'))->toBe(['requires-python' => '>=3.12'])
        ->and($facts->toml('missing.toml', 'project'))->toBe([]);
});

test('an array of tables gives each of its entries in order, and nothing from tables around them', function () {
    $document = <<<'TOML'
    [package]
    name = "shop"

    [[bin]]
    name = "shop"
    path = "src/main.rs"

    [[bin]]
    name = "worker"
    path = 'src/bin/worker.rs'

    [[example]]
    name = "demo"

    [dependencies]
    axum = "0.8"
    TOML;

    expect(Toml::tables($document, 'bin'))->toBe([['name' => 'shop', 'path' => 'src/main.rs'], ['name' => 'worker', 'path' => 'src/bin/worker.rs']])
        ->and(Toml::tables($document, 'example'))->toBe([['name' => 'demo']])
        ->and(Toml::tables($document, 'test'))->toBe([])
        ->and(Toml::table($document, 'dependencies'))->toBe(['axum' => '0.8']);
});

test('the headers of a document name every table once, in order, dependencies given tables of their own included', function () {
    $document = "[package]\nname = \"shop\"\n[[bin]]\nname = \"a\"\n[[bin]]\nname = \"b\"\n[dependencies]\naxum = \"0.8\"\n[dependencies.sqlx]\nversion = \"0.9\"\n[ target . 'cfg(unix)' . dependencies ]\nlibc = \"0.2\"\n";

    expect(Toml::headers($document))->toBe(['package', 'bin', 'dependencies', 'dependencies.sqlx', 'target.cfg(unix).dependencies'])
        ->and(Toml::table($document, 'dependencies.sqlx'))->toBe(['version' => '0.9'])
        ->and(Toml::headers(''))->toBe([]);
});

test('an inline table gives its keys, with strings, lists and bare values, and anything else gives nothing', function () {
    $document = "[dependencies]\ntokio = { version = \"1\", features = [\"macros\", 'rt-multi-thread'] }\nshop-core = {path=\"../core\",default-features=false}\nlaravel-rust = { git = \"https://github.com/laravel/rust-framework\", branch = \"0.x\" }\n";
    $dependencies = Toml::table($document, 'dependencies');

    expect(Toml::inline($dependencies['tokio']))->toBe(['version' => '1', 'features' => ['macros', 'rt-multi-thread']])
        ->and(Toml::inline($dependencies['shop-core']))->toBe(['path' => '../core', 'default-features' => 'false'])
        ->and(Toml::inline($dependencies['laravel-rust']))->toBe(['git' => 'https://github.com/laravel/rust-framework', 'branch' => '0.x'])
        ->and(Toml::inline('"1.0"'))->toBe([])
        ->and(Toml::inline('{'))->toBe([])
        ->and(Toml::inline('{}'))->toBe([]);
});
