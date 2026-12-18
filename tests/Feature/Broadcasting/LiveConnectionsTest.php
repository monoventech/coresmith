<?php

declare(strict_types=1);

use App\Broadcasting\ReverbBroadcaster;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Auth\Events\OtherDeviceLogout;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\Facades\Queue;
use Psr\Http\Message\RequestInterface;
use Pusher\Pusher;

function liveConnectionsReverb(bool $reachable = true): ArrayObject
{
    $sent = new ArrayObject;
    $stack = HandlerStack::create(fn(RequestInterface $request) => $reachable
        ? Create::promiseFor(new Response(200, [], '{}'))
        : Create::rejectionFor(new ConnectException('Connection refused', $request)));
    $stack->push(Middleware::history($sent));
    $options = ['host' => '127.0.0.1', 'port' => 8080, 'scheme' => 'http', 'useTLS' => false];

    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb' => ['driver' => 'reverb', 'key' => 'live-key', 'secret' => 'live-secret', 'app_id' => 'live-app', 'options' => $options]]);
    app(BroadcastManager::class)->extend('reverb', fn(): ReverbBroadcaster => new ReverbBroadcaster(new Pusher('live-key', 'live-secret', 'live-app', $options, new GuzzleClient(['handler' => $stack]))));
    app(BroadcastManager::class)->forgetDrivers();

    require base_path('routes/channels.php');

    return $sent;
}

/**
 * @return list<string>
 */
function liveConnectionsClosed(ArrayObject $sent): array
{
    return collect($sent->getArrayCopy())
        ->map(fn(array $exchange): string => $exchange['request']->getMethod() . ' ' . $exchange['request']->getUri()->getPath())
        ->filter(fn(string $call): bool => str_contains($call, '/terminate_connections'))
        ->values()
        ->all();
}

/**
 * @return array{Team, User, User}
 */
function liveConnectionsTeam(): array
{
    $team = Team::factory()->owned()->create(['slug' => 'acme']);
    $member = User::factory()->create();
    $team->members()->attach($member, ['role' => TeamRole::Admin->value, 'sees_everything' => true]);
    Team::factory()->owned()->create()->members()->attach($member, ['role' => TeamRole::Developer->value]);

    return [$team, $team->owner, $member->fresh()];
}

beforeEach(fn() => Queue::fake());

test("a private channel's authorization carries the user's id and is signed over it, as Reverb checks it", function () {
    liveConnectionsReverb();
    [$team, , $member] = liveConnectionsTeam();
    $channel = "private-teams.{$team->id}";
    $data = (string) json_encode(['user_id' => $member->id]);

    $this->actingAs($member)->post('/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => $channel])
        ->assertOk()
        ->assertExactJson(['auth' => 'live-key:' . hash_hmac('sha256', "123.456:{$channel}:{$data}", 'live-secret'), 'channel_data' => $data]);

    $this->actingAs(User::factory()->create())->post('/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => $channel])->assertForbidden();
});

test("whenever someone's access ends or changes, Coresmith closes their live connections so each channel is checked again", function (Closure $change) {
    $sent = liveConnectionsReverb();
    [$team, $owner, $member] = liveConnectionsTeam();

    $change($team, $owner, $member);

    expect(liveConnectionsClosed($sent))->toBe(["POST /apps/live-app/users/{$member->id}/terminate_connections"]);
})->with([
    'they are removed from the team' => [fn(Team $team, User $owner, User $member) => test()->actingAs($owner)->from(route('teams.index'))->delete(route('teams.members.destroy', [$team, $member]))->assertSessionHas('success')],
    'their role changes' => [fn(Team $team, User $owner, User $member) => test()->actingAs($owner)->from(route('teams.index'))->put(route('teams.members.update', [$team, $member]), ['role' => TeamRole::Developer->value])->assertSessionHas('success')],
    'what they may see changes' => [fn(Team $team, User $owner, User $member) => test()->actingAs($owner)->from(route('teams.index'))->put(route('teams.members.access.update', [$team, $member]), ['everything' => false])->assertSessionHasNoErrors()],
    'they sign out' => [fn(Team $team, User $owner, User $member) => test()->actingAs($member)->post(route('logout'))->assertRedirect()],
    'they close their account' => [fn(Team $team, User $owner, User $member) => test()->actingAs($member)->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasNoErrors()],
    'their removal deletes their account' => [function (Team $team, User $owner, User $member): void {
        $member->teams()->detach($member->teams()->whereKeyNot($team->id)->pluck('teams.id')->all());
        test()->actingAs($owner)->from(route('teams.index'))->delete(route('teams.members.destroy', [$team, $member]))->assertSessionHas('success', 'Member removed and account deleted.');
    }],
    'they sign out their other sessions' => [function (Team $team, User $owner, User $member): void {
        event(new OtherDeviceLogout('web', $member));
        defer()->invoke();
    }],
]);

test('a change that leaves the role as it was closes nothing', function () {
    $sent = liveConnectionsReverb();
    [$team, $owner, $member] = liveConnectionsTeam();

    $this->actingAs($owner)->from(route('teams.index'))->put(route('teams.members.update', [$team, $member]), ['role' => TeamRole::Admin->value])->assertSessionHas('success', 'Role updated.');

    expect(liveConnectionsClosed($sent))->toBe([]);
});

test('a removal still goes through when the live updates server cannot be reached', function () {
    $sent = liveConnectionsReverb(reachable: false);
    [$team, $owner, $member] = liveConnectionsTeam();

    $this->actingAs($owner)->from(route('teams.index'))->delete(route('teams.members.destroy', [$team, $member]))->assertSessionHas('success', 'Member removed.');

    expect($member->fresh()->belongsToTeam($team))->toBeFalse()
        ->and(liveConnectionsClosed($sent))->toBe(["POST /apps/live-app/users/{$member->id}/terminate_connections"]);
});
