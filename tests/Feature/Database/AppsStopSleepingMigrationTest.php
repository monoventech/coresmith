<?php

declare(strict_types=1);

use App\Models\Application;

function appsStopSleepingMigration(): object
{
    return require base_path('database/migrations/2026_12_28_150000_stop_apps_sleeping_on_their_own.php');
}

test('apps that kept the old 30 minute timeout, which nobody could change, stop sleeping on their own', function () {
    $kept = Application::factory()->create(['idle_timeout_minutes' => 30]);
    $off = Application::factory()->create(['idle_timeout_minutes' => 0]);

    appsStopSleepingMigration()->up();

    expect([$kept->fresh()->idle_timeout_minutes, $off->fresh()->idle_timeout_minutes])->toBe([0, 0]);
});
