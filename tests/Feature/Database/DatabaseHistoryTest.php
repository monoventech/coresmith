<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Exceptions\HistoryRefused;
use App\Exceptions\OffsiteCleanupFailed;
use App\Jobs\ChangeEngineVersion;
use App\Jobs\ClearHistory;
use App\Jobs\EndHistory;
use App\Jobs\FinishHistory;
use App\Jobs\GoBackInTime;
use App\Jobs\KeepHistory;
use App\Jobs\StartHistory;
use App\Models\BackupDestination;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\DatabaseHistoryCopy;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Notifications\DatabaseRestoreNotification;
use App\Notifications\HistoryTroubleNotification;
use App\Services\Database\History\DatabaseHistories;
use App\Services\Database\History\HistoryBucket;
use App\Services\Database\History\PostgresHistory;
use App\Services\Panel\ActivityFeed;
use App\Services\Panel\Formats;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

const HISTORY_NOW = '2026-12-16 12:00:00';

const HISTORY_LINE = '01kc0000000000000000000000';

const HISTORY_FOLDER = 'coresmith/northwind/db-01/postgresql-history/01kbzzzzzzzzzzzzzzzzzzzzzz';

const HISTORY_STATE = "history off replica 16777216 0 \n";

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(HISTORY_NOW, 'UTC'));
    $this->team = Team::factory()->create(['slug' => 'northwind', 'name' => 'Northwind']);
    $this->server = Server::factory()->for($this->team)->active()->create(['name' => 'db-01', 'os_name' => 'debian', 'ssh_user' => 'root', 'host_key_fingerprint' => null]);
    $this->shop = ManagedDatabase::factory()->for($this->server)->for($this->team)->create(['type' => DatabaseType::Postgresql, 'name' => 'shop', 'db_user' => 'shop', 'db_password' => 'sekret', 'port' => 5432, 'status' => ManagedDatabase::READY, 'is_external' => false, 'created_at' => '2026-11-01 00:00:00']);
    $this->ssh = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $this->ssh);
});

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

function historyBucket(Team $team): BackupDestination
{
    return BackupDestination::factory()->create(['team_id' => $team->id, 'endpoint' => 'https://s3.example.test', 'region' => 'eu-1', 'bucket' => 'acme', 'prefix' => 'coresmith', 'path_style' => true, 'access_key_id' => 'KEY', 'secret_access_key' => 'SECRET']);
}

function historyMember(Team $team, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create(['current_team_id' => $team->id]);
    $team->members()->attach($user, ['role' => $role->value, 'sees_everything' => true]);

    return $user->fresh();
}

function historyOn(Server $server, array $attributes = []): DatabaseHistory
{
    $destination = $server->team->backupDestination ?? historyBucket($server->team);
    $server->team->unsetRelation('backupDestination');

    return DatabaseHistory::query()->create(['server_id' => $server->id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::ON, 'line' => HISTORY_LINE, 'bucket' => HistoryBucket::mark($destination), 'folder' => HISTORY_FOLDER, 'segment_bytes' => 16_777_216, 'major' => 17, ...$attributes]);
}

function historyCopy(DatabaseHistory $history, string $taken, ?string $until, array $attributes = []): DatabaseHistoryCopy
{
    return $history->copies()->forceCreate(['id' => Str::lower((string) Str::ulid(CarbonImmutable::parse($taken, 'UTC'))), 'line' => $history->line, 'bucket' => $history->bucket, 'folder' => $history->folder, 'state' => DatabaseHistoryCopy::DONE, 'major' => 17, 'starts_at' => '000000010000000000000003', 'sizes' => [536_870_912, 2_048], 'bytes' => 536_872_960, 'data_bytes' => 2_000_000_000, 'taken_at' => CarbonImmutable::parse($taken, 'UTC'), 'covers_until' => $until === null ? null : CarbonImmutable::parse($until, 'UTC'), ...$attributes]);
}

function historyLook(array $pieces = [], string $more = '', ?int $now = null, string $engine = '1 0 0 17 2000000000', int $disk = 40): string
{
    $now ??= now()->getTimestamp();

    return "@@now {$now}\n" . implode('', array_map(fn(string $name, int $at): string => "@@piece {$name} 16384 {$at}\n", array_keys($pieces), $pieces)) . '@@waiting ' . count($pieces) . "\n@@engine {$engine}\n@@disk {$disk}\n{$more}";
}

function historyKeep(DatabaseHistory $history): DatabaseHistory
{
    app()->call([new KeepHistory($history), 'handle']);

    return $history->refresh();
}

function historySaid(): string
{
    return implode("\n", test()->ssh->commands());
}

test('turning it on sets up PostgreSQL, restarts it once and starts a full copy with signed addresses only', function () {
    historyBucket($this->team);
    Queue::fake();
    $this->actingAs(historyMember($this->team))->post(route('servers.databases.history.store', [$this->server, $this->shop]))->assertSessionHas('success', "Turning it on for db-01's PostgreSQL databases.");
    $history = DatabaseHistory::of($this->server, DatabaseType::Postgresql);
    Queue::assertPushed(StartHistory::class, 1);
    expect($history->state)->toBe(DatabaseHistory::STARTING);

    $this->ssh->respondTo('wal_segment_size', HISTORY_STATE)->respondTo('@@engine', historyLook());
    app()->call([new StartHistory($history), 'handle']);

    $said = historySaid();
    $uploads = $this->ssh->uploads();
    expect($history->refresh()->only(['state', 'error', 'segment_bytes', 'major']))->toBe(['state' => DatabaseHistory::ON, 'error' => null, 'segment_bytes' => 16_777_216, 'major' => 17])
        ->and($history->folder)->toBe("coresmith/northwind/db-01/postgresql-history/{$history->id}")
        ->and($uploads['/usr/local/bin/coresmith-keep-log'])->toContain('gzip -3')
        ->and($said)->toContain('ALTER SYSTEM SET archive_mode')->toContain('/usr/local/bin/coresmith-keep-log "%p" "%f" 2097152')
        ->and($said)->toContain("'systemd-run' '--quiet' '--collect' '--unit=coresmith-history-copy'")
        ->and($said . implode("\n", $uploads))->not->toContain('SECRET')
        ->and(substr_count($uploads['/var/coresmith/history/addresses'], 'X-Amz-Expires=43200'))->toBe(35)
        ->and($said)->toContain("'fast' '67108864'")
        ->and($history->copies()->sole()->only(['state', 'major', 'data_bytes', 'bucket', 'folder']))->toBe(['state' => DatabaseHistoryCopy::RUNNING, 'major' => 17, 'data_bytes' => 2_000_000_000, 'bucket' => $history->bucket, 'folder' => $history->folder]);
});

test('it refuses what it cannot keep, and says why', function (string $state, string $error) {
    historyBucket($this->team);
    $history = DatabaseHistory::query()->create(['server_id' => $this->server->id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::STARTING]);
    $this->ssh->respondTo('wal_segment_size', $state);

    app()->call([new StartHistory($history), 'handle']);

    expect($history->refresh()->only(['state', 'error']))->toBe(['state' => DatabaseHistory::FAILED, 'error' => $error])
        ->and(historySaid())->not->toContain('ALTER SYSTEM');
})->with([
    'a command of its own' => ["history on replica 16777216 0 pgbackrest archive-push %p\n", 'PostgreSQL on db-01 already archives its write-ahead log with a command of its own, so Coresmith leaves it alone.'],
    'data in other folders' => ["history off replica 16777216 1 \n", "PostgreSQL on db-01 keeps some of its data in other folders, and Coresmith can't copy those yet."],
    'too little in the log' => ["history off minimal 16777216 0 \n", 'PostgreSQL on db-01 has wal_level set to minimal, which records too little to go back in time. Set it to replica, then try again.'],
    'no answer' => ['', "Coresmith couldn't read PostgreSQL's settings on db-01, so nothing changed. Try again."],
]);

