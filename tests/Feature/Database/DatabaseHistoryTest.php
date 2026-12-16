<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Exceptions\HistoryRefused;
use App\Jobs\ChangeEngineVersion;
use App\Jobs\ClearHistory;
use App\Jobs\EndHistory;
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
use App\Services\Database\History\HistoryServer;
use App\Services\Panel\Formats;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeSSHTransport;

const HISTORY_NOW = '2026-12-16 12:00:00';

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

    return DatabaseHistory::query()->create(['server_id' => $server->id, 'state' => DatabaseHistory::ON, 'line' => 'line-a', 'bucket' => HistoryBucket::mark($destination), 'folder' => 'coresmith/northwind/db-01/postgresql-history', 'segment_bytes' => 16_777_216, 'major' => 17, ...$attributes]);
}

function historyCopy(DatabaseHistory $history, string $taken, ?string $until, array $attributes = []): DatabaseHistoryCopy
{
    return $history->copies()->create(['line' => $history->line, 'state' => DatabaseHistoryCopy::DONE, 'major' => 17, 'starts_at' => '000000010000000000000003', 'sizes' => [536_870_912, 2_048], 'bytes' => 536_872_960, 'data_bytes' => 2_000_000_000, 'taken_at' => CarbonImmutable::parse($taken, 'UTC'), 'covers_until' => $until === null ? null : CarbonImmutable::parse($until, 'UTC'), ...$attributes]);
}

function historyLook(array $pieces = [], string $more = '', ?int $now = null, string $archiver = 'on 0 0 1797422390 170012 2000000000'): string
{
    $now ??= now()->getTimestamp();

    return "@@now {$now}\n" . implode('', array_map(fn(string $name, int $at): string => "@@piece {$name} 16384 {$at}\n", array_keys($pieces), $pieces)) . '@@waiting ' . count($pieces) . "\n@@archiver {$archiver}\n{$more}";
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
    $history = DatabaseHistory::of($this->server);
    Queue::assertPushed(StartHistory::class, 1);
    expect($history->state)->toBe(DatabaseHistory::STARTING);

    $this->ssh->respondTo('wal_segment_size', HISTORY_STATE)->respondTo('@@archiver', historyLook());
    app()->call([new StartHistory($history), 'handle']);

    $said = historySaid();
    $uploads = $this->ssh->uploads();
    expect($history->refresh()->only(['state', 'error', 'segment_bytes', 'major']))->toBe(['state' => DatabaseHistory::ON, 'error' => null, 'segment_bytes' => 16_777_216, 'major' => 17])
        ->and($history->folder)->toBe('coresmith/northwind/db-01/postgresql-history')
        ->and($uploads['/usr/local/bin/coresmith-keep-log'])->toContain('gzip -3')
        ->and($said)->toContain('ALTER SYSTEM SET archive_mode')->toContain('/usr/local/bin/coresmith-keep-log "%p" "%f" 2097152')
        ->and($said)->toContain("'systemd-run' '--quiet' '--collect' '--unit=coresmith-history-copy'")
        ->and($said . implode("\n", $uploads))->not->toContain('SECRET')
        ->and(substr_count($uploads['/var/coresmith/history/addresses'], 'X-Amz-Expires=43200'))->toBe(7)
        ->and($history->copies()->sole()->only(['state', 'major', 'data_bytes']))->toBe(['state' => DatabaseHistoryCopy::RUNNING, 'major' => 17, 'data_bytes' => 2_000_000_000]);
});

test('it refuses what it cannot keep, and says why', function (string $state, string $error) {
    historyBucket($this->team);
    $history = DatabaseHistory::query()->create(['server_id' => $this->server->id, 'state' => DatabaseHistory::STARTING]);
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
    $history = DatabaseHistory::query()->create(['server_id' => $this->server->id, 'state' => DatabaseHistory::STARTING]);
    $this->ssh->respondTo('wal_segment_size', "history on replica 16777216 0 /bin/true\n")->respondTo('@@archiver', historyLook());

    app()->call([new StartHistory($history), 'handle']);

    expect($history->refresh()->state)->toBe(DatabaseHistory::ON)->and(historySaid())->toContain('SELECT pg_reload_conf();');
});

