<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Team;
use App\Services\Database\AppDatabaseState;
use App\Services\Database\DjangoSqlite;
use App\Services\Deployment\ReleasePaths;
use App\Services\Deployment\SharedStorage;
use App\Services\Deployment\StartingEnvironment;
use App\Services\Detection\DetectionStore;
use App\Services\Detection\RepositoryAccess;
use App\Services\Detection\RepositoryRead;
use App\Services\Runtime\RepositoryFacts;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\FakeSSHTransport;
use Tests\Support\RepositoryFixture;

beforeEach(fn() => Queue::fake());

function djangoSqliteFacts(string $settings): RepositoryFacts
{
    return new RepositoryFacts(['manage.py' => "os.environ.setdefault('DJANGO_SETTINGS_MODULE', 'shop.settings')\n", 'shop/settings.py' => $settings], complete: true);
}

function djangoSqliteApp(array $stack = ['sqlite_file' => 'db.sqlite3']): Application
{
    return Application::factory()->create(['slug' => 'shop', 'system_user' => 'coresmith-app-shop', 'type' => ApplicationType::Python, 'framework' => 'django', 'directory' => '/', 'stack' => $stack]);
}

function djangoSqliteRelease(): string
{
    return ReleasePaths::ROOT . '/shop/releases/20261019-120000';
}

function djangoSqliteRoot(): string
{
    $root = realpath(sys_get_temp_dir()) . '/coresmith-django-' . Str::lower(Str::random(10));
    File::ensureDirectoryExists($root . '/shop/shared');
    File::ensureDirectoryExists($root . '/shop/releases/20261019-120000');

    return $root;
}

function djangoSqliteRun(string $script, string $root): Process
{
    $process = new Process(['bash', '-c', str_replace(ReleasePaths::ROOT, $root, $script)]);
    $process->run();

    return $process;
}

function djangoSqliteSudo(string $command): string
{
    return str_starts_with($command, 'sudo bash -c ') ? substr(str_replace("'\\''", "'", substr($command, strlen('sudo bash -c '))), 1, -1) : Str::after($command, 'sudo ');
}

function djangoSqliteRows(string $path): array
{
    return (new PDO('sqlite:' . $path))->query('SELECT name FROM products ORDER BY rowid')->fetchAll(PDO::FETCH_COLUMN);
}

function djangoSqliteDatabase(string $path, array $rows): void
{
    $database = new PDO('sqlite:' . $path);
    $database->exec('CREATE TABLE products (name TEXT)');

    foreach ($rows as $row) {
        $database->prepare('INSERT INTO products (name) VALUES (?)')->execute([$row]);
    }
}

test('a django project on its default sqlite settings names the file it keeps', function (string $name) {
    expect(DjangoSqlite::file(djangoSqliteFacts("DATABASES = {\n    'default': {\n        'ENGINE': 'django.db.backends.sqlite3',\n        'NAME': {$name},\n    }\n}\n")))->toBe('db.sqlite3');
})->with([
    'a path under BASE_DIR' => ["BASE_DIR / 'db.sqlite3'"],
    'double quotes' => ['BASE_DIR / "db.sqlite3"'],
    'as a string' => ["str(BASE_DIR / 'db.sqlite3')"],
    'os.path.join' => ["os.path.join(BASE_DIR, 'db.sqlite3')"],
]);

test('a django project whose sqlite file closes the settings entry is found too', function (string $settings) {
    expect(DjangoSqlite::file(djangoSqliteFacts($settings)))->toBe('db.sqlite3');
})->with([
    'on one line' => ["DATABASES = {'default': {'ENGINE': 'django.db.backends.sqlite3', 'NAME': BASE_DIR / 'db.sqlite3'}}\n"],
    'with no comma after it' => ["DATABASES = {\n    'default': {\n        'ENGINE': 'django.db.backends.sqlite3',\n        'NAME': BASE_DIR / 'db.sqlite3'\n    }\n}\n"],
]);