test('turning it on again needs no restart while PostgreSQL still runs with its log kept', function () {
    historyBucket($this->team);
    $history = DatabaseHistory::query()->create(['server_id' => $this->server->id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::STARTING]);
    $this->ssh->respondTo('wal_segment_size', "history on replica 16777216 0 /bin/true\n")->respondTo('@@engine', historyLook());

    app()->call([new StartHistory($history), 'handle']);

    expect($history->refresh()->state)->toBe(DatabaseHistory::ON)->and(historySaid())->toContain('SELECT pg_reload_conf();');
});

test("each minute's look and what it ships leave nothing in the audit log", function () {
    $history = historyOn($this->server);
    historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:50:00');
    $at = now()->subSeconds(20)->getTimestamp();
    $this->ssh->respondTo('curl --fail-early', "@@sent 00000001000000000000000A\n")
        ->respondToSequence('@@engine', [[historyLook(['00000001000000000000000A' => $at])], [historyLook()]]);

    historyKeep($history);

    expect(historySaid())->toContain('@@engine')->toContain('curl --fail-early')
        ->and(Activity::query()->where('description', SSHConnection::COMMAND_ACTIVITY)->get()->map(fn(Activity $activity): string => (string) $activity->properties['command'])->all())->toBe([]);
});

test('each minute ships what is waiting and moves the newest moment on', function () {
    $history = historyOn($this->server);
    $copy = historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:50:00');
    $at = now()->subSeconds(20)->getTimestamp();
    $this->ssh->respondTo('curl --fail-early', "@@sent 00000001000000000000000A\n@@sent 00000001000000000000000B\n")
        ->respondToSequence('@@engine', [[historyLook(['00000001000000000000000A' => $at - 60, '00000001000000000000000B' => $at])], [historyLook()]]);

    historyKeep($history);

    $config = collect($this->ssh->uploads())->first(fn(string $content): bool => str_contains($content, 'upload-file'));
    expect($copy->refresh()->covers_until->getTimestamp())->toBe($at)
        ->and($config)->toContain('upload-file = "')->toContain('00000001000000000000000A.gz"')
        ->and($config)->toContain('/' . HISTORY_FOLDER . '/' . HISTORY_LINE . '/log/00000001000000000000000B.' . $at . '.gz?')
        ->and($config)->not->toContain('SECRET')
        ->and($history->error)->toBeNull();
});

test('what the old server still kept when another took over ends the stretch it belongs to', function () {
    $history = historyOn($this->server);
    $before = historyCopy($history, '2026-12-16 11:00:00', '2026-12-16 11:57:00');
    $ended = $history->only(['line', 'bucket', 'folder']);
    $other = Server::factory()->for($this->team)->active()->create(['name' => 'db-02']);
    $history->forceFill(['server_id' => $other->id, 'line' => '01kd0000000000000000000000'])->save();
    $after = historyCopy($history, '2026-12-16 11:59:50', null);
    $at = CarbonImmutable::parse('2026-12-16 11:58:40', 'UTC');
    $this->ssh->respondToSequence('@@engine', [[historyLook(['00000001000000000000000A' => $at->getTimestamp()])], [historyLook()]])->respondTo('curl --fail-early', "@@sent 00000001000000000000000A\n");

    app()->call([new FinishHistory($history, $this->server, $ended), 'handle']);

    expect($before->refresh()->covers_until->equalTo($at))->toBeTrue()
        ->and($after->refresh()->covers_until)->toBeNull()
        ->and(implode("\n", $this->ssh->uploads()))->toContain(HISTORY_LINE . "/log/00000001000000000000000A.{$at->getTimestamp()}.gz")
        ->and($history->refresh()->line)->toBe('01kd0000000000000000000000');
});

test('with nothing waiting, an idle PostgreSQL is covered up to a minute ago, but not when its log is stuck', function (string $engine, string $until) {
    $history = historyOn($this->server);
    $copy = historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:50:00');
    $this->ssh->respondTo('@@engine', historyLook(engine: $engine));

    historyKeep($history);

    expect($copy->refresh()->covers_until->format('H:i:s'))->toBe($until);
})->with([
    'idle' => ['1 0 0 17 2000000000', '11:58:55'],
    'stuck' => ['1 1 0 17 2000000000', '11:50:00'],
    'behind with what it wrote' => ['1 0 12 17 2000000000', '11:50:00'],
]);

test('a finished copy becomes the start of what can be gone back to', function () {
    $history = historyOn($this->server);
    $copy = $history->copies()->create(['line' => HISTORY_LINE, 'bucket' => $history->bucket, 'folder' => HISTORY_FOLDER, 'state' => DatabaseHistoryCopy::RUNNING, 'major' => 17]);
    $done = now()->subMinutes(3)->getTimestamp();
    $this->ssh->respondToSequence('@@engine', [[historyLook(more: "@@copying\n")], [historyLook(more: "@@copy done {$copy->id} {$done} 00000001000000000000001F 536870912,4096,\n")], [historyLook()]]);

    expect(historyKeep($history)->copies()->sole()->state)->toBe(DatabaseHistoryCopy::RUNNING);
    historyKeep($history);
    expect($copy->refresh()->only(['state', 'starts_at', 'sizes', 'bytes']))->toBe(['state' => DatabaseHistoryCopy::DONE, 'starts_at' => '00000001000000000000001F', 'sizes' => [536_870_912, 4096], 'bytes' => 536_875_008]);

    historyKeep($history);
    expect(app(DatabaseHistories::class)->windows($history))->toHaveCount(1)
        ->and(app(DatabaseHistories::class)->copyFor($history, CarbonImmutable::parse('2026-12-16 11:58:00', 'UTC'))?->is($copy))->toBeTrue()
        ->and(app(DatabaseHistories::class)->copyFor($history, CarbonImmutable::parse('2026-12-16 11:30:00', 'UTC')))->toBeNull();
});

test('a copy that fails is tried again later, and the card says why', function () {
    $history = historyOn($this->server);
    $copy = $history->copies()->create(['line' => HISTORY_LINE, 'bucket' => $history->bucket, 'folder' => HISTORY_FOLDER, 'state' => DatabaseHistoryCopy::RUNNING, 'major' => 17]);
    $this->ssh->respondTo('@@engine', historyLook(more: "@@copy failed {$copy->id} curl: (22) The requested URL returned error: 403\n"));

    expect(historyKeep($history)->error)->toBe("Coresmith couldn't make a full copy of PostgreSQL on db-01. It tries again in half an hour. It said: curl: (22) The requested URL returned error: 403")
        ->and(historyKeep($history)->copies()->count())->toBe(1);

    $this->travel(31)->minutes();
    expect(historyKeep($history)->copies()->where('state', DatabaseHistoryCopy::RUNNING)->count())->toBe(1)
        ->and($history->error)->toContain('couldn\'t make a full copy');

    $done = now()->getTimestamp();
    $again = $history->copies()->where('state', DatabaseHistoryCopy::RUNNING)->sole();
    $this->ssh->respondToSequence('@@engine', [[historyLook(more: "@@copying\n")], [historyLook(more: "@@copy done {$again->id} {$done} 00000001000000000000001F 4096,\n")]]);
    expect(historyKeep($history)->error)->not->toBeNull()->and(historyKeep($history)->error)->toBeNull();
});