test('each minute ships what is waiting and moves the newest moment on', function () {
    $history = historyOn($this->server);
    $copy = historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:50:00');
    $at = now()->subSeconds(20)->getTimestamp();
    $this->ssh->respondTo('curl --fail-early', "@@sent 00000001000000000000000A\n@@sent 00000001000000000000000B\n")
        ->respondToSequence('@@archiver', [[historyLook(['00000001000000000000000A' => $at - 60, '00000001000000000000000B' => $at])], [historyLook()]]);

    historyKeep($history);

    $config = collect($this->ssh->uploads())->first(fn(string $content): bool => str_contains($content, 'upload-file'));
    expect($copy->refresh()->covers_until->getTimestamp())->toBe($at)
        ->and($config)->toContain('upload-file = "')->toContain('00000001000000000000000A.gz"')
        ->and($config)->toContain('/coresmith/northwind/db-01/postgresql-history/line-a/log/00000001000000000000000B.' . $at . '.gz?')
        ->and($config)->not->toContain('SECRET')
        ->and($history->error)->toBeNull();
});

test('with nothing waiting, an idle PostgreSQL is covered up to a minute ago, but not when its log is stuck', function (string $archiver, string $until) {
    $history = historyOn($this->server);
    $copy = historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:50:00');
    $this->ssh->respondTo('@@archiver', historyLook(archiver: $archiver));

    historyKeep($history);

    expect($copy->refresh()->covers_until->format('H:i:s'))->toBe($until);
})->with([
    'idle' => ['on 0 0 1797422390 170012 2000000000', '11:58:55'],
    'stuck' => ['on 4 1797422395 1797422390 170012 2000000000', '11:50:00'],
]);

test('a finished copy becomes the start of what can be gone back to', function () {
    $history = historyOn($this->server);
    $copy = $history->copies()->create(['line' => 'line-a', 'state' => DatabaseHistoryCopy::RUNNING, 'major' => 17]);
    $done = now()->subMinutes(3)->getTimestamp();
    $this->ssh->respondToSequence('@@archiver', [[historyLook(more: "@@copying\n")], [historyLook(more: "@@copy done {$done} 00000001000000000000001F 536870912,4096,\n")], [historyLook()]]);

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
    $history->copies()->create(['line' => 'line-a', 'state' => DatabaseHistoryCopy::RUNNING, 'major' => 17]);
    $this->ssh->respondTo('@@archiver', historyLook(more: "@@copy failed curl: (22) The requested URL returned error: 403\n"));

    expect(historyKeep($history)->error)->toBe("Coresmith couldn't make a full copy of PostgreSQL on db-01. It tries again in half an hour. It said: curl: (22) The requested URL returned error: 403")
        ->and(historyKeep($history)->copies()->count())->toBe(1);

    $this->travel(31)->minutes();
    expect(historyKeep($history)->copies()->where('state', DatabaseHistoryCopy::RUNNING)->count())->toBe(1)
        ->and($history->error)->toContain('couldn\'t make a full copy');

    $done = now()->getTimestamp();
    $this->ssh->respondToSequence('@@archiver', [[historyLook(more: "@@copying\n")], [historyLook(more: "@@copy done {$done} 00000001000000000000001F 4096,\n")]]);
    expect(historyKeep($history)->error)->not->toBeNull()->and(historyKeep($history)->error)->toBeNull();
});

