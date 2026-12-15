<?php

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Models\Server;
use App\Models\Service;
use App\Services\Logs\LogQuery;
use App\Services\Services\ServiceLogs;
use App\Services\SSH\SSHConnection;
use Carbon\CarbonImmutable;
use Tests\Support\FakeSSHTransport;

test("a service's log starts when it was added, so one that takes over a deleted one's name never shows its lines", function (string $window, string $since) {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00:00'));
    $server = Server::factory()->create(['status' => ServerStatus::Active, 'host_key_fingerprint' => null]);
    $service = Service::factory()->for($server)->create(['team_id' => $server->team_id, 'created_at' => CarbonImmutable::parse('2026-12-16 08:00:00')]);
    $transport = new FakeSSHTransport;

    app(ServiceLogs::class)->read((new SSHConnection($server, $transport))->connect(), $service, new LogQuery($window));

    expect(implode("\n", $transport->commands()))->toContain(' --since=@' . CarbonImmutable::parse($since)->getTimestamp() . ' 2>/dev/null');
})->with([
    'the last hour' => ['1h', '2026-12-16 09:00:00'],
    'the last day' => ['24h', '2026-12-16 08:00:00'],
    'everything' => ['all', '2026-12-16 08:00:00'],
]);
