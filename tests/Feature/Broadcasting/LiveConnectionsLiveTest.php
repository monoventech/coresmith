<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

beforeEach(function () {
    if (getenv('CORESMITH_LIVE_REVERB') === false) {
        $this->markTestSkipped('Set CORESMITH_LIVE_REVERB=1 to run Reverb and a WebSocket client on this machine. It needs bun.');
    }

    Queue::fake();
});

function liveReverbPort(): int
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string) stream_socket_get_name($probe, false);
    fclose($probe);

    return (int) substr($name, (int) strrpos($name, ':') + 1);
}

function liveReverbServer(int $port): Process
{
    $server = new Process([PHP_BINARY, base_path('artisan'), 'reverb:start', '--host=127.0.0.1', "--port={$port}"], base_path(), [
        'REVERB_APP_ID' => 'live-app',
        'REVERB_APP_KEY' => 'live-key',
        'REVERB_APP_SECRET' => 'live-secret',
        'REVERB_SCALING_ENABLED' => 'false',
        'REVERB_ALLOWED_ORIGINS' => 'localhost',
    ]);
    $server->setTimeout(null);
    $server->start();
    $until = microtime(true) + 20;

    while (microtime(true) < $until && $server->isRunning()) {
        $socket = @fsockopen('127.0.0.1', $port, $code, $message, 0.2);

        if ($socket !== false) {
            fclose($socket);

            return $server;
        }

        usleep(100_000);
    }

    throw new RuntimeException('Reverb did not start: ' . $server->getErrorOutput() . $server->getOutput());
}

/**
 * @return array{Process, InputStream}
 */
function liveReverbClient(int $port): array
{
    $input = new InputStream;
    $client = new Process(['bun', base_path('tests/E2E/support/reverb-client.ts'), "ws://127.0.0.1:{$port}/app/live-key?protocol=7&client=js&version=8.6.0", 'http://localhost'], base_path());
    $client->setInput($input);
    $client->setTimeout(null);
    $client->start();

    return [$client, $input];
}

/**
 * @return list<string>
 */
function liveReverbLines(Process $client, string $prefix, int $count = 1, float $seconds = 15): array
{
    $until = microtime(true) + $seconds;

    do {
        $lines = array_values(array_filter(explode("\n", $client->getOutput()), fn(string $line): bool => str_starts_with($line, $prefix)));

        if (count($lines) >= $count) {
            return $lines;
        }

        usleep(50_000);
    } while (microtime(true) < $until);

    throw new RuntimeException("Wanted {$count} \"{$prefix}\" lines within {$seconds}s. The client said: " . $client->getOutput() . $client->getErrorOutput());
}

test("Reverb accepts Coresmith's authorization, delivers on it, and closes only the removed member's connection, whose next authorization is refused", function () {
    $port = liveReverbPort();
    $server = liveReverbServer($port);
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb' => ['driver' => 'reverb', 'key' => 'live-key', 'secret' => 'live-secret', 'app_id' => 'live-app', 'options' => ['host' => '127.0.0.1', 'port' => $port, 'scheme' => 'http', 'useTLS' => false]]]);
    app(BroadcastManager::class)->forgetDrivers();
    require base_path('routes/channels.php');
    $team = Team::factory()->owned()->create();
    $owner = $team->owner;
    $member = User::factory()->create();
    $team->members()->attach($member, ['role' => TeamRole::Admin->value, 'sees_everything' => true]);
    Team::factory()->owned()->create()->members()->attach($member, ['role' => TeamRole::Developer->value]);
    $channel = "private-teams.{$team->id}";
    $clients = [];

    try {
        foreach (['owner' => $owner, 'member' => $member] as $who => $user) {
            [$client, $input] = liveReverbClient($port);
            $socket = substr(liveReverbLines($client, 'socket ')[0], 7);
            $authorization = $this->actingAs($user)->post('/broadcasting/auth', ['socket_id' => $socket, 'channel_name' => $channel])->assertOk()->json();
            $input->write(json_encode(['channel' => $channel, ...$authorization]) . "\n");
            liveReverbLines($client, "subscribed {$channel}");
            $clients[$who] = ['client' => $client, 'input' => $input, 'socket' => $socket];
        }

        Broadcast::connection()->broadcast([new PrivateChannel("teams.{$team->id}")], 'fleet.changed', ['kind' => 'server', 'id' => 'before']);

        foreach ($clients as $each) {
            liveReverbLines($each['client'], "event fleet.changed {$channel}");
        }

        $this->actingAs($owner)->from(route('teams.index'))->delete(route('teams.members.destroy', [$team, $member]))->assertSessionHas('success', 'Member removed.');

        liveReverbLines($clients['member']['client'], 'closed ');
        Broadcast::connection()->broadcast([new PrivateChannel("teams.{$team->id}")], 'fleet.changed', ['kind' => 'server', 'id' => 'after']);

        expect(liveReverbLines($clients['owner']['client'], "event fleet.changed {$channel}", 2))->toHaveCount(2)
            ->and($clients['owner']['client']->isRunning())->toBeTrue();

        $this->actingAs($member->fresh())->post('/broadcasting/auth', ['socket_id' => $clients['member']['socket'], 'channel_name' => $channel])->assertForbidden();
    } finally {
        foreach ($clients as $each) {
            $each['input']->close();
            $each['client']->stop(1);
        }

        $server->stop(1);
    }
});