test('the next full copy waits for the night, and a big server is copied once a week', function (string $at, array $last, bool $due) {
    $history = historyOn($this->server);
    historyCopy($history, '2026-12-15 02:40:00', '2026-12-16 11:50:00', $last);
    $this->travelTo(CarbonImmutable::parse($at, 'UTC'));
    $this->ssh->respondTo('@@engine', historyLook());

    historyKeep($history);

    expect($history->copies()->where('state', DatabaseHistoryCopy::RUNNING)->exists())->toBe($due);
})->with([
    'the same evening' => ['2026-12-15 22:00:00', [], false],
    'the next night' => ['2026-12-16 02:10:00', [], true],
    'a missed night' => ['2026-12-16 15:00:00', [], true],
    'a big server, the next night' => ['2026-12-16 02:10:00', ['bytes' => 20 * 1024 ** 3], false],
    'a big server, a week on' => ['2026-12-22 02:10:00', ['bytes' => 20 * 1024 ** 3], true],
]);

test('a hole in the log starts over with a fresh copy, and what came before can still be gone back to', function () {
    $history = historyOn($this->server);
    $old = historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:20:00');
    $this->ssh->respondTo('@@engine', historyLook(more: "@@gap\n"));

    historyKeep($history);

    $fresh = $history->copies()->whereKeyNot($old->id)->sole();
    expect($history->line)->not->toBe(HISTORY_LINE)
        ->and($fresh->only(['line', 'state']))->toBe(['line' => $history->line, 'state' => DatabaseHistoryCopy::RUNNING])
        ->and($old->refresh()->covers_until->format('H:i'))->toBe('11:20')
        ->and(historySaid())->toContain('systemctl stop coresmith-history-copy 2>/dev/null; rm -f ~postgres/coresmith-log/gap');
});

test('a nearly full disk is said and starts nothing until there is room again', function () {
    $history = historyOn($this->server);
    historyCopy($history, '2026-12-14 02:40:00', '2026-12-16 11:20:00');
    $full = "db-01's disk is %d%% full, so Coresmith stopped keeping PostgreSQL's changes. Free some space: it starts again once the disk is under 85%% full.";

    $this->ssh->respondToSequence('@@engine', [[historyLook(more: "@@gap\n", disk: 91)], [historyLook(more: "@@gap\n", disk: 86)], [historyLook(more: "@@gap\n", disk: 84)]]);
    expect(historyKeep($history)->error)->toBe(sprintf($full, 91))
        ->and(historyKeep($history)->error)->toBe(sprintf($full, 86))
        ->and($history->line)->toBe(HISTORY_LINE)
        ->and($history->copies()->count())->toBe(1)
        ->and(historySaid())->not->toContain('systemd-run');

    expect(historyKeep($history)->error)->toBeNull()->and($history->line)->not->toBe(HISTORY_LINE)->and(historySaid())->toContain('systemd-run');
});

test('no full copy starts while changes from before a hole still wait', function () {
    $history = historyOn($this->server);
    $this->ssh->respondTo('@@engine', historyLook(['00000001000000000000000A' => now()->getTimestamp()], "@@gap\n"))->respondTo('curl --fail-early', "@@sent 00000001000000000000000A\n");

    historyKeep($history);

    expect($history->line)->toBe(HISTORY_LINE)->and($history->copies()->count())->toBe(0);
});

test('changes that stay behind are named once they are ten minutes late', function () {
    $history = historyOn($this->server);
    $copy = historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:52:00');
    $this->ssh->respondTo('@@engine', historyLook(engine: '1 0 40 17 2000000000'));

    expect(historyKeep($history)->error)->toBeNull();
    $this->travel(3)->minutes();
    expect(historyKeep($history)->error)->toBe("db-01's newest changes haven't reached your bucket for more than 10 minutes. Coresmith keeps trying.")
        ->and($copy->refresh()->covers_until->format('H:i'))->toBe('11:52');
});

test('what the server says when a check fails reaches the card, and a first check that fails is tried again', function () {
    $history = historyOn($this->server);
    $this->ssh->respondTo('@@engine', historyLook(['00000001000000000000000A' => now()->getTimestamp()]))->respondTo('mktemp', 'mktemp: failed to create file: No space left on device', 1);
    expect(historyKeep($history)->error)->toBe("Coresmith couldn't check PostgreSQL's changes on db-01. It said: mktemp: failed to create file: No space left on device")->and($history->trouble_since)->not->toBeNull();

    $history->delete();
    $again = DatabaseHistory::query()->create(['server_id' => $this->server->id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::STARTING]);
    $this->ssh->respondTo('wal_segment_size', HISTORY_STATE);
    app()->call([new StartHistory($again), 'handle']);
    expect($again->refresh()->state)->toBe(DatabaseHistory::ON);
});

test('trouble shows at once, is emailed after ten minutes, and once more when it works again', function () {
    Notification::fake();
    $owner = historyMember($this->team);
    $history = historyOn($this->server);
    historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:50:00');
    $waiting = historyLook(['00000001000000000000000A' => now()->getTimestamp()]);
    $this->ssh->respondTo('@@engine', $waiting)->respondTo('curl --fail-early', "@@refused 403\n");

    expect(historyKeep($history)->error)->toBe('The bucket refused PostgreSQL\'s changes with 403. Check its keys and permissions in Settings, Team.');
    Notification::assertNothingSent();

    $this->travel(11)->minutes();
    historyKeep($history);
    historyKeep($history);
    Notification::assertSentToTimes($owner, HistoryTroubleNotification::class, 1);

    $this->ssh->respondTo('@@engine', historyLook());
    expect(historyKeep($history)->error)->toBeNull();
    Notification::assertSentTo($owner, HistoryTroubleNotification::class, fn(HistoryTroubleNotification $mail): bool => $mail->working);
});

