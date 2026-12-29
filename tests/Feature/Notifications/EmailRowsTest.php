<?php

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Enums\MonitorKind;
use App\Enums\PowerState;
use App\Models\AppCheckDay;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Notifications\Mail\Bar;
use App\Notifications\Mail\Fill;
use App\Notifications\Mail\Rows\CloudTaskSteps;
use App\Notifications\Mail\Rows\DeploySteps;
use App\Notifications\Mail\Rows\ProvisioningSteps;
use App\Notifications\Mail\Rows\Reading;
use App\Notifications\Mail\Rows\RestoreSteps;
use App\Notifications\Mail\Rows\Switches;
use App\Notifications\Mail\Rows\TrialDays;
use App\Notifications\Mail\Rows\UpdateSteps;
use App\Notifications\Mail\Rows\UptimeDays;
use App\Notifications\Mail\Step;
use App\Services\Cloud\Tasks\CloudTask;
use App\Services\Monitors\MonitorLimit;
use Carbon\CarbonImmutable;

/**
 * @param  list<Step>  $steps
 * @return list<string>
 */
function emailRowsWords(array $steps): array
{
    return array_map(fn(Step $step): string => "{$step->label}: {$step->status}", $steps);
}

/**
 * @param  list<Fill>  $fills
 */
function emailRowsFills(array $fills): string
{
    return collect($fills)
        ->chunkWhile(fn(Fill $fill, int $key, $chunk): bool => $chunk->last() === $fill)
        ->map(fn($chunk): string => $chunk->count() . ' ' . $chunk->first()->value)
        ->implode(', ');
}

/**
 * @param  list<Step>  $steps
 */
function emailRowsStepFills(array $steps): string
{
    return emailRowsFills(array_map(fn(Step $step): Fill => $step->fill, $steps));
}

function emailRowsDeploy(string $log): Deployment
{
    return Deployment::factory()->for(Application::factory())->create(['status' => DeploymentStatus::Failed, 'log' => $log]);
}

test('a failed deploy shows each step with how long it took', function () {
    $steps = DeploySteps::of(emailRowsDeploy(implode("\n", [
        '[14:02:01] clone: fetching main',
        '[14:02:12] deps: composer install',
        '[14:02:58] build: npm run build',
        '[14:03:25] deploy failed. the current release is untouched.',
    ])));

    expect(emailRowsWords($steps))->toBe([
        'Clone release: Done in 11s',
        'Install dependencies: Done in 46s',
        'Build assets: Failed after 27s',
        'Run migrations: Skipped',
        'Health check: Skipped',
        'Go live: Skipped',
    ])->and(emailRowsStepFills($steps))->toBe('2 success, 1 danger, 3 empty');
});

test('a deploy that went live and then lost its processes ends on the step that failed', function () {
    $deployment = emailRowsDeploy(implode("\n", [
        '[14:02:01] clone: fetching main',
        '[14:02:12] deps: composer install',
        '[14:02:58] build: npm run build',
        '[14:03:25] migrate: php artisan migrate',
        '[14:03:27] health: checking the new release',
        '[14:03:28] swap: going live',
        '[14:03:29] watch: keeping an eye on the processes for 20 seconds',
        '[14:03:49] deploy failed after the symlink swap. releases/20261210140201 is live, check its processes.',
    ]));
    $deployment->forceFill(['start_failed' => true])->save();
    $steps = DeploySteps::of($deployment);

    expect(emailRowsWords($steps))->toBe([
        'Clone release: Done in 11s',
        'Install dependencies: Done in 46s',
        'Build assets: Done in 27s',
        'Run migrations: Done in 2s',
        'Health check: Done in 1s',
        'Go live: Done',
        'Processes: Failed',
    ])->and(emailRowsStepFills($steps))->toBe('6 success, 1 danger');
});