test('a django project that names its database another way is left to its settings', function (string $settings) {
    expect(DjangoSqlite::file(djangoSqliteFacts($settings)))->toBeNull();
})->with([
    'postgresql' => ["DATABASES = {'default': {'ENGINE': 'django.db.backends.postgresql', 'NAME': 'shop'}}\n"],
    'a path from the environment' => ["DATABASES = {'default': {'ENGINE': 'django.db.backends.sqlite3', 'NAME': os.environ['DB_PATH']}}\n"],
    'an absolute path' => ["DATABASES = {'default': {'ENGINE': 'django.db.backends.sqlite3', 'NAME': '/var/lib/shop/db.sqlite3'}}\n"],
    'a file in a folder under BASE_DIR' => ["DATABASES = {'default': {'ENGINE': 'django.db.backends.sqlite3', 'NAME': BASE_DIR / 'data' / 'db.sqlite3'}}\n"],
    'os.path.join with a folder' => ["DATABASES = {'default': {'ENGINE': 'django.db.backends.sqlite3', 'NAME': os.path.join(BASE_DIR, 'data', 'db.sqlite3')}}\n"],
    'no databases at all' => ["DEBUG = False\n"],
]);

test('the read suggests sqlite for a django project on its default settings', function () {
    expect(app(StartingEnvironment::class)->suggestion(RepositoryFixture::facts('django-sqlite')))->toMatchArray(['database' => null, 'sqlite' => true, 'unkept' => []]);
});

test('adding a django project on sqlite keeps the file its settings name, and reads as sqlite', function () {
    $team = Team::factory()->owned()->create();
    $owner = $team->owner->fresh();
    $server = Server::factory()->for($team)->create(['name' => 'web-01']);
    $id = app(DetectionStore::class)->put($owner, $server, RepositoryAccess::public('https://github.com/acme/shop.git'), 'main', '/', new RepositoryRead(RepositoryFixture::facts('django-sqlite')));

    test()->actingAs($owner)->post(route('servers.applications.store', $server), [
        'name' => 'Shop',
        'type' => ApplicationType::Python->value,
        'framework' => 'django',
        'repository_url' => 'https://github.com/acme/shop.git',
        'repository_branch' => 'main',
        'directory' => '/',
        'app_size' => 'small',
        'detection' => $id,
        'database' => 'sqlite',
    ])->assertSessionHasNoErrors();

    $application = Application::query()->where('name', 'Shop')->firstOrFail();

    expect(((array) $application->stack)['sqlite_file'] ?? null)->toBe('db.sqlite3')
        ->and(app(AppDatabaseState::class)->database($application))->toBe('sqlite');
});

test('sqlite is refused for a django project whose sqlite file coresmith cannot find, so nothing claims to keep it', function (bool $read) {
    $team = Team::factory()->owned()->create();
    $owner = $team->owner->fresh();
    $server = Server::factory()->for($team)->create(['name' => 'web-01']);
    $facts = new RepositoryFacts([
        'manage.py' => "os.environ.setdefault('DJANGO_SETTINGS_MODULE', 'shop.settings')\n",
        'requirements.txt' => "Django==6.1.1\n",
        'shop/settings.py' => "DATABASES = {'default': {'ENGINE': 'django.db.backends.sqlite3', 'NAME': BASE_DIR / 'data' / 'db.sqlite3'}}\n",
        'shop/wsgi.py' => "application = get_wsgi_application()\n",
    ], markers: ['manage.py', 'requirements.txt'], complete: true);

    test()->actingAs($owner)->post(route('servers.applications.store', $server), [
        'name' => 'Shop',
        'type' => ApplicationType::Python->value,
        'framework' => 'django',
        'repository_url' => 'https://github.com/acme/shop.git',
        'repository_branch' => 'main',
        'directory' => '/',
        'app_size' => 'small',
        'database' => 'sqlite',
        ...($read ? ['detection' => app(DetectionStore::class)->put($owner, $server, RepositoryAccess::public('https://github.com/acme/shop.git'), 'main', '/', new RepositoryRead($facts))] : []),
    ])->assertSessionHasErrors(['database' => "Coresmith can't tell which SQLite file this project's settings use, so it can't keep it across deploys. Name a file right under BASE_DIR in DATABASES, such as BASE_DIR / 'db.sqlite3', or pick None."]);

    expect(Application::query()->where('name', 'Shop')->exists())->toBeFalse();
})->with(['settings coresmith cannot follow' => [true], 'no read' => [false]]);

