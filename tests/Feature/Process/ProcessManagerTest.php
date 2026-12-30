<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\PowerState;
use App\Exceptions\UnsafeNameException;
use App\Jobs\SyncApplicationRoute;
use App\Models\Application;
use App\Models\Server;
use App\Services\Deployment\AppAccount;
use App\Services\Php\PhpLimits;
use App\Services\Process\FpmPoolBuilder;
use App\Services\Process\ProcessManager;
use App\Services\Process\SystemdUnitBuilder;
use App\Services\Runtime\AsdfManager;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSSHTransport;

function processManager(): ProcessManager
{
    $asdf = new AsdfManager;

    return new ProcessManager(new SystemdUnitBuilder($asdf), new FpmPoolBuilder($asdf));
}

function processConnection(FakeSSHTransport $transport): SSHConnection
{
    $server = Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu']);

    return (new SSHConnection($server, $transport))->connect();
}

function managedApp(array $attributes = []): Application
{
    return Application::factory()->create(array_merge([
        'slug' => 'my-app',
        'name' => 'My App',
        'system_user' => 'coresmith-app-abcd',
        'type' => ApplicationType::Php,
        'php_version' => '8.5.5',
        'app_size' => 'small',
        'base_port' => 8000,
        'web_directory' => '/public',
        'directory' => '/',
    ], $attributes));
}

function rubyApp(array $attributes = []): Application
{
    return managedApp(['type' => ApplicationType::Ruby, 'framework' => 'rails', 'php_version' => null, 'ruby_version' => '3.3.6', ...$attributes]);
}

test('idle php apps cost no memory because the pool is ondemand', function () {
    $pool = (new FpmPoolBuilder(new AsdfManager))->pool(managedApp());

    expect($pool)->toContain('pm = ondemand')
        ->and($pool)->not->toContain('pm = dynamic')
        ->and($pool)->toContain('pm.process_idle_timeout = 10s');
});

test('the fpm pool restarts workers to contain memory leaks', function () {
    expect((new FpmPoolBuilder(new AsdfManager))->pool(managedApp()))->toContain('pm.max_requests = 500');
});

test('worker count follows the app size', function (string $size, int $children) {
    expect((new FpmPoolBuilder(new AsdfManager))->pool(managedApp(['app_size' => $size])))
        ->toContain('pm.max_children = ' . $children);
})->with([['small', 5], ['medium', 15], ['large', 30]]);

test('the fpm socket is owned by caddy and not world readable', function () {
    $pool = (new FpmPoolBuilder(new AsdfManager))->pool(managedApp());

    expect($pool)->toContain('listen.owner = caddy')
        ->and($pool)->toContain('listen.group = caddy')
        ->and($pool)->toContain('listen.mode = 0660');
});

test('the pool confines php to the app directory and disables process functions', function () {
    $pool = (new FpmPoolBuilder(new AsdfManager))->pool(managedApp());

    expect($pool)->toContain('open_basedir] = /var/coresmith/apps/my-app:/tmp:/opt/asdf-data/installs')
        ->and($pool)->toContain('disable_functions] = exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec,dl,putenv');
});

test('the pool ends a web request at the app\'s limit by the clock, even one waiting on the network', function (?array $limits, string $line) {
    expect((new FpmPoolBuilder(new AsdfManager))->pool(managedApp(['php_limits' => $limits])))->toContain($line);
})->with([
    'the default minute' => [null, 'request_terminate_timeout = 60s'],
    'five minutes' => [['uploads' => 64, 'memory' => 128, 'seconds' => 300, 'reload' => 'deploy'], 'request_terminate_timeout = 300s'],
]);

test('the pool sends the app\'s PHP errors to syslog under its own name', function () {
    $pool = (new FpmPoolBuilder(new AsdfManager))->pool(managedApp());

    expect($pool)->toContain('php_admin_value[error_log] = syslog')
        ->and($pool)->toContain('php_admin_value[syslog.ident] = coresmith-app-my-app-php');
});