test('a deploy that went live and then failed at something else does not blame its processes', function () {
    $deployment = emailRowsDeploy(implode("\n", [
        '[14:02:01] clone: fetching main',
        '[14:02:12] deps: composer install',
        '[14:02:58] build: npm run build',
        '[14:03:25] migrate: php artisan migrate',
        '[14:03:27] health: checking the new release',
        '[14:03:28] swap: going live',
        '[14:03:29] watch: starting coresmith-app-shop-web',
        'curl: (7) Failed to connect to localhost port 2019',
        '[14:03:31] deploy failed after the symlink swap. releases/20261210140201 is live, check its processes.',
    ]));

    expect(emailRowsWords(array_slice(DeploySteps::of($deployment), -2)))->toBe(['Go live: Done', 'Finish up: Failed']);
});

test('a deploy script that prints its own times still ends on the script that failed', function () {
    $deployment = emailRowsDeploy(implode("\n", [
        '[14:02:01] clone: fetching main',
        '[14:02:12] deps: runtimes installed',
        '[14:02:20] script: running your deploy script',
        '[14:02:22] building: assets',
        'npm error code ELIFECYCLE',
        '[14:02:30] deploy failed. the current release is untouched.',
    ]));

    expect(emailRowsWords(DeploySteps::of($deployment)))->toBe([
        'Clone release: Done in 11s',
        'Install runtimes: Done in 8s',
        'Deploy script: Failed after 10s',
        'Health check: Skipped',
        'Go live: Skipped',
    ]);
});

test('a deploy that stopped before its first step has no steps to show', function () {
    expect(DeploySteps::of(emailRowsDeploy("The server didn't answer.")))->toBe([]);
});

test('stopped provisioning shows the eight phases, with times from its log', function () {
    $server = Server::factory()->create(['provisioning_log' => implode("\n", [
        '[11:00:00] phase 1 of 8, Operating system: started',
        '[11:00:04] phase 1 of 8, Operating system: done',
        '[11:00:04] phase 2 of 8, Base system: started',
        '[11:01:16] phase 2 of 8, Base system: done',
        '[11:01:16] phase 3 of 8, Runtimes: started',
        '[11:03:20] phase 3 of 8, Runtimes: failed. The mirror did not answer.',
        'E: Unable to fetch some archives',
    ])]);

    $steps = ProvisioningSteps::of($server, 3);

    expect(emailRowsWords($steps))->toBe([
        'Operating system: Done in 4s',
        'Base system: Done in 1m 12s',
        'Runtimes: Failed after 2m 04s',
        'Directories: Not run',
        'Web server: Not run',
        'Firewall: Not run',
        'Hardening: Not run',
        'Verification: Not run',
    ])->and(emailRowsStepFills($steps))->toBe('2 success, 1 danger, 5 empty');
});

test('a server that is ready shows every phase done, a retried phase with the time of its last run', function () {
    $server = Server::factory()->create(['provisioning_log' => implode("\n", [
        '[23:59:30] phase 1 of 8, Operating system: started',
        '[23:59:50] phase 1 of 8, Operating system: failed. No answer.',
        '[23:59:55] phase 1 of 8, Operating system: started',
        '[00:00:05] phase 1 of 8, Operating system: done',
        '[00:01:00] phase 1 of 8, Operating system: already done, skipped',
    ])]);

    $steps = ProvisioningSteps::of($server);

    expect($steps[0])->toEqual(Step::done('Operating system', '10s'))
        ->and($steps[7])->toEqual(Step::done('Verification'))
        ->and(emailRowsStepFills($steps))->toBe('8 success');
});

