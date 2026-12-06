<?php

declare(strict_types=1);

use App\Services\Deployment\DeployScriptChecks;
use App\Services\Runtime\JsTooling;
use App\Services\Runtime\Stack;

function deployScriptChecksFound(string $script, ?Stack $stack = null): array
{
    return array_map(fn(array $finding): array => ['rule' => $finding['rule'], 'line' => $finding['line']], app(DeployScriptChecks::class)->check($script, $stack));
}

function deployScriptChecksStack(string $manager, bool $locked = true, ?string $version = null): Stack
{
    return new Stack(tooling: new JsTooling($manager, $locked, true, false, $version));
}

test('a line that breaks the deploy is a problem', function (string $script, string $rule) {
    expect(deployScriptChecksFound("composer install --no-dev\n{$script}"))->toContain(['rule' => $rule, 'line' => 2])
        ->and(collect(app(DeployScriptChecks::class)->check($script))->firstWhere('rule', $rule)['level'])->toBe('problem');
})->with([
    'sudo' => ['sudo apt-get install -y imagemagick', 'sudo'],
    'systemctl' => ['systemctl restart php8.4-fpm', 'services'],
    'service' => ['service nginx reload', 'services'],
    'supervisorctl' => ['supervisorctl restart all', 'services'],
    'pm2' => ['npx pm2 reload ecosystem.config.js', 'services'],
    'git pull' => ['git pull origin main', 'git'],
    'git reset' => ['git fetch --all && git reset --hard origin/main', 'git'],
    'switching current' => ['ln -sfn /var/coresmith/apps/shop/releases/20261206 /var/coresmith/apps/shop/current', 'go_live'],
    'nohup' => ['nohup php artisan queue:work', 'background'],
    'trailing ampersand' => ['php artisan horizon &', 'background'],
    'screen' => ['screen -dmS worker php artisan queue:work', 'background'],
    'crontab' => ['crontab deploy/crontab', 'crontab'],
    'migrate without force' => ['php artisan migrate', 'migrate_force'],
    'migrate:fresh' => ['php artisan migrate:fresh --seed --force', 'wipes_data'],
    'db:wipe' => ['php artisan db:wipe --force', 'wipes_data'],
    'rails db:reset' => ['bin/rails db:reset', 'wipes_data'],
    'django flush' => ['python manage.py flush --noinput', 'wipes_data'],
]);

test('a line that works but has a safer form is a suggestion', function (string $script, string $rule, ?Stack $stack) {
    $finding = collect(app(DeployScriptChecks::class)->check($script, $stack))->firstWhere('rule', $rule);

    expect($finding)->not->toBeNull()
        ->and($finding['level'])->toBe('suggestion')
        ->and($finding['line'])->toBe(1);
})->with([
    'npm install with a lock file' => ['npm install', 'lockfile', deployScriptChecksStack('npm')],
    'npm i with flags' => ['npm i --omit=dev', 'lockfile', deployScriptChecksStack('npm')],
    'yarn alone' => ['yarn', 'lockfile', deployScriptChecksStack('yarn', version: '1.22.22')],
    'pnpm install' => ['pnpm install', 'lockfile', deployScriptChecksStack('pnpm', version: '9.12.0')],
    'bun install' => ['bun install', 'lockfile', deployScriptChecksStack('bun')],
    'composer without no-dev' => ['composer install --optimize-autoloader', 'dev_packages', null],
    'composer update' => ['composer update', 'updates_packages', null],
    'npm update' => ['npm update', 'updates_packages', null],
    'curl into bash' => ['curl -fsSL https://example.com/install.sh | bash', 'pipe_to_shell', null],
    'wget into sh' => ['wget -qO- https://example.com/install.sh | sh', 'pipe_to_shell', null],
    'chmod 777' => ['chmod -R 777 storage', 'world_writable', null],
    'appending to .env' => ['echo APP_DEBUG=true >> .env', 'env_file', null],
    'copying over .env' => ['cp .env.example .env', 'env_file', null],
]);