test('the next full copy waits for the night, and a big server is copied once a week', function (string $at, array $last, bool $due) {
    $history = historyOn($this->server);
    historyCopy($history, '2026-12-15 02:40:00', '2026-12-16 11:50:00', $last);
    $this->travelTo(CarbonImmutable::parse($at, 'UTC'));
    $this->ssh->respondTo('@@archiver', historyLook());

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
    $this->ssh->respondTo('@@archiver', historyLook(more: "@@gap\n"));

    historyKeep($history);

    $fresh = $history->copies()->whereKeyNot($old->id)->sole();
    expect($history->line)->not->toBe('line-a')
        ->and($fresh->only(['line', 'state']))->toBe(['line' => $history->line, 'state' => DatabaseHistoryCopy::RUNNING])
        ->and($old->refresh()->covers_until->format('H:i'))->toBe('11:20')
        ->and(historySaid())->toContain('rm -f ~postgres/coresmith-log/gap');
});

test('trouble shows at once, is emailed after ten minutes, and once more when it works again', function () {
    Notification::fake();
    $owner = historyMember($this->team);
    $history = historyOn($this->server);
    historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:50:00');
    $waiting = historyLook(['00000001000000000000000A' => now()->getTimestamp()]);
    $this->ssh->respondTo('@@archiver', $waiting)->respondTo('curl --fail-early', "@@refused 403\n");

    expect(historyKeep($history)->error)->toBe('The bucket refused PostgreSQL\'s changes with 403. Check its keys and permissions in Settings, Team.');
    Notification::assertNothingSent();

    $this->travel(11)->minutes();
    historyKeep($history);
    historyKeep($history);
    Notification::assertSentToTimes($owner, HistoryTroubleNotification::class, 1);

    $this->ssh->respondTo('@@archiver', historyLook());
    expect(historyKeep($history)->error)->toBeNull();
    Notification::assertSentTo($owner, HistoryTroubleNotification::class, fn(HistoryTroubleNotification $mail): bool => $mail->working);
});