test('the page offers the minutes it can go back to, and joins the ones that meet', function () {
    $history = historyOn($this->server);
    historyCopy($history, '2026-12-08 02:40:00', '2026-12-13 10:15:30');
    historyCopy($history, '2026-12-13 02:40:20', '2026-12-13 10:15:30');
    historyCopy($history, '2026-12-13 11:00:10', '2026-12-16 11:58:55', ['line' => '01kc1111111111111111111111']);

    $this->actingAs(historyMember($this->team))->get(route('servers.databases.show', [$this->server, $this->shop]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('history.state', 'on')
        ->where('history.windows', [['from' => '2026-12-09T12:01:00', 'until' => '2026-12-13T10:15:30'], ['from' => '2026-12-13T11:01:00', 'until' => '2026-12-16T11:58:55']])
        ->where('history.room', Formats::bytes(3_373_741_824))
        ->where('history.can_change', true)
        ->where('history.can_go_back', true)->etc());
});

test('a database is never made as it was before it existed', function () {
    $history = historyOn($this->server);
    historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:58:55');
    $this->shop->forceFill(['created_at' => '2026-12-16 11:30:10'])->save();
    $histories = app(DatabaseHistories::class);
    $this->actingAs(historyMember($this->team));

    $this->get(route('servers.databases.show', [$this->server, $this->shop]))->assertInertia(fn(AssertableInertia $page) => $page->where('history.windows', [['from' => '2026-12-16T11:31:00', 'until' => '2026-12-16T11:58:55']])->etc());
    $this->post(route('servers.databases.back', [$this->server, $this->shop]), ['moment' => '2026-12-16T11:20'])->assertSessionHasErrors('moment');
    expect($histories->covers($this->shop))->toBeTrue();

    $this->shop->forceFill(['created_at' => '2026-12-16 11:58:30'])->save();
    expect($histories->covers($this->shop))->toBeFalse();
    $this->get(route('servers.databases.show', [$this->server, $this->shop]))->assertInertia(fn(AssertableInertia $page) => $page->where('history.windows', [])->where('history.starting_up', false)->etc());
});

test('the card says what is missing, and stays away where it means nothing', function () {
    $owner = historyMember($this->team);
    $card = fn(ManagedDatabase $database, User $user) => $this->actingAs($user)->get(route('servers.databases.show', [$this->server, $database]))->viewData('page')['props']['history'];

    expect($card($this->shop, $owner))->toMatchArray(['state' => 'off', 'needs_bucket' => true, 'plan_note' => null, 'can_go_back' => false])
        ->and($card($this->shop, historyMember($this->team, TeamRole::Member)))->toBeNull();
    $this->actingAs($owner)->post(route('servers.databases.history.store', [$this->server, $this->shop]))->assertSessionHas('error', 'Connect a bucket in Settings, Team first. The changes and the copies go there.');

    $redis = ManagedDatabase::factory()->for($this->server)->for($this->team)->create(['type' => DatabaseType::Redis, 'name' => 'cache', 'status' => ManagedDatabase::READY, 'is_external' => false]);
    $outside = ManagedDatabase::factory()->for($this->server)->for($this->team)->create(['type' => DatabaseType::Postgresql, 'name' => 'old', 'status' => ManagedDatabase::READY, 'is_external' => true]);
    expect($card($redis, $owner))->toBeNull()->and($card($outside, $owner))->toBeNull();
    $this->post(route('servers.databases.history.store', [$this->server, $redis]))->assertNotFound();
});

test('going back makes a new database and leaves the live one alone', function () {
    Queue::fake();
    $history = historyOn($this->server);
    $copy = historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:58:55');
    $this->actingAs(historyMember($this->team));
    $back = fn(string $moment) => $this->post(route('servers.databases.back', [$this->server, $this->shop]), ['moment' => $moment]);

    $back('2026-12-16T11:59')->assertSessionHasErrors(['moment' => "Coresmith can't go back to that minute. Pick one it has kept."]);
    $back('yesterday')->assertSessionHasErrors(['moment' => 'Pick a day and a time.']);
    $back('2026-12-16T11:20')->assertSessionHas('success', 'Making shop_back as shop was at Dec 16, 11:20 UTC.');

    $made = ManagedDatabase::query()->where('name', 'shop_back')->sole();
    expect($made->status)->toBe(ManagedDatabase::CREATING)->and($made->restore)->toMatchArray(['copy_of' => 'shop', 'back' => true, 'stamp' => '20261216112000']);
    Queue::assertPushed(GoBackInTime::class, fn(GoBackInTime $job): bool => $job->copy === $copy->id && $job->stamp === '20261216112000' && $job->database->is($made));
});

test('the last moment kept is offered to the second, and is called that everywhere', function () {
    Queue::fake();
    $history = historyOn($this->server);
    historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:58:55');
    $this->actingAs($owner = historyMember($this->team));
    $back = fn(string $moment) => $this->post(route('servers.databases.back', [$this->server, $this->shop]), ['moment' => $moment]);

    $back('2026-12-16T11:58:56')->assertSessionHasErrors('moment');
    $back('2026-12-16T11:58:55')->assertSessionHas('success', 'Making shop_back as shop was at Dec 16, 11:58:55 UTC.');

    $made = ManagedDatabase::query()->where('name', 'shop_back')->sole();
    expect($made->restore['stamp'])->toBe('20261216115855');
    $this->get(route('servers.databases.show', [$this->server, $made]))->assertInertia(fn(AssertableInertia $page) => $page->where('restore.when', 'Dec 16, 11:58:55')->etc());

    Notification::fake();
    (new GoBackInTime($made, 'x', '20261216115855', (string) $owner->id))->failed(null);
    Notification::assertSentTo($owner, DatabaseRestoreNotification::class, fn(DatabaseRestoreNotification $mail): bool => str_contains($mail->toMail($owner)->subject . $mail->toMail($owner)->render(), 'Dec 16, 11:58:55'));
    expect(json_encode(app(ActivityFeed::class)->forServer($this->server)))->toContain('as it was at Dec 16, 11:58:55');
});

test('a moment is rebuilt from the newest copy before it and only the log up to it', function () {
    Notification::fake();
    $history = historyOn($this->server);
    $copy = historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:58:55');
    $made = ManagedDatabase::factory()->for($this->server)->for($this->team)->create(['type' => DatabaseType::Postgresql, 'name' => 'shop_back', 'db_user' => 'shop_back', 'status' => ManagedDatabase::CREATING, 'restore' => ['state' => 'running', 'stamp' => '20261216112000', 'step' => 'queued', 'copy_of' => 'shop', 'back' => true]]);
    $moment = CarbonImmutable::parse('2026-12-16 11:20:00', 'UTC')->getTimestamp();
    Http::fake(['s3.example.test/*' => Http::response(historyListing(['000000010000000000000003' => $moment - 900, '000000010000000000000004' => $moment - 60, '000000010000000000000005' => $moment + 30, '000000010000000000000006' => $moment + 90]))]);
    $this->ssh->respondTo("df -P -B1 '/var/lib'", "50000000000\n");
    historyMember($this->team);

    app()->call([new GoBackInTime($made, $copy->id, '20261216112000', ''), 'handle']);

    $uploads = $this->ssh->uploads();
    expect($made->fresh()->restore)->toMatchArray(['state' => 'done', 'error' => null, 'steps' => ['rebuilding' => 'done', 'restoring' => 'done']])
        ->and(historySaid())->toContain("'2026-12-16 11:20:00+00' 'shop' '/var/coresmith/backups/shop_back/.back-20261216112000.sql.gz' '85' '17' '5499'")
        ->and(historySaid())->toContain("'nice' '-n' '10' 'ionice' '-c' '2' '-n' '7' 'timeout' '-k' '30' '2340' 'bash'")
        ->and(preg_match_all('/^\d{8}[0-9A-F]{16} https/m', $uploads["/var/coresmith/history/back-{$made->id}/log"]))->toBe(3)
        ->and($uploads["/var/coresmith/history/back-{$made->id}/copy"])->toStartWith('536870912 https://s3.example.test/acme/' . HISTORY_FOLDER . '/' . HISTORY_LINE . "/copies/{$copy->id}/00001?");
    Http::assertSent(fn(Request $request): bool => str_contains(urldecode($request->url()), 'start-after=' . HISTORY_FOLDER . '/' . HISTORY_LINE . '/log/000000010000000000000003'));
    Notification::assertSentTo($this->team->members()->first(), DatabaseRestoreNotification::class, fn(DatabaseRestoreNotification $mail): bool => $mail->toMail($this->team->members()->first())->subject === 'shop_back holds shop as it was at Dec 16, 11:20 UTC');
});

test('moments on one server are rebuilt one at a time, each only once', function () {
    Notification::fake();
    $history = historyOn($this->server);
    $copy = historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:58:55');
    $make = fn(string $name, array $restore = []): ManagedDatabase => ManagedDatabase::factory()->for($this->server)->for($this->team)->create(['type' => DatabaseType::Postgresql, 'name' => $name, 'db_user' => $name, 'status' => ManagedDatabase::CREATING, 'restore' => ['state' => 'running', 'stamp' => '20261216112000', 'step' => 'queued', 'copy_of' => 'shop', 'back' => true, ...$restore]]);
    $first = new GoBackInTime($make('shop_back'), $copy->id, '20261216112000', '');
    $second = new GoBackInTime($make('shop_back_2'), $copy->id, '20261216112000', '');
    expect($first->middleware()[0]->getLockKey($first))->toBe($second->middleware()[0]->getLockKey($second));

    $half = $make('shop_back_3', ['began_at' => now()->subHour()->toIso8601String()]);
    app()->call([new GoBackInTime($half, $copy->id, '20261216112000', ''), 'handle']);
    expect($half->fresh()->restore)->toMatchArray(['state' => 'failed', 'error' => "Making shop_back_3 stopped before it finished, so delete it and try again. shop wasn't touched."])
        ->and($this->ssh->commands())->toBe([]);

    $copy->delete();
    app()->call([$first, 'handle']);
    expect($first->database->fresh()->restore)->toMatchArray(['state' => 'failed', 'error' => 'Coresmith no longer keeps that moment. Delete shop_back, then pick another minute.']);
});

test('a hole in the bucket is refused instead of going back further than asked', function (array $pieces, string $error) {
    $history = historyOn($this->server);
    $copy = historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:58:55');
    Http::fake(['s3.example.test/*' => Http::response(historyListing($pieces))]);

    expect(fn() => app(HistoryBucket::class)->logUpTo($this->team->backupDestination()->first(), $copy, CarbonImmutable::parse('2026-12-16 11:20:00', 'UTC')->getTimestamp()))->toThrow(HistoryRefused::class, $error);
})->with([
    'in the middle' => [['000000010000000000000003' => 1797410000, '000000010000000000000005' => 1797420900], "Some of PostgreSQL's changes are missing from the bucket, so Coresmith can't rebuild that moment. The last one before the hole is Dec 16, 08:33."],
    'at the start' => [['000000010000000000000004' => 1797410000], "Some of PostgreSQL's changes are missing from the bucket, so Coresmith can't rebuild that moment. Pick a later one."],
    'all of it' => [[], "PostgreSQL's changes from that time aren't in the bucket any more, so Coresmith can't rebuild it. Pick a later moment."],
]);

test('what a rebuild runs into is said in plain words', function (string $output, string $error) {
    Notification::fake();
    $history = historyOn($this->server);
    $copy = historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:58:55');
    $made = ManagedDatabase::factory()->for($this->server)->for($this->team)->create(['type' => DatabaseType::Postgresql, 'name' => 'shop_back', 'db_user' => 'shop_back', 'status' => ManagedDatabase::CREATING, 'restore' => ['state' => 'running', 'stamp' => '20261216112000', 'copy_of' => 'shop', 'back' => true]]);
    Http::fake(['s3.example.test/*' => Http::response(historyListing(['000000010000000000000003' => 1797420900]))]);
    $this->ssh->respondTo("df -P -B1 '/var/lib'", $output === 'full' ? "2000000000\n" : "50000000000\n")->respondTo('recovery_target_time', $output, 1);

    app()->call([new GoBackInTime($made, $copy->id, '20261216112000', ''), 'handle']);

    expect($made->fresh()->restore)->toMatchArray(['state' => 'failed', 'error' => $error]);
})->with([
    'the version is gone' => ["@@stopped gone\n", "PostgreSQL 17 isn't on db-01, and this moment was kept by that version."],
    'it did not exist yet' => ["@@stopped missing\n", "shop didn't exist yet at that moment. Pick a later one."],
    'it filled the disk' => ["@@stopped full\n", "There isn't room for it on db-01. Free some space, then try again."],
    'the log would not replay' => ["@@said FATAL:  could not access file\n@@stopped log\n", "PostgreSQL couldn't replay its changes up to that moment. It said: FATAL:  could not access file"],
    'a locale nobody can install' => ["@@said en_US.UTF-8\n@@stopped locale\n", "shop was made with the locale en_US.UTF-8, and Coresmith couldn't install that on db-01. Install it there, then try again."],
    'no room' => ['full', "There isn't room on db-01 to rebuild that moment. Coresmith needs 3.1 GB free for a while, for a copy of every PostgreSQL database there. Free some space, then delete this one and try again."],
]);

test('what is older than a week goes, but never the copy that week still needs or a line that just began', function () {
    $history = historyOn($this->server);
    $gone = historyCopy($history, '2026-12-07 02:40:00', '2026-12-16 11:58:55', ['starts_at' => '000000010000000000000001']);
    $needed = historyCopy($history, '2026-12-09 02:40:00', '2026-12-16 11:58:55', ['starts_at' => '000000010000000000000003']);
    $newest = historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:58:55', ['starts_at' => '000000010000000000000009']);
    $old = '01kbaaaaaaaaaaaaaaaaaaaaaa';
    $over = historyCopy($history, '2026-12-01 02:40:00', '2026-12-08 02:00:00', ['line' => $old]);
    $line = HISTORY_LINE;
    $new = Str::lower((string) Str::ulid(now()->addSecond()));
    $goes = ["{$line}/log/000000010000000000000001.1.gz", "{$line}/log/000000010000000000000002.2.gz", "{$line}/copies/{$gone->id}/00001", "{$line}/copies/{$gone->id}/00002", "{$old}/log/0000000100000000000000F1.1.gz", "{$old}/copies/{$over->id}/00001", '01kb9999999999999999999999/log/000000010000000000000007.1.gz'];
    $stays = ["{$line}/log/000000010000000000000003.3.gz", "{$line}/copies/{$needed->id}/00001", "{$line}/copies/{$newest->id}/00001", "{$line}/copies/{$new}/00001", "{$new}/log/000000010000000000000001.1.gz"];
    $deleted = historyDeletes([...$goes, ...$stays]);

    app()->call([new ClearHistory($history), 'handle']);

    expect($history->copies()->pluck('id')->sort()->values()->all())->toBe(collect([$needed->id, $newest->id])->sort()->values()->all())
        ->and($deleted->sort(SORT_STRING)->values()->all())->toBe(collect($goes)->sort(SORT_STRING)->values()->all());
});

test('turning it off stops the log, clears the server and empties the bucket', function () {
    Queue::fake();
    $history = historyOn($this->server);
    historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:58:55');
    Http::fake(fn(Request $request) => Http::response($request->method() === 'DELETE' ? '' : historyListing(['000000010000000000000001' => 1]), $request->method() === 'DELETE' ? 204 : 200));

    $this->actingAs(historyMember($this->team))->delete(route('servers.databases.history.destroy', [$this->server, $this->shop]))->assertSessionHas('success', 'Turning it off. Coresmith deletes the copies from your bucket too.');
    Queue::assertPushed(EndHistory::class);
    expect($history->refresh()->state)->toBe(DatabaseHistory::STOPPING);

    app()->call([new EndHistory($history), 'handle']);

    expect(DatabaseHistory::query()->count())->toBe(0)->and(DatabaseHistoryCopy::query()->count())->toBe(0)
        ->and(historySaid())->toContain('/bin/true')->toContain('rm -rf ~postgres/coresmith-log');
    Http::assertSent(fn(Request $request): bool => $request->method() === 'DELETE');
});

test('a bucket with more than one run can empty is emptied before the history is forgotten', function () {
    $history = historyOn($this->server);
    $names = array_map(fn(int $number): string => HISTORY_LINE . '/log/' . sprintf('00000001%016X', $number) . '.1.gz', range(1, 1100));
    $deleted = historyDeletes($names, fn() => $this->travel(1)->minutes());
    $job = fn(): EndHistory => (new EndHistory($history))->withFakeQueueInteractions();

    $first = $job();
    app()->call([$first, 'handle']);
    $first->assertReleased(5);
    expect($deleted)->toHaveCount(500)->and($history->fresh())->not->toBeNull()->and(historySaid())->toContain('rm -rf ~postgres/coresmith-log');

    $this->travelBack();
    $deleted = historyDeletes(array_slice($names, 500));
    app()->call([$job(), 'handle']);
    expect($deleted)->toHaveCount(600)->and($history->fresh())->toBeNull();
});

test('a bucket that refuses deletes is named when turning it off fails', function () {
    $history = historyOn($this->server, ['state' => DatabaseHistory::STOPPING]);
    (new EndHistory($history))->failed(OffsiteCleanupFailed::refused('Access Denied'));
    expect($history->refresh()->only(['state', 'error']))->toBe(['state' => DatabaseHistory::FAILED, 'error' => "Coresmith stopped keeping changes, but couldn't delete the copies from your bucket. Check the bucket's keys and permissions in Settings, Team, then turn this off again."]);

    $this->actingAs(historyMember($this->team))->get(route('servers.databases.show', [$this->server, $this->shop]))->assertInertia(fn(AssertableInertia $page) => $page->where('history.state', 'failed')->where('history.can_turn_off', true)->where('history.error', $history->error)->etc());
});

test('turning it off waits for an upgrade, and the upgrade does not turn it on again', function () {
    $history = historyOn($this->server, ['state' => DatabaseHistory::STOPPING]);
    $engine = DatabaseEngine::factory()->for($this->server)->create(['type' => DatabaseType::Postgresql, 'version' => '17.2', 'upgrade' => ['state' => 'running']]);

    $job = (new EndHistory($history))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);
    $job->assertReleased(30);

    app(DatabaseHistories::class)->restart(app(SSHConnectionManager::class)->for($this->server), $history);
    expect($this->ssh->commands())->toBe([])->and($history->fresh()->only(['state', 'line']))->toBe(['state' => DatabaseHistory::STOPPING, 'line' => HISTORY_LINE]);

    $engine->forceFill(['upgrade' => ['state' => 'done']])->save();
    Http::fake(['s3.example.test/*' => Http::response(historyObjects([]))]);
    app()->call([new EndHistory($history), 'handle']);
    expect($history->fresh())->toBeNull()->and(historySaid())->toContain('/bin/true');
});