test('the pool runs as the app user, never root', function () {
    $pool = (new FpmPoolBuilder(new AsdfManager))->pool(managedApp());

    expect($pool)->toContain('user = coresmith-app-abcd')
        ->and($pool)->toContain('group = coresmith-app-abcd');
});

test('a unit executes the real binary path with no shell wrapper', function () {
    $app = managedApp(['type' => ApplicationType::Js, 'js_runtime' => 'node', 'node_version' => '24.15.0']);
    $unit = (new SystemdUnitBuilder(new AsdfManager))->build($app, 'web', '/opt/asdf-data/installs/nodejs/24.15.0/bin/node server.js');

    expect($unit)->toContain('ExecStart=/opt/asdf-data/installs/nodejs/24.15.0/bin/node server.js')
        ->and($unit)->not->toContain('bash -lc')
        ->and($unit)->not->toContain('/bin/sh -c');
});

test('the js web unit tells next.js which host to bind, since it reads HOSTNAME not HOST', function () {
    $app = managedApp(['type' => ApplicationType::Js, 'js_runtime' => 'node', 'node_version' => '24.15.0']);
    $unit = (new SystemdUnitBuilder(new AsdfManager))->build($app, 'web', '/opt/asdf-data/installs/nodejs/24.15.0/bin/node server.js');

    expect($unit)->toContain('Environment="HOSTNAME=127.0.0.1"');
});

test('a php web unit gets no HOSTNAME environment line', function () {
    $unit = (new SystemdUnitBuilder(new AsdfManager))->build(managedApp(), 'web', '/bin/true');

    expect($unit)->not->toContain('HOSTNAME');
});

test('a unit carries the systemd hardening directives', function (string $directive) {
    $unit = (new SystemdUnitBuilder(new AsdfManager))->build(managedApp(), 'web', '/bin/true');

    expect($unit)->toContain($directive);
})->with([
    'NoNewPrivileges=true',
    'ProtectSystem=strict',
    'ProtectHome=tmpfs',
    'PrivateTmp=true',
    'ProtectKernelTunables=true',
    'ProtectKernelModules=true',
    'ProtectControlGroups=true',
]);

test('a unit reads env from the root owned file rather than embedding secrets', function () {
    $unit = (new SystemdUnitBuilder(new AsdfManager))->build(managedApp(), 'web', '/bin/true');

    expect($unit)->toContain('EnvironmentFile=/etc/coresmith/env/my-app.env');
});

test('memory limits follow the app size', function (string $size, int $max) {
    $unit = (new SystemdUnitBuilder(new AsdfManager))->build(managedApp(['app_size' => $size]), 'web', '/bin/true');

    expect($unit)->toContain("MemoryMax={$max}M");
})->with([['small', 256], ['medium', 512], ['large', 1024], ['custom', 256]]);

test('a unit over its size is killed and restarted rather than throttled', function (string $process, string $command) {
    $unit = (new SystemdUnitBuilder(new AsdfManager))->build(managedApp(), $process, $command);

    expect($unit)->not->toContain('MemoryHigh')
        ->and($unit)->toContain("\nMemoryMax=256M\n")
        ->and($unit)->toContain("\nRestart=always\n");
})->with([
    'web' => ['web', '/bin/true'],
    'worker' => ['queue', 'php artisan queue:work'],
]);

test('no php-fpm unit sets a soft memory limit either', function () {
    expect((new FpmPoolBuilder(new AsdfManager))->unit(managedApp()))->not->toContain('MemoryHigh');
});

test('every unit creates files that others cannot read, so caddy reads them only through the group', function (string $process, string $command) {
    expect((new SystemdUnitBuilder(new AsdfManager))->build(managedApp(), $process, $command))->toContain("\nGroup=coresmith-app-abcd\nUMask=0027\n");
})->with([
    'web' => ['web', '/bin/true'],
    'worker' => ['queue', 'php artisan queue:work'],
]);