test('a django app added before coresmith kept its database switches to sqlite in Edit setup, and is told so', function () {
    $team = Team::factory()->owned()->create();
    $owner = $team->owner->fresh();
    $server = Server::factory()->for($team)->create(['name' => 'web-01']);
    $application = Application::factory()->for($team)->for($server)->create(['name' => 'Shop', 'type' => ApplicationType::Python, 'framework' => 'django', 'repository_url' => 'https://github.com/acme/shop.git', 'repository_branch' => 'main', 'directory' => '/', 'stack' => null]);
    $id = app(DetectionStore::class)->put($owner, $server, RepositoryAccess::public('https://github.com/acme/shop.git'), 'main', '/', new RepositoryRead(RepositoryFixture::facts('django-sqlite')));

    expect(app(AppDatabaseState::class)->database($application))->toBe('none');

    test()->actingAs($owner)->put(route('servers.applications.setup.update', [$server, $application]), [
        'type' => ApplicationType::Python->value,
        'framework' => 'django',
        'repository_url' => 'https://github.com/acme/shop.git',
        'repository_branch' => 'main',
        'directory' => '/',
        'web_directory' => '/',
        'app_size' => 'small',
        'detection' => $id,
        'database' => 'sqlite',
    ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success', 'Saved. Shop now uses SQLite, kept across deploys. Deploy to switch over.');

    expect(DjangoSqlite::kept($application->fresh()))->toBe('db.sqlite3');
});

test('a new read that finds no sqlite file in the settings keeps the file coresmith already keeps', function () {
    $team = Team::factory()->owned()->create();
    $owner = $team->owner->fresh();
    $server = Server::factory()->for($team)->create(['name' => 'web-01']);
    $application = Application::factory()->for($team)->for($server)->create(['name' => 'Shop', 'type' => ApplicationType::Python, 'framework' => 'django', 'repository_url' => 'https://github.com/acme/shop.git', 'repository_branch' => 'main', 'directory' => '/', 'stack' => ['sqlite_file' => 'db.sqlite3']]);
    $facts = new RepositoryFacts([
        'manage.py' => "os.environ.setdefault('DJANGO_SETTINGS_MODULE', 'shop.settings')\n",
        'requirements.txt' => "Django==6.1.1\n",
        'shop/settings.py' => "DATABASES = {'default': {'ENGINE': 'django.db.backends.sqlite3', 'NAME': os.environ['DB_PATH']}}\n",
        'shop/wsgi.py' => "application = get_wsgi_application()\n",
    ], markers: ['manage.py', 'requirements.txt'], complete: true);
    $id = app(DetectionStore::class)->put($owner, $server, RepositoryAccess::public('https://github.com/acme/shop.git'), 'main', '/', new RepositoryRead($facts));

    test()->actingAs($owner)->put(route('servers.applications.setup.update', [$server, $application]), [
        'type' => ApplicationType::Python->value,
        'framework' => 'django',
        'repository_url' => 'https://github.com/acme/shop.git',
        'repository_branch' => 'main',
        'directory' => '/',
        'web_directory' => '/',
        'app_size' => 'small',
        'detection' => $id,
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect(DjangoSqlite::kept($application->fresh()))->toBe('db.sqlite3')
        ->and($application->fresh()->repository_checked_at)->not->toBeNull();
});

test('a django deploy copies the live database into the shared folder once, then links every release to it', function () {
    $root = djangoSqliteRoot();
    $live = $root . '/shop/releases/20261018-090000';
    File::ensureDirectoryExists($live);
    symlink($live, $root . '/shop/current');
    djangoSqliteDatabase($live . '/db.sqlite3', ['kettle', 'teapot']);
    $script = app(SharedStorage::class)->script(djangoSqliteApp(), djangoSqliteRelease());

    try {
        $run = djangoSqliteRun($script, $root);
        $copied = trim((string) file_get_contents($root . '/shop/shared/database/' . SharedStorage::COPIED));
        $again = djangoSqliteRun($script, $root);

        expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
            ->and(app(SharedStorage::class)->seededDatabase($run->getOutput()))->toBeTrue()
            ->and(djangoSqliteRows($root . '/shop/shared/database/db.sqlite3'))->toBe(['kettle', 'teapot'])
            ->and(readlink($root . '/shop/releases/20261019-120000/db.sqlite3'))->toBe($root . '/shop/shared/database/db.sqlite3')
            ->and($copied)->toBe('db.sqlite3')
            ->and($again->getExitCode())->toBe(0, $again->getErrorOutput())
            ->and(file_exists($root . '/shop/shared/database/' . SharedStorage::COPIED))->toBeFalse()
            ->and(app(SharedStorage::class)->seededDatabase($again->getOutput()))->toBeFalse();
    } finally {
        File::deleteDirectory($root);
    }
});

test('a first django deploy keeps the database its release brings, or starts an empty one, in the shared folder', function (bool $committed) {
    $root = djangoSqliteRoot();

    if ($committed) {
        djangoSqliteDatabase($root . '/shop/releases/20261019-120000/db.sqlite3', ['sample']);
    }

    try {
        $run = djangoSqliteRun(app(SharedStorage::class)->script(djangoSqliteApp(), djangoSqliteRelease()), $root);

        expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
            ->and(is_link($root . '/shop/releases/20261019-120000/db.sqlite3'))->toBeTrue()
            ->and($committed ? djangoSqliteRows($root . '/shop/shared/database/db.sqlite3') : filesize($root . '/shop/shared/database/db.sqlite3'))->toBe($committed ? ['sample'] : 0);
    } finally {
        File::deleteDirectory($root);
    }
})->with(['a database in the release' => [true], 'no database yet' => [false]]);

test('a django app whose settings keep no sqlite file links nothing, and rolling back relinks only when there is one', function () {
    expect(app(SharedStorage::class)->script(djangoSqliteApp([]), djangoSqliteRelease()))->not->toContain('shared/database')
        ->and(app(SharedStorage::class)->relinkDatabase(djangoSqliteApp([]), djangoSqliteRelease()))->toBeNull()
        ->and(app(SharedStorage::class)->relinkDatabase(djangoSqliteApp(), djangoSqliteRelease()))->toBe("if [ -f '/var/coresmith/apps/shop/shared/database/db.sqlite3' ] && [ ! -L '/var/coresmith/apps/shop/releases/20261019-120000/db.sqlite3' ]; then ln -sfn '/var/coresmith/apps/shop/shared/database/db.sqlite3' '/var/coresmith/apps/shop/releases/20261019-120000/db.sqlite3' || exit 1; fi");
});

test('a django deploy that copied the live database and failed removes that copy, whatever the file is called', function () {
    $application = djangoSqliteApp(['sqlite_file' => 'app.db']);
    $deployment = Deployment::factory()->for($application)->create(['seeded_shared_database' => true]);
    $transport = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        app(SharedStorage::class)->discard(app(SSHConnectionManager::class)->for($application->server), $deployment);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    $removal = (string) collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'read -r name'));
    $root = djangoSqliteRoot();
    File::ensureDirectoryExists($root . '/shop/shared/database');
    file_put_contents($root . '/shop/shared/database/app.db', 'a copy this deploy made');
    file_put_contents($root . '/shop/shared/database/notes.db', 'listed, but not a database this app keeps');
    file_put_contents($root . '/shop/shared/database/' . SharedStorage::COPIED, "app.db\nnotes.db\n");

    try {
        $run = djangoSqliteRun(djangoSqliteSudo($removal), $root);

        expect($run->getExitCode())->toBe(0, $run->getErrorOutput())
            ->and(array_values(array_diff(scandir($root . '/shop/shared/database') ?: [], ['.', '..'])))->toBe(['notes.db'])
            ->and($deployment->fresh()->seeded_shared_database)->toBeFalse();
    } finally {
        File::deleteDirectory($root);
    }
});

test('a stored file name that could reach the shell is never used', function () {
    expect(DjangoSqlite::kept(djangoSqliteApp(['sqlite_file' => '../db.sqlite3; rm -rf /'])))->toBeNull()
        ->and(DjangoSqlite::kept(djangoSqliteApp()))->toBe('db.sqlite3');
});