test('a restore shows the steps it took and how each one ended', function (array $states, array $words) {
    expect(emailRowsWords(RestoreSteps::of($states)))->toBe($words);
})->with([
    'restored, with apps to stop' => [['backing_up' => 'done', 'copying' => 'done', 'stopping' => 'done', 'restoring' => 'done', 'starting' => 'done'], ['Back up first: Done', 'Get the backup: Done', 'Stop apps: Done', 'Restore: Done', 'Start apps: Done']],
    'restored, with no app to stop' => [['backing_up' => 'done', 'copying' => 'done', 'restoring' => 'done'], ['Back up first: Done', 'Get the backup: Done', 'Restore: Done']],
    'restored, but an app stayed down' => [['starting' => 'failed', 'copying' => 'done', 'stopping' => 'done', 'backing_up' => 'done', 'restoring' => 'done'], ['Back up first: Done', 'Get the backup: Done', 'Stop apps: Done', 'Restore: Done', 'Start apps: Failed']],
    'no backup to restore' => [['backing_up' => 'done', 'copying' => 'failed'], ['Back up first: Done', 'Get the backup: Failed', 'Restore: Not run']],
    'a test copy, its personal data hidden' => [['copying' => 'done', 'restoring' => 'done', 'hiding' => 'done'], ['Get the backup: Done', 'Restore: Done', 'Hide personal data: Done']],
    'a test copy whose hiding failed' => [['copying' => 'done', 'restoring' => 'done', 'hiding' => 'failed'], ['Get the backup: Done', 'Restore: Done', 'Hide personal data: Failed']],
    'an app would not stop' => [['backing_up' => 'done', 'copying' => 'done', 'stopping' => 'failed', 'starting' => 'done'], ['Back up first: Done', 'Get the backup: Done', 'Stop apps: Failed', 'Restore: Not run', 'Start apps: Done']],
    'it never started' => [[], []],
    'steps this version does not know' => [['polishing' => 'failed'], []],
]);

test('a cloud server task shows the step it stopped at', function (string $type, ?string $step, bool $powerCycle, ?bool $restarted, array $words) {
    expect(emailRowsWords(CloudTaskSteps::of($type, $step, $powerCycle, $restarted)))->toBe($words);
})->with([
    'creating, refused' => [CloudTask::CREATE, 'create', true, null, ['Create it: Failed', 'Start it up: Not run', 'Sign in: Not run', 'Finish its setup: Not run']],
    'creating, no way in' => [CloudTask::CREATE, 'ssh', true, null, ['Create it: Done', 'Start it up: Done', 'Sign in: Failed', 'Finish its setup: Not run']],
    'resizing' => [CloudTask::RESIZE, 'wait_change', true, null, ['Shut down: Done', 'Change the size: Failed', 'Start it up: Not run', 'Sign in: Not run']],
    'resizing, and started again on the old size' => [CloudTask::RESIZE, 'change', true, true, ['Shut down: Done', 'Change the size: Failed', 'Start it up: Done', 'Sign in: Not run']],
    'resizing, and it would not start again' => [CloudTask::RESIZE, 'change', true, false, ['Shut down: Done', 'Change the size: Failed', 'Start it up: Failed', 'Sign in: Not run']],
    'it never shut down, so it never needed starting' => [CloudTask::RESIZE, 'wait_off', true, null, ['Shut down: Failed', 'Change the size: Not run', 'Start it up: Not run', 'Sign in: Not run']],
    'resizing without a shutdown' => [CloudTask::RESIZE, 'reconnect', false, null, ['Change the size: Done', 'Sign in: Failed']],
    'destroying has one step' => [CloudTask::DESTROY, 'delete', true, null, []],
    'no step recorded' => [CloudTask::CREATE, null, true, null, []],
]);

test('an app shows its switches as they are now', function () {
    $application = Application::factory()->create([
        'framework' => 'laravel',
        'domain' => 'shop.example.com',
        'repository_url' => 'https://github.com/northwind/shop',
        'quick_deploy' => true,
        'processes' => [['name' => 'queue', 'command' => 'php artisan queue:work']],
        'toggles' => ['maintenance_mode' => true],
    ]);

    $steps = Switches::of($application);

    expect(emailRowsWords($steps))->toBe(['App: On', 'Queue worker: On', 'Scheduler: Off', 'Sleep when idle: Off', 'Maintenance page: On', 'Auto deploy: On'])
        ->and(emailRowsStepFills($steps))->toBe('2 success, 2 empty, 1 warning, 1 success');
});

