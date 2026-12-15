<?php

declare(strict_types=1);

use App\Models\CheckIn;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use App\Notifications\CheckInCallingAgainNotification;
use App\Notifications\CheckInQuietNotification;
use App\Notifications\ServiceKeepsStoppingNotification;
use App\Notifications\ServiceOutOfMemoryNotification;
use App\Notifications\ServiceRunningAgainNotification;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Notification;

function serviceEmailsService(): Service
{
    $team = Team::factory()->create(['name' => 'Northwind']);

    return Service::factory()->for(Server::factory()->for($team)->create(['name' => 'web-1']))->create([
        'team_id' => $team->id,
        'name' => 'price-bot',
        'slug' => 'price-bot',
        'started_at' => CarbonImmutable::parse('2026-12-16 09:59:20'),
        'trouble_since' => CarbonImmutable::parse('2026-12-16 09:58:00'),
    ]);
}

function serviceEmailsText(Notification $notification): string
{
    $message = $notification->toMail(new User);

    return "{$message->subject}\n" . app(Markdown::class)->renderText($message->markdown, $message->data());
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00:00'));
});

test('a service that keeps stopping shows its restarts and leads to its log', function () {
    $service = serviceEmailsService();

    expect(serviceEmailsText(new ServiceKeepsStoppingNotification($service, false, 6)))
        ->toStartWith("price-bot keeps stopping\nNorthwind / web-1 / price-bot\n")
        ->toContain("Restarts in 10 minutes: 6\nLast start: Dec 16, 09:59 UTC\n")
        ->toContain('/services/price-bot/logs');
});

test('a service found stopped says so, and never that it is being started again', function () {
    $text = serviceEmailsText(new ServiceKeepsStoppingNotification(serviceEmailsService(), true, 0));

    expect($text)->toStartWith("price-bot isn't running\n")
        ->toContain("It should be running, and it's stopped on web-1.")
        ->toContain("Found stopped: Dec 16, 09:58 UTC\n")
        ->not->toContain('starts it again each time')
        ->not->toContain('/logs');
});

test('a service that runs again shows when the trouble started and since when it has been up', function () {
    $mail = new ServiceRunningAgainNotification(serviceEmailsService(), CarbonImmutable::parse('2026-12-16 09:30:00'), CarbonImmutable::parse('2026-12-16 09:48:00'));

    expect(serviceEmailsText($mail))->toStartWith("price-bot is running again\n")
        ->toContain("Trouble started: Dec 16, 09:30 UTC\nUp since: Dec 16, 09:48 UTC\n");
});

test('a service that ran out of memory shows its limit and when it was stopped', function () {
    expect(serviceEmailsText(new ServiceOutOfMemoryNotification(serviceEmailsService(), 2048, CarbonImmutable::parse('2026-12-16 09:57:00'))))
        ->toStartWith("price-bot ran out of memory\n")
        ->toContain("Memory limit: 2\u{00A0}GB\nStopped at: Dec 16, 09:57 UTC\n");
});

test('a check-in that went quiet shows its last call, and the next call says how long it was quiet', function () {
    $checkIn = CheckIn::factory()->for(Team::factory()->create(['name' => 'Northwind']))->create(['name' => 'office-pi']);
    $last = CarbonImmutable::parse('2026-12-16 09:44:00');

    expect(serviceEmailsText(new CheckInQuietNotification($checkIn, $last)))
        ->toStartWith("office-pi has gone quiet\nNorthwind / office-pi\n")
        ->toContain("Last call: Dec 16, 09:44 UTC\nWithout a call: 16m 00s\n")
        ->and(serviceEmailsText(new CheckInCallingAgainNotification($checkIn, $last, '16m 00s')))
        ->toStartWith("office-pi is calling again\n")
        ->toContain("Last call before that: Dec 16, 09:44 UTC\nWithout a call: 16m 00s\n");
});