test('one that never finished turning off is turned off again the next day', function () {
    Queue::fake();
    $history = historyOn($this->server, ['state' => DatabaseHistory::STOPPING]);
    $clears = collect(app(Schedule::class)->events())->first(fn(Event $event): bool => $event->description === 'coresmith:clear-database-histories');

    $clears->run(app());
    Queue::assertPushed(EndHistory::class, fn(EndHistory $job): bool => $job->history->is($history));
    Queue::assertNotPushed(ClearHistory::class);
});

test('a bucket that changes starts over, one put back brings its minutes back, and one that goes away stops it', function () {
    $history = historyOn($this->server);
    $kept = historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:58:55');
    $destination = $this->team->backupDestination()->first();
    $this->ssh->respondTo('@@engine', historyLook());
    $histories = app(DatabaseHistories::class);

    $destination->forceFill(['bucket' => 'another'])->save();
    historyKeep($history);
    expect($history->line)->not->toBe(HISTORY_LINE)
        ->and($history->copies()->whereKeyNot($kept->id)->sole()->state)->toBe(DatabaseHistoryCopy::RUNNING)
        ->and($histories->windows($history))->toBe([]);

    $this->server->forceFill(['name' => 'db-renamed'])->save();
    $destination->forceFill(['bucket' => 'acme'])->save();
    historyKeep($history);
    expect($history->folder)->toBe(HISTORY_FOLDER)->and($histories->windows($history))->toHaveCount(1);

    $destination->delete();
    historyKeep($history);
    expect($history->only(['state', 'error']))->toBe(['state' => DatabaseHistory::FAILED, 'error' => 'Connect a bucket in Settings, Team first. The changes and the copies go there.'])
        ->and(historySaid())->toContain('/bin/true');
});