test('a stopped app shows itself stopped, and its switches without green', function () {
    $application = Application::factory()->create([
        'framework' => 'laravel',
        'domain' => 'shop.example.com',
        'repository_url' => null,
        'power_state' => PowerState::Stopped,
        'processes' => [['name' => 'queue', 'command' => 'php artisan queue:work']],
    ]);

    $steps = Switches::of($application);

    expect(emailRowsWords($steps))->toBe(['App: Stopped', 'Queue worker: On', 'Scheduler: Off', 'Sleep when idle: Off', 'Maintenance page: Off'])
        ->and(emailRowsStepFills($steps))->toBe('1 empty, 1 used, 3 empty');
});

test('a sleeping app shows itself sleeping, not on', function () {
    $application = Application::factory()->create([
        'framework' => 'laravel',
        'domain' => 'shop.example.com',
        'repository_url' => null,
        'power_state' => PowerState::Sleeping,
        'processes' => [['name' => 'queue', 'command' => 'php artisan queue:work']],
    ]);

    $steps = Switches::of($application);

    expect(emailRowsWords($steps))->toBe(['App: Sleeping', 'Queue worker: On', 'Scheduler: Off', 'Sleep when idle: Off', 'Maintenance page: Off'])
        ->and(emailRowsStepFills($steps))->toBe('2 used, 3 empty');
});

test('an app shows the 30 days its own page shows', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 11:41:00'));
    $application = Application::factory()->create();

    foreach (range(0, 29) as $ago) {
        AppCheckDay::query()->create([
            'application_id' => $application->getKey(),
            'day' => now()->subDays($ago)->toDateString(),
            'checks' => 200,
            'answered' => match ($ago) {
                0, 16 => 185,
                default => 200,
            },
        ]);
    }

    $bar = UptimeDays::of($application);

    expect($bar)->toBeInstanceOf(Bar::class)
        ->and($bar->summary)->toBe('99.5% of checks answered in the last 30 days')
        ->and(emailRowsFills($bar->segments))->toBe('13 success, 1 warning, 15 success, 1 warning')
        ->and([$bar->left, $bar->right])->toBe(['Nov 11', 'Today'])
        ->and($bar->key)->toBe('Each bar is a day. Amber days missed some checks.')
        ->and($bar->text)->toBe(['99.5% of checks answered in the last 30 days']);
});

test('the key under the days names only the colours in them', function (array $answered, string $key) {
    $application = Application::factory()->create();

    foreach ($answered as $ago => $count) {
        AppCheckDay::query()->create(['application_id' => $application->getKey(), 'day' => now()->subDays($ago)->toDateString(), 'checks' => 100, 'answered' => $count]);
    }

    expect(UptimeDays::of($application)?->key)->toBe($key);
})->with([
    'every day answered' => [array_fill(0, 30, 100), 'Each bar is a day.'],
    'mostly down today' => [[10, ...array_fill(0, 29, 100)], 'Each bar is a day. Red days missed most checks.'],
    'a new app' => [[90, 100], "Each bar is a day. Amber days missed some checks, and grey days weren't checked."],
    'everything at once' => [[10, 90, 100], "Each bar is a day. Amber days missed some checks, red days missed most checks, and grey days weren't checked."],
]);

test('an app that was never checked has no days to show', function () {
    expect(UptimeDays::of(Application::factory()->create()))->toBeNull();
});

test('a disk shows how full it is, where alerts start and where deploys stop', function (int $percent, float $limit, string $fills, string $left) {
    $bar = Reading::disk($percent, $limit);

    expect($bar->summary)->toBe("{$percent}% used")
        ->and(emailRowsFills($bar->segments))->toBe($fills)
        ->and([$bar->left, $bar->right])->toBe([$left, 'Deploys stop at 95%'])
        ->and($bar->key)->toBe('Each bar is 5% of the disk.');
})->with([
    'a warning' => [88, 80.0, '16 used, 2 warning, 1 empty, 1 stop', 'Alerts start at 80%'],
    'full' => [96, 80.0, '16 used, 3 warning, 1 danger', 'Alerts start at 80%'],
    'a limit of its own' => [91, 87.5, '17 used, 2 warning, 1 stop', 'Alerts start at 87.5%'],
    'back under it' => [61, 80.0, '13 used, 6 empty, 1 stop', 'Alerts start at 80%'],
]);