test('php-fpm gives its workers the umask from its unit, because a pool has no umask setting and fails to load with one', function () {
    $fpm = new FpmPoolBuilder(new AsdfManager);
    $application = managedApp();

    expect($fpm->unit($application))->toContain("\nUser=root\nUMask=0027\n")
        ->and(strtolower($fpm->pool($application)))->not->toContain('umask');
});

test('a php app has its shared storage handed to caddy when its processes are installed, before systemd reloads', function () {
    $transport = new FakeSSHTransport;
    $application = managedApp();

    processManager()->install(processConnection($transport), $application);

    $commands = $transport->commands();
    $shared = array_search((new AppAccount)->shareStorage($application), $commands, true);

    expect($shared)->not->toBeFalse()
        ->and($shared)->toBeLessThan(array_search('systemctl daemon-reload', $commands, true));
});

test('only a php app has its storage handed to caddy, so a rails app keeps its storage to itself', function (array $attributes) {
    $transport = new FakeSSHTransport;

    processManager()->install(processConnection($transport), managedApp($attributes));

    expect(implode("\n", $transport->commands()))->not->toContain('chmod g+s')
        ->and(implode("\n", $transport->commands()))->not->toContain('/shared/storage');
})->with([
    'rails' => [['type' => ApplicationType::Ruby, 'framework' => 'rails', 'php_version' => null, 'ruby_version' => '3.3.6']],
    'node' => [['type' => ApplicationType::Js, 'js_runtime' => 'node', 'node_version' => '24.15.0', 'php_version' => null]],
    'static' => [['type' => ApplicationType::Static, 'php_version' => null]],
]);

test('every unit of a ruby app runs in production unless the app sets its own environment', function (string $process, string $command) {
    $unit = (new SystemdUnitBuilder(new AsdfManager))->build(rubyApp(), $process, $command);
    $file = strpos($unit, "\nEnvironmentFile=/etc/coresmith/env/my-app.env\n");

    expect($unit)->toContain("Environment=\"RAILS_ENV=production\"\nEnvironment=\"RACK_ENV=production\"\n")
        ->and($file)->not->toBeFalse()
        ->and(strpos($unit, 'Environment="RAILS_ENV=production"'))->toBeLessThan($file)
        ->and(strpos($unit, 'Environment="RACK_ENV=production"'))->toBeLessThan($file);
})->with([
    'web' => ['web', '/opt/asdf-data/installs/ruby/3.3.6/bin/bundle exec puma -b tcp://127.0.0.1:8000'],
    'worker' => ['sidekiq', 'bundle exec sidekiq'],
]);

test('other app types get no rails or rack environment', function (array $attributes, string $process) {
    $unit = (new SystemdUnitBuilder(new AsdfManager))->build(managedApp($attributes), $process, '/bin/true');

    expect($unit)->not->toContain('RAILS_ENV')
        ->and($unit)->not->toContain('RACK_ENV');
})->with([
    'php worker' => [[], 'queue'],
    'js web' => [['type' => ApplicationType::Js, 'js_runtime' => 'node', 'node_version' => '24.15.0', 'php_version' => null], 'web'],
]);

test('puma listens on the loopback address only, so the app is reached through caddy', function () {
    expect((new SystemdUnitBuilder(new AsdfManager))->webCommand(rubyApp(['base_port' => 8030])))
        ->toBe('/opt/asdf-data/installs/ruby/3.3.6/bin/bundle exec puma -b tcp://127.0.0.1:8030');
});

test('a php app installs an fpm pool and unit', function () {
    $transport = new FakeSSHTransport;

    processManager()->install(processConnection($transport), managedApp());

    $uploads = $transport->uploads();

    expect($uploads)->toHaveKey('/etc/php-fpm.d/coresmith-app-my-app.conf')
        ->and($uploads)->toHaveKey('/etc/systemd/system/coresmith-app-my-app-fpm.service')
        ->and(implode("\n", $transport->commands()))->toContain('systemctl daemon-reload');
});