test('servers with the same name never share a folder, and a renamed one keeps its own', function () {
    $history = historyOn($this->server, ['folder' => null, 'bucket' => null]);
    $twin = DatabaseHistory::query()->create(['type' => DatabaseType::Postgresql, 'server_id' => Server::factory()->for($this->team)->active()->create(['name' => 'db-01'])->id, 'state' => DatabaseHistory::STARTING]);
    $destination = $this->team->backupDestination()->first();
    expect(HistoryBucket::folder($destination, $history))->not->toBe(HistoryBucket::folder($destination, $twin));

    $this->ssh->respondTo('@@engine', historyLook(more: "@@gap\n"));
    $folder = historyKeep($history)->folder;
    $line = $history->line;
    $this->server->forceFill(['name' => 'db-renamed'])->save();
    expect(historyKeep($history)->folder)->toBe($folder)->and($history->line)->not->toBe($line);
});

test('an upgrade holds the log, then starts over on the new version', function () {
    $history = historyOn($this->server);
    historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:58:55');
    $engine = DatabaseEngine::factory()->for($this->server)->create(['type' => DatabaseType::Postgresql, 'version' => '17.2']);
    $this->ssh->respondTo('wal_segment_size', "history on replica 16777216 0 /usr/local/bin/coresmith-keep-log\n");

    app()->call([new ChangeEngineVersion($engine, 17, 18, false, []), 'handle']);

    $said = historySaid();
    expect($history->refresh()->line)->not->toBe(HISTORY_LINE)
        ->and($history->major)->toBeNull()
        ->and(strpos($said, 'echo upgrade > ~postgres/coresmith-log/gap'))->toBeLessThan(strpos($said, "find ~postgres/coresmith-log -name '*.gz' -delete"));

    $line = $history->line;
    $this->ssh->respondTo('/var/coresmith/backups', 'pg_dump: error', 1);
    app()->call([new ChangeEngineVersion($engine, 18, 19, false, []), 'handle']);
    expect($history->refresh()->line)->toBe($line);

    $engine->forceFill(['upgrade' => ['state' => 'running']])->save();
    $before = count($this->ssh->commands());
    historyKeep($history);
    expect($this->ssh->commands())->toHaveCount($before);
});