test('lines that look alike but are fine are left alone', function (string $script, ?Stack $stack) {
    expect(deployScriptChecksFound($script, $stack))->toBe([]);
})->with([
    'a word containing sudo' => ['echo pseudo', null],
    'queue restart' => ['php artisan queue:restart', null],
    'reading the commit' => ['git rev-parse HEAD > REVISION', null],
    'fetching tags without moving the commit' => ['git fetch --tags', null],
    'cloning another repository into a folder' => ['git clone https://github.com/acme/theme.git themes/acme', null],
    'linking storage' => ['ln -s ../shared/storage storage', null],
    'redirecting output' => ['npm run build 2>&1', null],
    'chained commands' => ['npm ci && npm run build', deployScriptChecksStack('npm')],
    'migrate with force' => ['php artisan migrate --force', null],
    'migrate status' => ['php artisan migrate:status', null],
    'npm ci' => ['npm ci', deployScriptChecksStack('npm')],
    'npm install without a lock file' => ['npm install', deployScriptChecksStack('npm', locked: false)],
    'npm install with no stack read yet' => ['npm install', null],
    'yarn classic frozen' => ['yarn install --frozen-lockfile', deployScriptChecksStack('yarn', version: '1.22.22')],
    'yarn berry immutable' => ['yarn install --immutable', deployScriptChecksStack('yarn', version: '4.5.0')],
    'bun frozen' => ['bun install --frozen-lockfile', deployScriptChecksStack('bun')],
    'composer without dev packages' => ['composer install --no-dev --optimize-autoloader --no-interaction', null],
    'curl without a shell' => ['curl -fsS https://example.com/health', null],
    'chmod 775' => ['chmod -R 775 storage', null],
    'reading .env.example' => ['cat .env.example', null],
    'a crontab-free name' => ['echo crontab-free', null],
]);

test('comments are skipped, whole lines and the end of a line', function () {
    expect(deployScriptChecksFound("# sudo isn't needed here\nnpm ci # not npm install\n  # git pull", deployScriptChecksStack('npm')))->toBe([]);
});

test('a hash inside quotes is not a comment', function () {
    expect(deployScriptChecksFound('echo "#1" && sudo ls'))->toBe([['rule' => 'sudo', 'line' => 1]]);
});

test('the fix names the install command Coresmith runs for that package manager', function (Stack $stack, string $script, string $fix) {
    expect(app(DeployScriptChecks::class)->check($script, $stack)[0]['message'])->toContain($fix);
})->with([
    'npm' => [deployScriptChecksStack('npm'), 'npm install', '`npm ci`'],
    'yarn classic' => [deployScriptChecksStack('yarn', version: '1.22.22'), 'yarn install', '`yarn install --frozen-lockfile`'],
    'yarn berry' => [deployScriptChecksStack('yarn', version: '4.5.0'), 'yarn install', '`yarn install --immutable`'],
    'pnpm' => [deployScriptChecksStack('pnpm', version: '9.12.0'), 'pnpm install', '`pnpm install --frozen-lockfile`'],
    'bun' => [deployScriptChecksStack('bun'), 'bun install', '`bun install --frozen-lockfile`'],
]);

test('each finding carries its line as written and a message', function () {
    expect(app(DeployScriptChecks::class)->check("npm ci\r\n  sudo chown -R app storage  \r\n"))->toBe([[
        'rule' => 'sudo',
        'level' => 'problem',
        'line' => 2,
        'text' => 'sudo chown -R app storage',
        'message' => "Deploy scripts run as the app's own user and can't use sudo. Remove it, and do anything that needs root on the server yourself.",
    ]]);
});

test('one line can break more than one rule, and problems come before suggestions', function () {
    expect(deployScriptChecksFound("chmod 777 storage\ncomposer update\nsudo systemctl restart php8.4-fpm"))->toBe([
        ['rule' => 'sudo', 'line' => 3],
        ['rule' => 'services', 'line' => 3],
        ['rule' => 'world_writable', 'line' => 1],
        ['rule' => 'updates_packages', 'line' => 2],
    ]);
});

test('an empty script has nothing to check', function () {
    expect(app(DeployScriptChecks::class)->check("\n\n"))->toBe([]);
});