test('a php app gets its PHP limits file in its own folder when its processes are installed', function () {
    $transport = new FakeSSHTransport;
    $app = managedApp();

    processManager()->install(processConnection($transport), $app);

    expect($transport->uploads())->toHaveKey('/etc/coresmith-php/my-app/coresmith.ini')
        ->and($transport->uploads()['/etc/coresmith-php/my-app/coresmith.ini'])->toBe(PhpLimits::for($app)->ini())
        ->and($transport->commands())->toContain("install -d -m 0755 '/etc/coresmith-php' '/etc/coresmith-php/my-app'")
        ->and($transport->commands())->toContain("chmod 0644 '/etc/coresmith-php/my-app/coresmith.ini'")
        ->and($app->fresh()->php_written_at)->not->toBeNull();
});

test('every PHP process of the app finds its limits file, and other stacks get none', function () {
    $asdf = new AsdfManager;
    $php = managedApp();
    $line = 'Environment="PHP_INI_SCAN_DIR=:/etc/coresmith-php/my-app"';

    expect((new FpmPoolBuilder($asdf))->unit($php))->toContain($line)
        ->and((new SystemdUnitBuilder($asdf))->build($php, 'queue', 'php artisan queue:work'))->toContain($line)
        ->and((new SystemdUnitBuilder($asdf))->build(rubyApp(['slug' => 'my-ruby-app']), 'web', 'bundle exec puma'))->not->toContain('PHP_INI_SCAN_DIR');
});

test('removing a php app\'s processes removes its PHP limits folder', function () {
    $transport = new FakeSSHTransport;

    processManager()->uninstall(processConnection($transport), managedApp());

    expect($transport->commands())->toContain("rm -rf '/etc/coresmith-php/my-app'");
});

test('a js app installs a web unit rather than an fpm pool', function () {
    $transport = new FakeSSHTransport;
    $app = managedApp(['type' => ApplicationType::Js, 'js_runtime' => 'bun', 'bun_version' => '1.4.2']);

    processManager()->install(processConnection($transport), $app);

    $uploads = $transport->uploads();

    expect($uploads)->toHaveKey('/etc/systemd/system/coresmith-app-my-app-web.service')
        ->and($uploads)->not->toHaveKey('/etc/php-fpm.d/coresmith-app-my-app.conf')
        ->and($uploads)->not->toHaveKey('/etc/coresmith-php/my-app/coresmith.ini');
});

test('an app with no web process retires a web unit left from a server stack it ran before, ahead of the reload', function (array $attributes) {
    $transport = new FakeSSHTransport;

    processManager()->install(processConnection($transport), managedApp($attributes));

    $commands = $transport->commands();
    $retire = array_key_first(array_filter($commands, fn(string $command): bool => str_contains($command, "systemctl disable --now 'coresmith-app-my-app-web'")));

    expect($transport->uploads())->not->toHaveKey('/etc/systemd/system/coresmith-app-my-app-web.service')
        ->and($retire)->not->toBeNull()
        ->and($commands[$retire])->toContain("rm -f '/etc/systemd/system/coresmith-app-my-app-web.service'")
        ->and($retire)->toBeLessThan(array_search('systemctl daemon-reload', $commands, true));
})->with([
    'react' => [['type' => ApplicationType::Js, 'framework' => 'react', 'php_version' => null, 'js_runtime' => 'node', 'node_version' => '24.11.1', 'web_directory' => '/dist']],
    'static' => [['type' => ApplicationType::Static, 'php_version' => null]],
    'php' => [[]],
]);

test('an app that runs a web process keeps its web unit', function () {
    $transport = new FakeSSHTransport;

    processManager()->install(processConnection($transport), managedApp(['type' => ApplicationType::Js, 'framework' => 'nextjs', 'php_version' => null, 'js_runtime' => 'node', 'node_version' => '24.11.1']));

    expect(implode("\n", $transport->commands()))->not->toContain("systemctl disable --now 'coresmith-app-my-app-web'");
});