test('the daily clear keeps what a copy from before a switch reads on into, until a newer copy is enough', function (string $oldTaken, string $newTaken, string $newState, bool $ended, array $goes) {
    $after = '01kd0000000000000000000000';
    $history = historyOn($this->server, ['line' => $ended ? '01ke0000000000000000000000' : $after, 'successors' => [HISTORY_LINE => ['line' => $after, 'folder' => HISTORY_FOLDER, 'last' => '000000010000000000000004', 'first' => '000000020000000000000005', 'at' => 1797420000]]]);
    $old = historyCopy($history, $oldTaken, '2026-12-16 11:58:55', ['line' => HISTORY_LINE, 'starts_at' => '000000010000000000000003']);
    $new = historyCopy($history, $newTaken, '2026-12-16 11:58:55', ['line' => $after, 'starts_at' => '000000020000000000000007', 'state' => $newState]);
    $names = [
        'old 3' => HISTORY_LINE . '/log/000000010000000000000003.1.gz', 'old 4' => HISTORY_LINE . '/log/000000010000000000000004.2.gz', 'old copy' => HISTORY_LINE . "/copies/{$old->id}/00001",
        'turn' => "{$after}/log/00000002.history.3.gz", 'new 5' => "{$after}/log/000000020000000000000005.4.gz", 'new 6' => "{$after}/log/000000020000000000000006.5.gz", 'new 7' => "{$after}/log/000000020000000000000007.6.gz", 'new copy' => "{$after}/copies/{$new->id}/00001",
    ];
    $deleted = historyDeletes(array_values($names));

    app()->call([new ClearHistory($history), 'handle']);

    expect($deleted->sort(SORT_STRING)->values()->all())->toBe(collect($goes)->map(fn(string $name): string => $names[$name])->sort(SORT_STRING)->values()->all())
        ->and($old->fresh() === null)->toBe(in_array('old copy', $goes, true));
})->with([
    'the old copy is the one the week needs' => ['2026-12-15 02:40:00', '2026-12-16 02:40:00', DatabaseHistoryCopy::DONE, false, []],
    'the stretch after ended without a finished copy' => ['2026-12-15 02:40:00', '2026-12-16 02:40:00', DatabaseHistoryCopy::FAILED, true, ['new copy']],
    'a newer copy is enough' => ['2026-12-05 02:40:00', '2026-12-08 02:40:00', DatabaseHistoryCopy::DONE, false, ['old 3', 'old 4', 'old copy', 'turn', 'new 5', 'new 6']],
]);

test('once the plan no longer has it, what was kept ages out to the last copy', function () {
    $history = historyOn($this->server, ['state' => DatabaseHistory::FAILED, 'error' => 'Going back in time is part of Business.']);
    historyCopy($history, '2026-12-01 02:40:00', '2026-12-08 11:00:00');
    Http::fake(fn(Request $request) => Http::response($request->method() === 'DELETE' ? '' : historyListing(['000000010000000000000003' => 1]), $request->method() === 'DELETE' ? 204 : 200));

    app()->call([new ClearHistory($history), 'handle']);

    expect($history->copies()->count())->toBe(0);
    Http::assertSent(fn(Request $request): bool => $request->method() === 'DELETE' && str_contains($request->url(), '/log/000000010000000000000003'));
});

test('it stops by itself when the last PostgreSQL database on the server goes', function () {
    Queue::fake();
    $history = historyOn($this->server);
    $this->shop->delete();

    historyKeep($history);

    expect($history->state)->toBe(DatabaseHistory::STOPPING)->and($this->ssh->commands())->toBe([]);
    Queue::assertPushed(EndHistory::class, 1);
});

test('a server that comes from another Coresmith stops keeping what that one asked for', function (string $answer, bool $stops) {
    $this->ssh->respondTo('still-kept', $answer);

    app(PostgresHistory::class)->turnOffLeftover(app(SSHConnectionManager::class)->for($this->server));

    expect(str_contains(historySaid(), '/bin/true'))->toBe($stops);
})->with([['still-kept', true], ['', false]]);

test('detaching a server turns it off there and clears the bucket after', function () {
    Queue::fake();
    $history = historyOn($this->server);

    $this->actingAs(historyMember($this->team))->delete(route('servers.destroy', $this->server))->assertRedirect();

    expect(historySaid())->toContain('rm -rf ~postgres/coresmith-log')->and($history->refresh()->state)->toBe(DatabaseHistory::STOPPING);
    Queue::assertPushed(EndHistory::class, fn(EndHistory $job): bool => $job->history->is($history));
});

/**
 * @param  list<string>  $names
 * @return Collection<int, string>
 */
function historyDeletes(array $names, ?Closure $after = null): Collection
{
    $deleted = collect();
    Http::swap(new HttpFactory);
    Http::fake(function (Request $request) use ($names, $deleted, $after) {
        if ($request->method() !== 'DELETE') {
            return Http::response(historyObjects($names));
        }

        $deleted->push(Str::after(urldecode((string) parse_url($request->url(), PHP_URL_PATH)), HISTORY_FOLDER . '/'));
        $after === null || $deleted->count() % 50 !== 0 || $after();

        return Http::response('', 204);
    });

    return $deleted;
}

/**
 * @param  array<string, int>  $pieces
 */
function historyListing(array $pieces): string
{
    return historyObjects(array_map(fn(string $name, int $at): string => "{$name}.{$at}.gz", array_keys($pieces), $pieces), HISTORY_FOLDER . '/' . HISTORY_LINE . '/log/');
}

/**
 * @param  list<string>  $names
 */
function historyObjects(array $names, string $folder = HISTORY_FOLDER . '/'): string
{
    return '<?xml version="1.0"?><ListBucketResult><IsTruncated>false</IsTruncated>' . implode('', array_map(fn(string $name): string => "<Contents><Key>{$folder}{$name}</Key><Size>16384</Size></Contents>", $names)) . '</ListBucketResult>';
}

test('a switch links the old stretch to the new one, which carries the old copies on once the two meet', function (string $first, bool $meets) {
    historyBucket($this->team);
    $history = historyOn($this->server, ['last_piece' => '000000010000000000000004']);
    $old = historyCopy($history, '2026-12-16 11:00:00', '2026-12-16 11:57:00');

    app(DatabaseHistories::class)->switched($history->fresh());
    $history->refresh();

    expect($history->line)->not->toBe(HISTORY_LINE)->and($history->last_piece)->toBeNull()
        ->and($history->successors[HISTORY_LINE])->toMatchArray(['line' => $history->line, 'last' => '000000010000000000000004', 'first' => null]);

    $at = CarbonImmutable::parse('2026-12-16 11:59:10', 'UTC')->getTimestamp();
    $this->ssh->respondToSequence('@@engine', [[historyLook(['00000002.history' => $at - 5, $first => $at])], [historyLook()]])->respondTo('curl --fail-early', "@@sent 00000002.history\n@@sent {$first}\n");
    historyKeep($history);

    expect($history->successors[HISTORY_LINE]['first'])->toBe($first)->and($history->last_piece)->toBe($first)
        ->and($old->refresh()->covers_until->gt(CarbonImmutable::parse('2026-12-16 11:57:00', 'UTC')))->toBe($meets);

    historyCopy($history, '2026-12-16 11:59:30', null);
    $next = substr($first, 0, -1) . ((int) substr($first, -1) + 1);
    $later = CarbonImmutable::parse('2026-12-16 12:20:00', 'UTC')->getTimestamp();
    $this->ssh->respondToSequence('@@engine', [[historyLook([$next => $later])], [historyLook()]])->respondTo('curl --fail-early', "@@sent {$next}\n");
    $windows = app(DatabaseHistories::class)->windows(historyKeep($history));

    expect($windows)->toHaveCount($meets ? 1 : 2)->and($windows[0]['until']->format('H:i:s'))->toBe($meets ? '12:20:00' : '11:57:00');
})->with(['where they meet' => ['000000020000000000000005', true], 'with a hole between' => ['000000020000000000000007', false], 'from an older timeline' => ['000000010000000000000005', false]]);