test('memory, processor and load show the reading against the limit that raised the alert', function (MonitorKind $kind, float $value, float $limit, string $summary, string $fills, string $left, string $key) {
    $bar = Reading::of($kind, $value, new MonitorLimit($kind, $limit, 10, true, 'team'));

    expect($bar->summary)->toBe($summary)
        ->and(emailRowsFills($bar->segments))->toBe($fills)
        ->and([$bar->left, $bar->right])->toBe([$left, $kind === MonitorKind::Disk ? 'Deploys stop at 95%' : null])
        ->and($bar->key)->toBe($key);
})->with([
    'memory' => [MonitorKind::Memory, 93.2, 90.0, '93% used', '18 used, 1 warning, 1 empty', 'Alerts start at 90%', 'Each bar is 5% of the memory.'],
    'processor' => [MonitorKind::Cpu, 100.0, 90.0, '100% busy', '18 used, 2 warning', 'Alerts start at 90%', 'Each bar is 5% of the processor.'],
    'load' => [MonitorKind::Load, 2.71, 2.0, '2.71 per core', '10 used, 4 warning, 6 empty', 'Alerts start at 2 per core', 'Each bar is 0.2 per core.'],
    'load off the scale' => [MonitorKind::Load, 9.0, 1.5, '9.00 per core', '10 used, 10 warning', 'Alerts start at 1.5 per core', 'Each bar is 0.15 per core.'],
    'memory back to normal' => [MonitorKind::Memory, 61.0, 90.0, '61% used', '13 used, 7 empty', 'Alerts start at 90%', 'Each bar is 5% of the memory.'],
    'disk back to normal' => [MonitorKind::Disk, 61.4, 80.0, '61% used', '13 used, 6 empty, 1 stop', 'Alerts start at 80%', 'Each bar is 5% of the disk.'],
]);

test('a trial shows its last 14 days, the ones left in amber', function (int $days, bool $whole, string $summary, string $fills, string $left) {
    $bar = TrialDays::of($days, 14, CarbonImmutable::parse('2026-12-13 09:00:00'), $whole);

    expect($bar->summary)->toBe($summary)
        ->and(emailRowsFills($bar->segments))->toBe($fills)
        ->and([$bar->left, $bar->right])->toBe([$left, 'Ends Dec 13'])
        ->and($bar->key)->toBe('Each bar is a day.');
})->with([
    'three days left' => [3, true, '3 of 14 days left', '11 used, 3 warning', 'Started Nov 29'],
    'one day left' => [1, true, '1 of 14 days left', '13 used, 1 warning', 'Started Nov 29'],
    'the last day' => [0, true, 'The last day', '13 used, 1 warning', 'Started Nov 29'],
    'a trial someone extended' => [7, false, '7 days left', '7 used, 7 warning', 'Nov 29'],
    'the last day but one of an extended trial' => [1, false, '1 day left', '13 used, 1 warning', 'Nov 29'],
]);

test('a trial still draws when the trial length is set to nothing', function () {
    $bar = TrialDays::of(5, 0, CarbonImmutable::parse('2026-12-13 09:00:00'), false);

    expect($bar->summary)->toBe('5 days left')
        ->and(emailRowsFills($bar->segments))->toBe('1 warning');
});

test('an update shows which of its twelve steps it stopped at', function (string $state, ?string $step, ?string $summary, ?string $fills) {
    $bar = UpdateSteps::of(['state' => $state, 'failed_step' => $step]);

    expect($bar?->summary)->toBe($summary)
        ->and($bar === null ? null : emailRowsFills($bar->segments))->toBe($fills);
})->with([
    'rolled back' => ['rolled_back', 'migrate', 'Stopped at step 9 of 12, running migrations', '8 success, 1 danger, 3 empty'],
    'never began' => ['aborted', 'preflight', 'Stopped at step 1 of 12, checking this server', '1 warning, 11 empty'],
    'the rollback itself' => ['failed', 'rollback', null, null],
    'no step recorded' => ['aborted', null, null, null],
]);