test('a worker command finds its binary through the unit PATH, so it follows the live release', function (string $stored, string $execStart) {
    $unit = (new SystemdUnitBuilder(new AsdfManager))->build(managedApp(), 'queue', $stored);

    expect($unit)->toContain("\nExecStart={$execStart}\n");
})->with([
    'a bare command' => ['php artisan horizon', '/usr/bin/env php artisan horizon'],
    'the system php of an older toggle' => ['/usr/bin/php artisan queue:work --sleep=3', '/usr/bin/env php artisan queue:work --sleep=3'],
    'a php binary pinned by an older toggle' => ['/opt/asdf-data/installs/php/8.4.20/bin/php artisan queue:work --tries=3', '/usr/bin/env php artisan queue:work --tries=3'],
    'a bundler pinned by an older toggle' => ['/opt/asdf-data/installs/ruby/3.4.1/bin/bundle exec sidekiq', '/usr/bin/env bundle exec sidekiq'],
    'any other absolute path' => ['/bin/queue-work', '/bin/queue-work'],
    'a php path that is not the system php' => ['/usr/bin/php8.3 artisan queue:work', '/usr/bin/php8.3 artisan queue:work'],
]);

test('a blank worker command is refused, since it would print the unit environment to the log', function (string $command) {
    (new SystemdUnitBuilder(new AsdfManager))->build(managedApp(), 'queue', $command);
})->with([
    'empty' => [''],
    'whitespace only' => ["  \t "],
])->throws(UnsafeNameException::class);

test('the web command keeps the absolute binary it was built with', function () {
    $app = managedApp(['type' => ApplicationType::Js, 'js_runtime' => 'bun', 'bun_version' => '1.4.2']);

    expect((new SystemdUnitBuilder(new AsdfManager))->build($app, 'web', '/opt/asdf-data/installs/bun/1.4.2/bin/bun server.js'))
        ->toContain("\nExecStart=/opt/asdf-data/installs/bun/1.4.2/bin/bun server.js\n");
});

test('declared worker processes each get their own unit', function () {
    $transport = new FakeSSHTransport;
    $app = managedApp(['processes' => [['name' => 'worker', 'command' => '/bin/queue-work']]]);

    processManager()->install(processConnection($transport), $app);

    expect($transport->uploads())->toHaveKey('/etc/systemd/system/coresmith-app-my-app-worker.service');
});

test('sleeping stops every unit and records the state', function () {
    $transport = new FakeSSHTransport;
    $app = managedApp();

    processManager()->sleep(processConnection($transport), $app);

    expect(implode("\n", $transport->commands()))->toContain("systemctl stop 'coresmith-app-my-app-fpm'")
        ->and($app->fresh()->power_state)->toBe(PowerState::Sleeping);
});

test('waking starts every unit and records the request time', function () {
    $transport = new FakeSSHTransport;
    $app = managedApp(['power_state' => PowerState::Sleeping]);

    processManager()->wake(processConnection($transport), $app);

    expect(implode("\n", $transport->commands()))->toContain("systemctl enable --now 'coresmith-app-my-app-fpm'")
        ->and($app->fresh()->power_state)->toBe(PowerState::Active)
        ->and($app->fresh()->last_request_at)->not->toBeNull();
});