test('the page offers the minutes it can go back to, and joins the ones that meet', function () {
    $history = historyOn($this->server);
    historyCopy($history, '2026-12-08 02:40:00', '2026-12-13 10:15:30');
    historyCopy($history, '2026-12-13 02:40:20', '2026-12-13 10:15:30');
    historyCopy($history, '2026-12-13 11:00:10', '2026-12-16 11:58:55', ['line' => 'line-b']);

    $this->actingAs(historyMember($this->team))->get(route('servers.databases.show', [$this->server, $this->shop]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('history.state', 'on')
        ->where('history.windows', [['from' => '2026-12-09T12:01', 'until' => '2026-12-13T10:15'], ['from' => '2026-12-13T11:01', 'until' => '2026-12-16T11:58']])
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

    $this->get(route('servers.databases.show', [$this->server, $this->shop]))->assertInertia(fn(AssertableInertia $page) => $page->where('history.windows', [['from' => '2026-12-16T11:31', 'until' => '2026-12-16T11:58']])->etc());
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

    $mysql = ManagedDatabase::factory()->for($this->server)->for($this->team)->create(['type' => DatabaseType::Mysql, 'name' => 'blog', 'status' => ManagedDatabase::READY, 'is_external' => false]);
    $outside = ManagedDatabase::factory()->for($this->server)->for($this->team)->create(['type' => DatabaseType::Postgresql, 'name' => 'old', 'status' => ManagedDatabase::READY, 'is_external' => true]);
    expect($card($mysql, $owner))->toBeNull()->and($card($outside, $owner))->toBeNull();
    $this->post(route('servers.databases.history.store', [$this->server, $mysql]))->assertNotFound();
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
    Queue::assertPushed(GoBackInTime::class, fn(GoBackInTime $job): bool => $job->copy->is($copy) && $job->stamp === '20261216112000' && $job->source->is($this->shop));
});

test('a moment is rebuilt from the newest copy before it and only the log up to it', function () {
    Notification::fake();
    $history = historyOn($this->server);
    $copy = historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:58:55');
    $made = ManagedDatabase::factory()->for($this->server)->for($this->team)->create(['type' => DatabaseType::Postgresql, 'name' => 'shop_back', 'db_user' => 'shop_back', 'status' => ManagedDatabase::CREATING, 'restore' => ['state' => 'running', 'stamp' => '20261216112000', 'step' => 'queued', 'copy_of' => 'shop', 'back' => true]]);
    $moment = CarbonImmutable::parse('2026-12-16 11:20:00', 'UTC')->getTimestamp();
    Http::fake(['s3.example.test/*' => Http::response(historyListing(['000000010000000000000003' => $moment - 900, '000000010000000000000004' => $moment - 60, '000000010000000000000005' => $moment + 30, '000000010000000000000006' => $moment + 90]))]);
    $this->ssh->respondTo('df -P -B1', "50000000000\n");
    historyMember($this->team);

    app()->call([new GoBackInTime($made, $this->shop, $copy, '20261216112000', ''), 'handle']);

    $uploads = $this->ssh->uploads();
    expect($made->fresh()->restore)->toMatchArray(['state' => 'done', 'error' => null, 'steps' => ['rebuilding' => 'done', 'restoring' => 'done']])
        ->and(historySaid())->toContain("'2026-12-16 11:20:00+00' 'shop' '/var/coresmith/backups/shop_back/.back-20261216112000.sql.gz' '50000000000' '17' '5499'")
        ->and(preg_match_all('/^\d{8}[0-9A-F]{16} https/m', $uploads['/var/coresmith/history/back/log']))->toBe(3)
        ->and($uploads['/var/coresmith/history/back/copy'])->toStartWith("536870912 https://s3.example.test/acme/coresmith/northwind/db-01/postgresql-history/line-a/copies/{$copy->id}/00001?");
    Http::assertSent(fn(Request $request): bool => str_contains(urldecode($request->url()), 'start-after=coresmith/northwind/db-01/postgresql-history/line-a/log/000000010000000000000003'));
    Notification::assertSentTo($this->team->members()->first(), DatabaseRestoreNotification::class, fn(DatabaseRestoreNotification $mail): bool => $mail->toMail($this->team->members()->first())->subject === 'shop_back holds shop as it was at Dec 16, 11:20 UTC');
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
    $this->ssh->respondTo('df -P -B1', $output === 'full' ? "2000000000\n" : "50000000000\n")->respondTo('recovery_target_time', $output, 1);

    app()->call([new GoBackInTime($made, $this->shop, $copy, '20261216112000', ''), 'handle']);

    expect($made->fresh()->restore)->toMatchArray(['state' => 'failed', 'error' => $error]);
})->with([
    'the version is gone' => ["@@stopped gone\n", 'PostgreSQL 17 is no longer on db-01, and this moment was kept by that version.'],
    'it did not exist yet' => ["@@stopped missing\n", "shop didn't exist yet at that moment. Pick a later one."],
    'the log would not replay' => ["@@said FATAL:  could not access file\n@@stopped log\n", "PostgreSQL couldn't replay its changes up to that moment. It said: FATAL:  could not access file"],
    'no room' => ['full', "There isn't room on db-01 to rebuild that moment. Coresmith needs 3.1 GB free for a while, for a copy of every PostgreSQL database there. Free some space, then delete this one and try again."],
]);

test('what is older than a week goes, but never the copy that week still needs', function () {
    $history = historyOn($this->server);
    $gone = historyCopy($history, '2026-12-07 02:40:00', '2026-12-16 11:58:55', ['starts_at' => '000000010000000000000001']);
    $needed = historyCopy($history, '2026-12-09 02:40:00', '2026-12-16 11:58:55', ['starts_at' => '000000010000000000000003']);
    $newest = historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:58:55', ['starts_at' => '000000010000000000000009']);
    $over = historyCopy($history, '2026-12-01 02:40:00', '2026-12-08 02:00:00', ['line' => 'line-0']);
    $deleted = [];
    Http::fake(function (Request $request) use (&$deleted, $gone, $over) {
        $url = urldecode($request->url());

        if ($request->method() === 'DELETE') {
            $deleted[] = basename((string) parse_url($url, PHP_URL_PATH));

            return Http::response('', 204);
        }

        return Http::response(match (true) {
            str_contains($url, $gone->id), str_contains($url, $over->id) => historyObjects(['00001', '00002'], 'copies/x/'),
            str_contains($url, 'line-0/log') => historyListing(['0000000100000000000000F1' => 1]),
            default => historyListing(['000000010000000000000001' => 1, '000000010000000000000002' => 2, '000000010000000000000003' => 3]),
        });
    });

    app()->call([new ClearHistory($history), 'handle']);

    expect($history->copies()->pluck('id')->sort()->values()->all())->toBe(collect([$needed->id, $newest->id])->sort()->values()->all())
        ->and(collect($deleted)->sort(SORT_STRING)->values()->all())->toBe(['000000010000000000000001.1.gz', '000000010000000000000002.2.gz', '0000000100000000000000F1.1.gz', '00001', '00001', '00002', '00002']);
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

test('a bucket that changes starts over, and one that goes away stops it', function () {
    $history = historyOn($this->server);
    historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:58:55');
    $this->team->backupDestination()->first()->forceFill(['bucket' => 'another'])->save();
    $this->ssh->respondTo('@@archiver', historyLook());

    historyKeep($history);
    expect($history->line)->not->toBe('line-a')->and($history->copies()->sole()->state)->toBe(DatabaseHistoryCopy::RUNNING);

    $this->team->backupDestination()->first()->delete();
    historyKeep($history);
    expect($history->only(['state', 'error']))->toBe(['state' => DatabaseHistory::FAILED, 'error' => 'Connect a bucket in Settings, Team first. The changes and the copies go there.'])
        ->and(historySaid())->toContain('/bin/true');
});

test('an upgrade holds the log, then starts over on the new version', function () {
    $history = historyOn($this->server);
    historyCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:58:55');
    $engine = DatabaseEngine::factory()->for($this->server)->create(['type' => DatabaseType::Postgresql, 'version' => '17.2']);
    $this->ssh->respondTo('wal_segment_size', "history on replica 16777216 0 /usr/local/bin/coresmith-keep-log\n");

    app()->call([new ChangeEngineVersion($engine, 17, 18, false, []), 'handle']);

    $said = historySaid();
    expect($history->refresh()->line)->not->toBe('line-a')
        ->and($history->major)->toBeNull()
        ->and(strpos($said, 'echo upgrade > ~postgres/coresmith-log/gap'))->toBeLessThan(strpos($said, 'rm -f ~postgres/coresmith-log/*.gz'));

    $line = $history->line;
    $this->ssh->respondTo('/var/coresmith/backups', 'pg_dump: error', 1);
    app()->call([new ChangeEngineVersion($engine, 18, 19, false, []), 'handle']);
    expect($history->refresh()->line)->toBe($line);

    $engine->forceFill(['upgrade' => ['state' => 'running']])->save();
    $before = count($this->ssh->commands());
    historyKeep($history);
    expect($this->ssh->commands())->toHaveCount($before);
});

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

    app(HistoryServer::class)->turnOffLeftover(app(SSHConnectionManager::class)->for($this->server));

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
 * @param  array<string, int>  $pieces
 */
function historyListing(array $pieces): string
{
    return historyObjects(array_map(fn(string $name, int $at): string => "{$name}.{$at}.gz", array_keys($pieces), $pieces), 'coresmith/northwind/db-01/postgresql-history/line-a/log/');
}

/**
 * @param  list<string>  $names
 */
function historyObjects(array $names, string $folder): string
{
    return '<?xml version="1.0"?><ListBucketResult><IsTruncated>false</IsTruncated>' . implode('', array_map(fn(string $name): string => "<Contents><Key>{$folder}{$name}</Key><Size>16384</Size></Contents>", $names)) . '</ListBucketResult>';
}
