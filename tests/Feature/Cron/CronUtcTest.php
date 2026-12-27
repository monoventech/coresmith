<?php

declare(strict_types=1);

use App\Services\Cron\CronUtc;
use Symfony\Component\Process\Process;

test('a UTC schedule needs no local one on a server whose clock is UTC all year', function (string $zone) {
    expect(CronUtc::local('0 3 * * *', $zone))->toBeNull();
})->with(['UTC', 'Etc/UTC', 'Africa/Abidjan']);

test('on a server in another zone a UTC schedule widens to every local minute it can fall on through the year, in any hour', function (string $schedule, string $zone, string $local) {
    expect(CronUtc::local($schedule, $zone))->toBe($local);
})->with([
    'London, an hour apart in summer' => ['0 3 * * *', 'Europe/London', '0 * * * *'],
    'Kolkata, half an hour off the hour' => ['0 3 * * *', 'Asia/Kolkata', '30 * * * *'],
    "St John's, half an hour off and a summer hour" => ['0 12 * * *', 'America/St_Johns', '30 * * * *'],
    'Kathmandu, three quarters of an hour off' => ['0 3 * * *', 'Asia/Kathmandu', '45 * * * *'],
    'every quarter hour' => ['*/15 * * * *', 'Europe/London', '0,15,30,45 * * * *'],
    'every minute' => ['* * * * *', 'Asia/Kolkata', '* * * * *'],
    'a day of the month' => ['0 4 15 * *', 'America/New_York', '0 * * * *'],
    'every 160 minutes in Chicago' => ['0,20,40 0,2,5,8,10,13,16,18,21 * * *', 'America/Chicago', '0,20,40 * * * *'],
]);

test('a widened line never names its hours, so cron neither runs it again for the hour a clock change skips nor holds it back in the hour that repeats', function (string $zone) {
    foreach (['0 3 * * *', '30 1 * * 1', '0,20,40 0,2,5,8,10,13,16,18,21 * * *', '12,24,36,48,0 0,2,4,7,9,12,14,16,19,21 * * *'] as $schedule) {
        expect(explode(' ', (string) CronUtc::local($schedule, $zone))[1])->toBe('*');
    }
})->with(['Europe/London', 'America/Chicago', 'America/Denver', 'America/Los_Angeles', 'Australia/Sydney', 'Australia/Lord_Howe']);

test("a declared job's UTC check lets it run only when the UTC time matches its schedule", function (string $schedule, string $now, bool $runs) {
    $bin = sys_get_temp_dir() . '/coresmith-date-' . bin2hex(random_bytes(4));
    mkdir($bin);
    file_put_contents("{$bin}/date", "#!/bin/sh\nprintf '%s\\n' '{$now}'\n");
    chmod("{$bin}/date", 0755);

    $check = new Process(['sh', '-c', CronUtc::guard($schedule) . "\necho ran"], env: ['PATH' => "{$bin}:/usr/bin:/bin"]);
    $check->run();

    unlink("{$bin}/date");
    rmdir($bin);

    expect($check->getExitCode())->toBe(0, $check->getErrorOutput())
        ->and(trim($check->getOutput()))->toBe($runs ? 'ran' : '');
})->with([
    'the time it names' => ['0 3 * * *', '0 3 15 7 3', true],
    'an hour later' => ['0 3 * * *', '0 4 15 7 3', false],
    'a minute later' => ['0 3 * * *', '1 3 15 7 3', false],
    'every quarter hour, on one' => ['*/15 * * * *', '45 17 2 1 5', true],
    'every quarter hour, between' => ['*/15 * * * *', '46 17 2 1 5', false],
    'its day of the month' => ['0 4 15 * *', '0 4 15 3 0', true],
    'another day of the month' => ['0 4 15 * *', '0 4 16 3 1', false],
    'its month' => ['0 4 1 6 *', '0 4 1 6 1', true],
    'another month' => ['0 4 1 6 *', '0 4 1 7 3', false],
    'its weekday' => ['0 9 * * 1', '0 9 8 6 1', true],
    'another weekday' => ['0 9 * * 1', '0 9 9 6 2', false],
    'Sunday written as 7' => ['0 9 * * 7', '0 9 7 6 0', true],
    'a range of weekdays' => ['0 9 * * 1-5', '0 9 12 6 5', true],
    'outside a range of weekdays' => ['0 9 * * 1-5', '0 9 13 6 6', false],
    'either day field, the day of the month' => ['0 9 1 * 1', '0 9 1 6 4', true],
    'either day field, the weekday' => ['0 9 1 * 1', '0 9 8 6 1', true],
    'either day field, neither' => ['0 9 1 * 1', '0 9 9 6 2', false],
    'a stepped day of the month needs the weekday too' => ['0 9 */2 * 1', '0 9 3 8 1', true],
    'a stepped day of the month on another weekday' => ['0 9 */2 * 1', '0 9 3 6 3', false],
    'a stepped day of the month on an even day' => ['0 9 */2 * 1', '0 9 4 5 1', false],
]);

test("an interval job's UTC check lets it run only on a multiple of its interval from midnight UTC", function (int $minutes, string $now, bool $runs) {
    $bin = sys_get_temp_dir() . '/coresmith-date-' . bin2hex(random_bytes(4));
    mkdir($bin);
    file_put_contents("{$bin}/date", "#!/bin/sh\nprintf '%s\\n' '{$now}'\n");
    chmod("{$bin}/date", 0755);

    $check = new Process(['sh', '-c', CronUtc::every($minutes) . "\necho ran"], env: ['PATH' => "{$bin}:/usr/bin:/bin"]);
    $check->run();

    unlink("{$bin}/date");
    rmdir($bin);

    expect($check->getExitCode())->toBe(0, $check->getErrorOutput())
        ->and(trim($check->getOutput()))->toBe($runs ? 'ran' : '');
})->with([
    'midnight' => [90, '0 0', true],
    'an hour and a half in' => [90, '1 30', true],
    'an hour in' => [90, '1 0', false],
    'the last run of the day' => [90, '22 30', true],
    'every 45 minutes, on one' => [45, '2 15', true],
    'every 45 minutes, between' => [45, '2 30', false],
]);