test('uninstalling disables and deletes each unit by its name, deletes the php-fpm pool, reloads systemd, then stops rotating the logs', function () {
    $transport = new FakeSSHTransport;
    $app = managedApp(['power_state' => PowerState::Active, 'processes' => [['name' => 'queue', 'command' => 'php artisan queue:work']]]);

    processManager()->uninstall(processConnection($transport), $app);

    expect($transport->commands())->toBe([
        "rm -f '/var/lib/coresmith-wake/my-app'",
        "systemctl disable --now 'coresmith-app-my-app-fpm' || true",
        "rm -f '/etc/systemd/system/coresmith-app-my-app-fpm.service'",
        "systemctl disable --now 'coresmith-app-my-app-queue' || true",
        "rm -f '/etc/systemd/system/coresmith-app-my-app-queue.service'",
        "rm -f '/etc/php-fpm.d/coresmith-app-my-app.conf'",
        "rm -rf '/etc/coresmith-php/my-app'",
        'systemctl daemon-reload',
        "rm -f '/etc/logrotate.d/coresmith-app-my-app'",
    ])
        ->and($app->fresh()->power_state)->toBe(PowerState::Stopped);
});

function processArmFile(FakeSSHTransport $transport): ?string
{
    $command = collect($transport->commands())->first(fn(string $command): bool => str_starts_with($command, 'bash -c ') && str_contains($command, 'coresmith-wake'));

    return $command !== null && preg_match("/'([A-Za-z0-9+\/=]+)'\z/", $command, $found) === 1 ? base64_decode($found[1], true) : null;
}

function processArmIndex(FakeSSHTransport $transport): int|false
{
    return collect($transport->commands())->search(fn(string $command): bool => str_starts_with($command, 'bash -c ') && str_contains($command, 'coresmith-wake'));
}

test('resting stops every unit, clears a php-fpm socket nothing is serving and arms the app, in that order', function () {
    $transport = new FakeSSHTransport;
    $app = managedApp(['processes' => [['name' => 'queue', 'command' => 'php artisan queue:work']]]);

    processManager()->rest(processConnection($transport), $app);
    $commands = $transport->commands();

    expect(array_slice($commands, 0, 3))->toBe([
        "systemctl stop 'coresmith-app-my-app-fpm'",
        "systemctl stop 'coresmith-app-my-app-queue'",
        "systemctl is-active --quiet 'coresmith-app-my-app-fpm' || rm -f '/var/run/php/coresmith-app-my-app-fpm.sock'",
    ])
        ->and(processArmIndex($transport))->toBe(3)
        ->and(processArmFile($transport))->toBe("unit coresmith-app-my-app-fpm\nunit coresmith-app-my-app-queue\nsocket /var/run/php/coresmith-app-my-app-fpm.sock\n")
        ->and($app->fresh()->power_state)->toBe(PowerState::Sleeping);
});

test('resting a sleeping app disarms it before anything stops, so a visit cannot start what is being stopped', function () {
    $transport = new FakeSSHTransport;

    processManager()->rest(processConnection($transport), managedApp(['power_state' => PowerState::Sleeping]));

    expect($transport->commands()[0])->toBe("rm -f '/var/lib/coresmith-wake/my-app'")
        ->and($transport->commands()[1])->toBe("systemctl stop 'coresmith-app-my-app-fpm'")
        ->and(processArmIndex($transport))->toBe(3);
});

test('sleeping stops the app and reroutes it before arming it, so the starting page covers the gap', function () {
    Queue::fake();
    $transport = new FakeSSHTransport;
    $routedBeforeArming = null;
    $transport->onCommand('coresmith-wake', function () use (&$routedBeforeArming): void {
        $routedBeforeArming ??= Queue::pushed(SyncApplicationRoute::class)->isNotEmpty();
    });
    $app = managedApp();

    processManager()->sleep(processConnection($transport), $app);

    expect(processArmIndex($transport))->not->toBeFalse()
        ->and($routedBeforeArming)->toBeTrue()
        ->and($app->fresh()->power_state)->toBe(PowerState::Sleeping);
});

test('a sleep that cannot arm the app still sleeps', function () {
    Queue::fake();
    $transport = (new FakeSSHTransport)->respondTo('coresmith-wake', "no group caddy\n", 1);
    $app = managedApp();

    processManager()->sleep(processConnection($transport), $app);

    expect($app->fresh()->power_state)->toBe(PowerState::Sleeping);
    Queue::assertPushed(SyncApplicationRoute::class);
});