test('the old server\'s last pieces finish its stretch and fill in where the next one began, but never from the server that is live again', function () {
    historyBucket($this->team);
    [$b, $c] = ['01kd0000000000000000000000', '01ke0000000000000000000000'];
    $history = historyOn($this->server, ['line' => $c, 'successors' => [
        HISTORY_LINE => ['line' => $b, 'folder' => HISTORY_FOLDER, 'last' => '000000010000000000000004', 'first' => null, 'at' => 1797420000],
        $b => ['line' => $c, 'folder' => HISTORY_FOLDER, 'last' => null, 'first' => '000000030000000000000007', 'at' => 1797420600],
    ]]);
    $old = Server::factory()->for($this->team)->active()->create(['name' => 'db-02']);
    $at = now()->getTimestamp();
    $this->ssh->respondTo('@@engine', historyLook(['000000020000000000000005' => $at - 60, '000000020000000000000006' => $at - 30]))->respondTo('curl --fail-early', "@@sent 000000020000000000000005\n@@sent 000000020000000000000006\n");
    $histories = app(DatabaseHistories::class);
    $ended = ['line' => $b, 'bucket' => $history->bucket, 'folder' => HISTORY_FOLDER];

    $histories->finish(app(SSHConnectionManager::class)->for($this->server), $history, $ended);
    expect($this->ssh->commands())->toBe([]);

    $histories->finish(app(SSHConnectionManager::class)->for($old), $history, $ended);
    $links = $history->fresh()->successors;

    expect($links[HISTORY_LINE]['first'])->toBe('000000020000000000000005')->and($links[$b]['last'])->toBe('000000020000000000000006')
        ->and(array_column($histories->after($history->fresh(), HISTORY_LINE), 'line'))->toBe([$b, $c]);
});

test('a switch forgets the links that no copy kept can still reach', function (string $linked, bool $kept) {
    historyBucket($this->team);
    $older = '01kb0000000000000000000000';
    $history = historyOn($this->server, ['successors' => [$older => ['line' => HISTORY_LINE, 'folder' => HISTORY_FOLDER, 'last' => '000000010000000000000002', 'first' => '000000020000000000000003', 'at' => CarbonImmutable::parse($linked, 'UTC')->getTimestamp()]]]);
    historyCopy($history, '2026-12-16 11:00:00', '2026-12-16 11:57:00', ['line' => $older]);

    app(DatabaseHistories::class)->switched($history->fresh());

    expect(array_keys($history->refresh()->successors))->toBe($kept ? [$older, HISTORY_LINE] : [HISTORY_LINE]);
})->with(['older than every copy' => ['2026-12-01 00:00:00', false], 'after the oldest copy' => ['2026-12-16 11:30:00', true]]);

test('a rebuild from before a switch reads on into the stretch after it, with the timeline the switch began', function (string $first, array $names) {
    historyBucket($this->team);
    $after = '01kd0000000000000000000000';
    $history = historyOn($this->server, ['line' => $after, 'successors' => [HISTORY_LINE => ['line' => $after, 'folder' => HISTORY_FOLDER, 'last' => '000000010000000000000004', 'first' => $first, 'at' => 1797420000]]]);
    $copy = historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:59:00', ['line' => HISTORY_LINE]);
    $moment = CarbonImmutable::parse('2026-12-16 11:58:00', 'UTC')->getTimestamp();
    $listed = [
        HISTORY_LINE => ['000000010000000000000003' => $moment - 900, '000000010000000000000004' => $moment - 600],
        $after => ['00000002.history' => $moment - 590, $first => $moment - 300, '000000020000000000000006' => $moment + 60],
    ];
    Http::fake(function (Request $request) use ($listed) {
        $line = Str::betweenFirst(urldecode($request->url()), HISTORY_FOLDER . '/', '/log/');

        return Http::response(historyObjects(array_map(fn(string $name, int $at): string => "{$name}.{$at}.gz", array_keys($listed[$line] ?? []), $listed[$line] ?? []), HISTORY_FOLDER . "/{$line}/log/"));
    });

    expect(array_column(app(HistoryBucket::class)->logUpTo($this->team->backupDestination()->first(), $copy, $moment), 'name'))->toBe($names);
})->with([
    'where they meet' => ['000000020000000000000005', ['00000002.history', '000000010000000000000003', '000000010000000000000004', '000000020000000000000005', '000000020000000000000006']],
    'with a hole between' => ['000000020000000000000007', ['000000010000000000000003', '000000010000000000000004']],
]);

test('a rebuild refuses when the stretch after a switch is gone from the bucket', function () {
    historyBucket($this->team);
    $after = '01kd0000000000000000000000';
    $moment = CarbonImmutable::parse('2026-12-16 11:58:00', 'UTC')->getTimestamp();
    $history = historyOn($this->server, ['line' => $after, 'successors' => [HISTORY_LINE => ['line' => $after, 'folder' => HISTORY_FOLDER, 'last' => '000000010000000000000004', 'first' => '000000020000000000000005', 'at' => $moment - 480]]]);
    $copy = historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:59:00', ['line' => HISTORY_LINE]);
    Http::fake(fn(Request $request) => Http::response(str_contains(urldecode($request->url()), HISTORY_LINE) ? historyListing(['000000010000000000000003' => $moment - 900, '000000010000000000000004' => $moment - 600]) : historyObjects([])));

    expect(fn() => app(HistoryBucket::class)->logUpTo($this->team->backupDestination()->first(), $copy, $moment))
        ->toThrow(HistoryRefused::class, "Some of PostgreSQL's changes are missing from the bucket, so Coresmith can't rebuild that moment. The last one before the hole is Dec 16, 11:48.");
});

test('a rebuild across a takeover leaves out what the old server wrote after the replica took over', function (int $wrote) {
    historyBucket($this->team);
    $after = '01kd0000000000000000000000';
    $history = historyOn($this->server, ['line' => $after, 'successors' => [HISTORY_LINE => ['line' => $after, 'folder' => HISTORY_FOLDER, 'last' => '000000010000000000000006', 'first' => '000000020000000000000005', 'at' => 1797420000]]]);
    $copy = historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:59:00', ['line' => HISTORY_LINE]);
    $moment = CarbonImmutable::parse('2026-12-16 11:58:00', 'UTC')->getTimestamp();
    $listed = [
        HISTORY_LINE => ['000000010000000000000003' => $moment - 900, '000000010000000000000004' => $moment - 600, '000000010000000000000005' => $moment + $wrote, '000000010000000000000006' => $moment + $wrote + 30],
        $after => ['00000002.history' => $moment - 590, '000000020000000000000005' => $moment - 300, '000000020000000000000006' => $moment + 60],
    ];
    Http::fake(function (Request $request) use ($listed) {
        $line = Str::betweenFirst(urldecode($request->url()), HISTORY_FOLDER . '/', '/log/');

        return Http::response(historyObjects(array_map(fn(string $name, int $at): string => "{$name}.{$at}.gz", array_keys($listed[$line] ?? []), $listed[$line] ?? []), HISTORY_FOLDER . "/{$line}/log/"));
    });

    expect(array_column(app(HistoryBucket::class)->logUpTo($this->team->backupDestination()->first(), $copy, $moment), 'name'))
        ->toBe(['00000002.history', '000000010000000000000003', '000000010000000000000004', '000000020000000000000005', '000000020000000000000006']);
})->with(['before the moment' => -200, 'after the moment' => 10]);
