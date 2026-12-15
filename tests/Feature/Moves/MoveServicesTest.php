<?php

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Enums\ServiceKind;
use App\Enums\ServiceStatus;
use App\Enums\TeamRole;
use App\Jobs\TakeOverServer;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use App\Services\Moves\MoveChecks;
use App\Services\Moves\MoveCodes;
use App\Services\Moves\TeamExporter;
use App\Services\Moves\TeamImporter;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Support\MovePayloads;

function moveServicesRecord(array $values = []): array
{
    return ['server' => 's1', 'name' => 'Amp', 'slug' => 'amp', 'system_user' => 'coresmith-svc-amp', 'marker' => '01JEAR1ER00000000000000000', 'created_at' => '2026-12-01T09:30:00+00:00', 'kind' => 'amp', 'command' => 'amp --no-tui', 'folder' => 'code', 'variables' => 'AMP_API_KEY=abc', 'memory_mb' => 4096, 'local_network' => false, 'wanted' => true, 'awaits_sign_in' => false, ...$values];
}

beforeEach(function () {
    Queue::fake([TakeOverServer::class]);
    Notification::fake();
});

test('a moved team takes its services along, with their command and variables', function () {
    $owner = User::factory()->create();
    $team = Team::factory()->create(['owner_id' => $owner->id]);
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $server = Server::factory()->for($team)->create(['status' => ServerStatus::Active]);
    Service::factory()->for($team)->for($server)->create(['name' => 'Bot', 'slug' => 'bot', 'system_user' => 'coresmith-svc-bot', 'variables' => 'TOKEN=abc']);
    Service::factory()->for($team)->for($server)->create(['status' => ServiceStatus::Failed]);

    $services = app(TeamExporter::class)->payload($team, $owner)['services'];

    expect($services)->toHaveCount(1)
        ->and($services[0])->toMatchArray(['server' => $server->id, 'marker' => Service::query()->where('slug', 'bot')->value('id'), 'slug' => 'bot', 'kind' => 'command', 'command' => './bot --verbose', 'variables' => 'TOKEN=abc', 'wanted' => true]);
});

test('they arrive set up, on the server they run on', function () {
    $owner = User::factory()->create();
    $payload = [...MovePayloads::selfHosted(), 'services' => [moveServicesRecord()]];

    $team = app(TeamImporter::class)->import($payload, app(MoveCodes::class)->create($owner), $owner);
    $service = $team->services()->sole();

    expect($service)->kind->toBe(ServiceKind::Amp)->status->toBe(ServiceStatus::Ready)->wanted->toBeTrue()->variables->toBe('AMP_API_KEY=abc')
        ->and($service->server_id)->toBe($team->servers()->sole()->id)
        ->and($service->marker)->toBe('01JEAR1ER00000000000000000')->not->toBe($service->id)
        ->and($service->created_at->toIso8601String())->toBe('2026-12-01T09:30:00+00:00')
        ->and($service->getRawOriginal('variables'))->not->toContain('AMP_API_KEY');
});

test('a team waits with its move while a service is being set up or deleted', function (ServiceStatus $status, string $says) {
    $owner = User::factory()->create();
    $team = Team::factory()->create(['owner_id' => $owner->id]);
    $service = Service::factory()->for($team)->for(Server::factory()->for($team)->create(['status' => ServerStatus::Active]))->create(['name' => 'Bot', 'status' => $status]);

    expect(fn() => app(TeamExporter::class)->payload($team, $owner))->toThrow(ValidationException::class, $says);

    $this->travel(Service::STUCK_MINUTES + 1)->minutes();

    expect(app(TeamExporter::class)->payload($team, $owner)['services'])->toBe([]);
})->with([
    'being set up' => [ServiceStatus::Installing, 'Bot is being set up. Wait for it to finish, then download the move file.'],
    'being deleted' => [ServiceStatus::Removing, 'Bot is being deleted. Wait for it to finish, then download the move file.'],
]);

test('a file from before services, or without any, moves as it did', function () {
    expect(app(MoveChecks::class)->problems(MovePayloads::selfHosted()))->toBe([]);
});

test('a service that could reach outside its own user and folder is refused', function (array $values) {
    $problems = app(MoveChecks::class)->problems([...MovePayloads::selfHosted(), 'services' => [moveServicesRecord($values)]]);

    expect($problems)->toBe(["Amp's settings in the file aren't valid. Download the move file again."]);
})->with([
    'another user' => [['system_user' => 'root']],
    'a slug that is not its user' => [['slug' => 'other']],
    'a path in its slug' => [['slug' => '../amp', 'system_user' => 'coresmith-svc-../amp']],
    'a folder above its home' => [['folder' => '../../etc']],
    'an unknown kind' => [['kind' => 'root-shell']],
    'a server that is not in the file' => [['server' => 's9']],
    'no command' => [['command' => '']],
    'a mark that could hold a command' => [['marker' => "x'; reboot #"]],
]);