test('the arm file waits for the web port of a web process', function () {
    $transport = new FakeSSHTransport;

    processManager()->rest(processConnection($transport), rubyApp());

    expect(processArmFile($transport))->toContain("unit coresmith-app-my-app-web\n")
        ->toContain("port 8000\n")
        ->not->toContain('socket ');
});

test('starting disarms the app before its units start, whatever state the page saved first', function (PowerState $state) {
    $transport = new FakeSSHTransport;

    processManager()->start(processConnection($transport), managedApp(['power_state' => $state]));

    expect($transport->commands())->toBe([
        "rm -f '/var/lib/coresmith-wake/my-app'",
        "systemctl enable --now 'coresmith-app-my-app-fpm'",
    ]);
})->with([PowerState::Sleeping, PowerState::Active, PowerState::Stopped]);

test('stopping for good disarms the app before its units stop, whatever state the page saved first, and going to sleep leaves the arm to rest', function (PowerState $from, PowerState $to, bool $disarms) {
    $transport = new FakeSSHTransport;

    processManager()->stop(processConnection($transport), managedApp(['power_state' => $from]), $to);

    expect($transport->commands()[0] === "rm -f '/var/lib/coresmith-wake/my-app'")->toBe($disarms)
        ->and(in_array("rm -f '/var/lib/coresmith-wake/my-app'", $transport->commands(), true))->toBe($disarms);
})->with([
    'sleeping, then stopped' => [PowerState::Sleeping, PowerState::Stopped, true],
    'awake, then stopped' => [PowerState::Active, PowerState::Stopped, true],
    'already saved as stopped' => [PowerState::Stopped, PowerState::Stopped, true],
    'going to sleep' => [PowerState::Active, PowerState::Sleeping, false],
]);

test('holding a sleeping app disarms it, then stops whatever a visit started, and keeps it asleep and unarmed', function () {
    $transport = new FakeSSHTransport;
    $app = managedApp(['power_state' => PowerState::Sleeping]);

    processManager()->hold(processConnection($transport), $app);

    expect($transport->commands())->toBe([
        "rm -f '/var/lib/coresmith-wake/my-app'",
        "systemctl stop 'coresmith-app-my-app-fpm'",
    ])
        ->and($app->fresh()->power_state)->toBe(PowerState::Sleeping);
});

test('removing units from a sleeping app disarms it first, so a visit cannot start a unit that is going', function (PowerState $state, bool $disarms) {
    $transport = new FakeSSHTransport;

    processManager()->removeUnits(processConnection($transport), managedApp(['power_state' => $state]), ['queue']);

    expect($transport->commands()[0] === "rm -f '/var/lib/coresmith-wake/my-app'")->toBe($disarms)
        ->and($transport->commands())->toContain("systemctl disable --now 'coresmith-app-my-app-queue' || true");
})->with([
    'sleeping' => [PowerState::Sleeping, true],
    'awake' => [PowerState::Active, false],
]);

test('installing arms a sleeping app again and leaves an awake one alone', function (PowerState $state, bool $arms) {
    $transport = new FakeSSHTransport;

    processManager()->install(processConnection($transport), managedApp(['power_state' => $state]));

    expect(processArmIndex($transport) !== false)->toBe($arms);
})->with([
    'sleeping' => [PowerState::Sleeping, true],
    'awake' => [PowerState::Active, false],
]);

test('stopping is distinct from sleeping', function () {
    $transport = new FakeSSHTransport;
    $app = managedApp();

    processManager()->stop(processConnection($transport), $app);

    expect($app->fresh()->power_state)->toBe(PowerState::Stopped);
});

test('a static app has no processes to manage', function () {
    $app = managedApp(['type' => ApplicationType::Static, 'php_version' => null]);

    expect(processManager()->unitNames($app))->toBe([]);
});

