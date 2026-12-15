<?php

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use App\Services\Panel\ActivityFeed;
use App\Services\Panel\CommandPalette;
use App\Services\Teams\AuditLog;
use App\Services\Teams\TeamAccess;

/**
 * @return array{service: Service, owner: User, developer: User}
 */
function serviceSurfaces(): array
{
    $server = Server::factory()->create(['name' => 'web-1', 'status' => ServerStatus::Active]);
    $owner = User::factory()->create(['name' => 'Ada']);
    $developer = User::factory()->create();
    $server->team->members()->attach($owner, ['role' => TeamRole::Owner->value, 'sees_everything' => true]);
    $server->team->members()->attach($developer, ['role' => TeamRole::Developer->value, 'sees_everything' => false]);
    app(TeamAccess::class)->grant($server->team, $developer, $server);

    return ['service' => Service::factory()->for($server)->amp()->create(['team_id' => $server->team_id, 'name' => 'Amp', 'slug' => 'amp', 'created_by' => $owner->id]), 'owner' => $owner->fresh(), 'developer' => $developer->fresh()];
}

test("a service's events read in plain words in Activity, and only for people who can see it", function () {
    ['service' => $service, 'owner' => $owner, 'developer' => $developer] = serviceSurfaces();
    activity()->performedOn($service)->withProperties(['by' => 'Ada'])->log('service_stopped');
    activity()->performedOn($service)->withProperties(['limit_mb' => 2048])->log('service_oom_killed');
    $feed = app(ActivityFeed::class);
    $lines = fn(array $rows): array => array_map(fn(array $row): string => implode('', array_column($row['parts'], 'text')), $rows);

    expect($lines($feed->forServer($service->server, viewer: $owner)))->toBe(["Amp went over its 2.0\u{00A0}GB memory limit, and the process using the most was stopped", 'Amp stopped, by Ada'])
        ->and($feed->forServer($service->server, viewer: $developer))->toBe([])
        ->and($feed->forTeam($service->team, viewer: $owner)[0]['href'])->toBe(route('servers.services.show', [$service->server, $service]))
        ->and($lines($feed->forServer($service->server, viewer: $owner, alerts: true)))->toHaveCount(1);
});

test('a deleted service keeps its name in Activity and the audit log, without a link', function () {
    ['service' => $service, 'owner' => $owner] = serviceSurfaces();
    $service->delete();
    activity()->performedOn($service)->log('service_deleted');

    $row = app(ActivityFeed::class)->forServer($service->server, viewer: $owner)[0];
    $event = app(AuditLog::class)->page($service->team, ['period' => '90', 'who' => 'anyone', 'what' => 'services'], 1, $owner)['events'][0];

    expect(implode('', array_column($row['parts'], 'text')))->toBe('Service Amp deleted')
        ->and($row['href'])->toBeNull()
        ->and($event['subject'])->toBe(['kind' => 'Service', 'name' => 'Amp', 'href' => null]);
});

test('search finds a service by its name, its server and what it runs', function () {
    ['service' => $service, 'owner' => $owner, 'developer' => $developer] = serviceSurfaces();
    $items = fn(User $user): array => collect((new CommandPalette($user, $service->team))->items())->where('kind', 'service')->values()->all();

    expect($items($owner))->toHaveCount(1)
        ->and($items($owner)[0])->toMatchArray(['label' => 'Amp', 'hint' => 'Amp runner on web-1', 'keywords' => ['service', 'agent', 'web-1']])
        ->and($items($developer))->toBe([]);
});