test('a unit can write to its own home and nobody else\'s', function () {
    $unit = (new SystemdUnitBuilder(new AsdfManager))->build(managedApp(), 'web', '/bin/true');

    expect($unit)->toContain('ProtectHome=tmpfs')
        ->and($unit)->toContain('BindPaths=-/home/coresmith-app-abcd')
        ->and($unit)->toContain('Environment="HOME=/home/coresmith-app-abcd"');
});

test('a unit for an app in a folder of a monorepo starts in that folder', function () {
    $unit = (new SystemdUnitBuilder(new AsdfManager))->build(managedApp(['directory' => 'apps/web']), 'web', '/bin/true');

    expect($unit)->toContain('WorkingDirectory=/var/coresmith/apps/my-app/current/apps/web');
});

test('php gets the app environment, because the fpm unit reads the file and the pool keeps it', function () {
    $fpm = new FpmPoolBuilder(new AsdfManager);
    $application = managedApp();

    expect($fpm->unit($application))->toContain('EnvironmentFile=/etc/coresmith/env/my-app.env')
        ->and($fpm->pool($application))->toContain("\nclear_env = no\n");
});

test('a restart that fails is left for the start check to explain, instead of stopping at its exit code', function () {
    $transport = (new FakeSSHTransport)->respondTo("systemctl restart 'coresmith-app-my-app-web'", 'Job failed', 1);
    $application = managedApp(['type' => ApplicationType::Js, 'js_runtime' => 'node', 'node_version' => '24.15.0']);

    processManager()->refresh(processConnection($transport), $application);

    expect($transport->commands())->toContain("systemctl restart 'coresmith-app-my-app-web'");
});

test('php-fpm logs to the journal, because the runtime folder is read only to its unit', function () {
    $pool = (new FpmPoolBuilder(new AsdfManager))->pool(managedApp());

    expect($pool)->toStartWith("[global]\nerror_log = syslog\nsyslog.ident = coresmith-app-my-app-fpm\n\n[coresmith-app-my-app]\n");
});

test("on Coresmith's own machine an app's processes and its PHP-FPM run in the apps slice, out of sight of Coresmith", function () {
    $server = Server::factory()->create(['runs_coresmith' => true, 'meta' => ['systemd' => 255]]);
    $app = managedApp(['server_id' => $server->id]);
    $sandbox = "Slice=coresmith-apps.slice\nInaccessiblePaths=-/opt/coresmith -/var/lib/coresmith -/var/lib/coresmith-this-machine -/etc/caddy -/run/caddy-admin -/var/log/coresmith-install.log -/var/log/coresmith-horizon.log -/var/log/coresmith-reverb.log -/var/log/coresmith-fpm-error.log\nProtectProc=invisible\n\n[Install]";

    expect((new SystemdUnitBuilder(new AsdfManager))->build($app, 'web', '/bin/true'))->toContain("ProtectControlGroups=true\n{$sandbox}")
        ->and((new FpmPoolBuilder(new AsdfManager))->unit($app))->toContain("PrivateTmp=true\n{$sandbox}");
});

test("on every other server an app's units stay exactly as they were", function () {
    $app = managedApp();
    $unit = (new SystemdUnitBuilder(new AsdfManager))->build($app, 'web', '/bin/true');
    $fpm = (new FpmPoolBuilder(new AsdfManager))->unit($app);

    foreach ([$unit, $fpm] as $text) {
        expect($text)->not->toContain('Slice=')
            ->not->toContain('InaccessiblePaths=')
            ->not->toContain('ProtectProc=');
    }

    expect($unit)->toContain("ProtectControlGroups=true\n\n[Install]")
        ->and($fpm)->toContain("PrivateTmp=true\n\n[Install]");
});

test("the pool fills \$_ENV from the app's environment too, so apps that read it with phpdotenv get Coresmith's values", function () {
    expect((new FpmPoolBuilder(new AsdfManager))->pool(managedApp()))->toContain('php_admin_value[variables_order] = EGPCS');
});
