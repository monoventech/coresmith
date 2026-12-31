<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Exceptions\HistoryRefused;
use App\Jobs\EndHistory;
use App\Jobs\FinishHistory;
use App\Jobs\GoBackInTime;
use App\Jobs\KeepHistory;
use App\Jobs\StartHistory;
use App\Models\BackupDestination;
use App\Models\DatabaseHistory;
use App\Models\DatabaseHistoryCopy;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Notifications\HistoryTroubleNotification;
use App\Services\Database\DatabaseManager;
use App\Services\Database\History\DatabaseHistories;
use App\Services\Database\History\HistoryBucket;
use App\Services\Database\History\LogStep;
use App\Services\Database\History\MysqlHistory;
use App\Services\Database\History\MysqlHistoryScripts;
use App\Services\Panel\ActivityFeed;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

const MYSQL_HISTORY_LINE = '01kc0000000000000000000000';

const MYSQL_HISTORY_STATE = 'echo "@@log $(value log_bin)';

const MYSQL_HISTORY_FOLDER = 'coresmith/northwind/db-01/mysql-history/01kbzzzzzzzzzzzzzzzzzzzzzz';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 12:00:00', 'UTC'));
    $this->team = Team::factory()->create(['slug' => 'northwind', 'name' => 'Northwind']);
    $this->server = Server::factory()->for($this->team)->active()->create(['name' => 'db-01', 'os_name' => 'ubuntu', 'ssh_user' => 'root', 'host_key_fingerprint' => null]);
    $this->blog = ManagedDatabase::factory()->for($this->server)->for($this->team)->create(['type' => DatabaseType::Mysql, 'name' => 'blog', 'db_user' => 'blog', 'db_password' => 'sekret', 'port' => 3306, 'status' => ManagedDatabase::READY, 'is_external' => false, 'created_at' => '2026-11-01 00:00:00']);
    $this->ssh = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $this->ssh);
    BackupDestination::factory()->create(['team_id' => $this->team->id, 'endpoint' => 'https://s3.example.test', 'region' => 'eu-1', 'bucket' => 'acme', 'prefix' => 'coresmith', 'path_style' => true, 'access_key_id' => 'KEY', 'secret_access_key' => 'SECRET']);
});

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

function mysqlHistoryOwner(Team $team): User
{
    $user = User::factory()->create(['current_team_id' => $team->id]);
    $team->members()->attach($user, ['role' => TeamRole::Owner->value, 'sees_everything' => true]);

    return $user->fresh();
}

function mysqlHistoryOn(Server $server, array $attributes = []): DatabaseHistory
{
    return DatabaseHistory::query()->create(['server_id' => $server->id, 'type' => DatabaseType::Mysql, 'state' => DatabaseHistory::ON, 'line' => MYSQL_HISTORY_LINE, 'bucket' => HistoryBucket::mark($server->team->backupDestination()->first()), 'folder' => MYSQL_HISTORY_FOLDER, 'major' => 800, ...$attributes]);
}

function mysqlHistoryCopy(DatabaseHistory $history, string $taken, ?string $until, array $attributes = []): DatabaseHistoryCopy
{
    return $history->copies()->forceCreate(['id' => Str::lower((string) Str::ulid(CarbonImmutable::parse($taken, 'UTC'))), 'line' => $history->line, 'bucket' => $history->bucket, 'folder' => $history->folder, 'state' => DatabaseHistoryCopy::DONE, 'major' => 800, 'starts_at' => '0000000012', 'sizes' => [4_096], 'bytes' => 4_096, 'data_bytes' => 2_000_000_000, 'taken_at' => CarbonImmutable::parse($taken, 'UTC'), 'covers_until' => $until === null ? null : CarbonImmutable::parse($until, 'UTC'), ...$attributes]);
}

/**
 * @param  array<string, array{int, int}>  $pieces
 */
function mysqlHistoryLook(array $pieces = [], string $more = '', string $engine = '1 0 0 800 2000000000'): string
{
    return '@@now ' . now()->getTimestamp() . "\n" . implode('', array_map(fn(string $name, array $piece): string => "@@piece {$name} {$piece[0]} {$piece[1]}\n", array_keys($pieces), $pieces)) . '@@waiting ' . count($pieces) . "\n@@engine {$engine}\n@@disk 40\n{$more}";
}

function mysqlHistoryPiece(int $file, int $piece, int $from, int $to): string
{
    return sprintf('%010d.%010d.%012d-%012d', $file, $piece, $from, $to);
}

/**
 * @param  array<string, int>  $pieces
 */
function mysqlHistoryListing(array $pieces): string
{
    return '<?xml version="1.0"?><ListBucketResult><IsTruncated>false</IsTruncated>' . implode('', array_map(fn(string $name, int $at): string => '<Contents><Key>' . MYSQL_HISTORY_FOLDER . '/' . MYSQL_HISTORY_LINE . "/log/{$name}.{$at}.gz</Key><Size>400</Size></Contents>", array_keys($pieces), $pieces)) . '</ListBucketResult>';
}

function mysqlHistoryKeep(DatabaseHistory $history): DatabaseHistory
{
    app()->call([new KeepHistory($history), 'handle']);

    return $history->refresh();
}

function mysqlHistorySaid(): string
{
    return implode("\n", test()->ssh->commands());
}

function mysqlHistoryBack(Server $server): ManagedDatabase
{
    return ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => DatabaseType::Mysql, 'name' => 'blog_back', 'db_user' => 'blog_back', 'status' => ManagedDatabase::CREATING, 'restore' => ['state' => 'running', 'stamp' => '20261216112000', 'step' => 'queued', 'copy_of' => 'blog', 'back' => true]]);
}

test('on MySQL it starts without a restart, and PostgreSQL on the same server is left alone', function () {
    $shop = ManagedDatabase::factory()->for($this->server)->for($this->team)->create(['type' => DatabaseType::Postgresql, 'name' => 'shop', 'status' => ManagedDatabase::READY, 'is_external' => false]);
    $this->actingAs(mysqlHistoryOwner($this->team))->get(route('servers.databases.show', [$this->server, $this->blog]))->assertInertia(fn(AssertableInertia $page) => $page->where('history.engine', 'MySQL')->where('history.restarts', false)->where('history.state', 'off')->etc());
    Queue::fake();
    $this->post(route('servers.databases.history.store', [$this->server, $this->blog]))->assertSessionHas('success', "Turning it on for db-01's MySQL databases.");
    $history = DatabaseHistory::of($this->server, DatabaseType::Mysql);
    $this->ssh->respondTo(MYSQL_HISTORY_STATE, "@@log ON ROW\n")->respondTo('@@engine', mysqlHistoryLook());

    app()->call([new StartHistory($history), 'handle']);

    $said = mysqlHistorySaid();
    expect($history->refresh()->only(['state', 'error', 'segment_bytes', 'major']))->toBe(['state' => DatabaseHistory::ON, 'error' => null, 'segment_bytes' => null, 'major' => 800])
        ->and($history->folder)->toBe("coresmith/northwind/db-01/mysql-history/{$history->id}")
        ->and($said)->not->toContain('systemctl restart')->not->toContain('coresmith-history.cnf')
        ->and($said)->toContain("'--unit=coresmith-history-mysql'")->toContain("'--property=OOMScoreAdjust=1000'")->toContain("'bash' '/var/coresmith/history-mysql/copy' '/var/coresmith/history-mysql' '{$history->copies()->sole()->id}' '67108864'")->toContain("'--setenv=HOME=/root'")
        ->and(strpos($said, 'FLUSH BINARY LOGS'))->toBeLessThan(strpos($said, 'systemd-run'))
        ->and(implode("\n", $this->ssh->uploads()))->not->toContain('SECRET')
        ->and($history->copies()->sole()->only(['state', 'major']))->toBe(['state' => DatabaseHistoryCopy::RUNNING, 'major' => 800])
        ->and(DatabaseHistory::of($this->server, DatabaseType::Postgresql))->toBeNull();

    $this->get(route('servers.databases.show', [$this->server, $shop]))->assertInertia(fn(AssertableInertia $page) => $page->where('history.engine', 'PostgreSQL')->where('history.restarts', true)->where('history.state', 'off')->etc());
    expect((new ActivityFeed)->forTeam($this->team)[0]['parts'][0]['text'])->toBe('Going back in time turned on for MySQL on ');
});

test('MariaDB gets its log, the tool that copies it and one restart', function () {
    $this->server->forceFill(['os_name' => 'debian'])->save();
    $history = DatabaseHistory::query()->create(['server_id' => $this->server->id, 'type' => DatabaseType::Mysql, 'state' => DatabaseHistory::STARTING]);
    $this->ssh->respondTo(MYSQL_HISTORY_STATE, "@@log OFF MIXED\n@@install\n")->respondTo('@@engine', mysqlHistoryLook(engine: '1 0 0 1108 2000000000'));

    app()->call([new StartHistory($history), 'handle']);

    $commands = collect($this->ssh->commands());
    $install = $commands->search(fn(string $command): bool => str_contains($command, 'mariadb-backup=$(dpkg-query'));
    $settings = $commands->search(fn(string $command): bool => str_contains($command, "'/etc/mysql/mariadb.conf.d/coresmith-history.cnf' 'mysql'"));
    expect($history->refresh()->only(['state', 'major']))->toBe(['state' => DatabaseHistory::ON, 'major' => 1108])
        ->and($install)->toBeInt()->toBeLessThan($settings)
        ->and($commands[$settings])->toContain("log_bin = coresmith-log\nbinlog_format = ROW\nsync_binlog = 1")->toContain('log_bin_trust_function_creators = 1')->toContain("'SELECT @@log_bin'");

    $this->actingAs(mysqlHistoryOwner($this->team))->get(route('servers.databases.show', [$this->server, $this->blog]))->assertInertia(fn(AssertableInertia $page) => $page->where('history.engine', 'MariaDB')->where('history.restarts', true)->etc());
});

test('MariaDB that keeps a log of its own is not restarted, and a tool that will not install is named', function () {
    $this->server->forceFill(['os_name' => 'amzn'])->save();
    $history = DatabaseHistory::query()->create(['server_id' => $this->server->id, 'type' => DatabaseType::Mysql, 'state' => DatabaseHistory::STARTING]);
    $this->ssh->respondTo(MYSQL_HISTORY_STATE, "@@log ON ROW\n@@install\n")->respondTo('dpkg-query', "@@said E: Unable to locate package mariadb-backup\n", 1);

    app()->call([new StartHistory($history), 'handle']);
    expect($history->refresh()->only(['state', 'error']))->toBe(['state' => DatabaseHistory::FAILED, 'error' => "db-01 couldn't install mariadb-backup, which copies MariaDB while it runs. It said: E: Unable to locate package mariadb-backup"]);

    $this->ssh->respondTo(MYSQL_HISTORY_STATE, "@@log ON ROW\n")->respondTo('@@engine', mysqlHistoryLook(engine: '1 0 0 1108 2000000000'));
    app()->call([new StartHistory($history), 'handle']);
    expect($history->refresh()->state)->toBe(DatabaseHistory::ON)->and(mysqlHistorySaid())->not->toContain("'SELECT @@log_bin'");
});

test('MariaDB that still writes the log Coresmith started gets its settings back without a restart', function () {
    $this->server->forceFill(['os_name' => 'debian'])->save();
    $history = DatabaseHistory::query()->create(['server_id' => $this->server->id, 'type' => DatabaseType::Mysql, 'state' => DatabaseHistory::STARTING]);
    $this->ssh->respondTo(MYSQL_HISTORY_STATE, "@@log ON ROW\n@@ours\n")->respondTo('@@engine', mysqlHistoryLook(engine: '1 0 0 1108 2000000000'));

    app()->call([new StartHistory($history), 'handle']);

    expect($history->refresh()->state)->toBe(DatabaseHistory::ON)->and(mysqlHistorySaid())->toContain("'0' 'SELECT @@log_bin' '/etc/mysql/mariadb.conf.d/coresmith-history.cnf'");
});

test('it refuses what it cannot keep, and says what to do', function (string $os, string $state, string $error) {
    $this->server->forceFill(['os_name' => $os])->save();
    $history = DatabaseHistory::query()->create(['server_id' => $this->server->id, 'type' => DatabaseType::Mysql, 'state' => DatabaseHistory::STARTING]);
    $this->ssh->respondTo(MYSQL_HISTORY_STATE, $state);

    app()->call([new StartHistory($history), 'handle']);

    expect($history->refresh()->only(['state', 'error']))->toBe(['state' => DatabaseHistory::FAILED, 'error' => $error])
        ->and(mysqlHistorySaid())->not->toContain('systemd-run')->not->toContain("ask 'FLUSH BINARY LOGS' || exit 1");
})->with([
    'no answer' => ['ubuntu', '', "Coresmith couldn't read MySQL's settings on db-01, so nothing changed. Try again."],
    'its log is off' => ['ubuntu', "@@log OFF ROW\n", 'MySQL on db-01 has its binary log turned off (skip-log-bin or disable-log-bin in its settings). Take that out and restart MySQL, then try again.'],
    'statements, not rows' => ['ubuntu', "@@log ON STATEMENT\n", 'MySQL on db-01 has binlog_format set to STATEMENT, which records too little to go back in time. Set it to ROW, then try again.'],
    'an encrypted log' => ['ubuntu', "@@log ON ROW\n@@hidden\n", "MySQL on db-01 encrypts its binary log, so Coresmith can't keep it."],
    'databases left out' => ['debian', "@@log ON ROW\n@@partial\n", 'MariaDB on db-01 leaves some databases out of its binary log (binlog-do-db or binlog-ignore-db), so going back would miss changes. Take that out, then try again.'],
    'no plugin to copy with' => ['rocky', "@@log ON ROW\n@@bare\n", 'MySQL on db-01 came without mysql_clone, the plugin that copies it while it runs. Install MySQL from its usual packages, then try again.'],
    'tables kept in another folder' => ['debian', "@@log ON ROW\n@@elsewhere\n", "MariaDB on db-01 keeps some of its data in other folders, and Coresmith can't copy those yet."],
    'a table a copy cannot hold' => ['ubuntu', "@@log ON ROW\n@@table blog.sessions MEMORY\n", "blog.sessions uses MEMORY, and MySQL can't copy that kind of table while it runs. Change it to InnoDB (ALTER TABLE blog.sessions ENGINE=InnoDB). Then try again."],
]);

test("each minute's look at MySQL's log and what it sends leave nothing in the audit log", function () {
    $history = mysqlHistoryOn($this->server);
    mysqlHistoryCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:50:00');
    $end = mysqlHistoryPiece(12, 8, 0, 2_891_136);
    $this->ssh->respondTo('curl --fail-early', "@@sent {$end}\n")
        ->respondToSequence('@@engine', [[mysqlHistoryLook([$end => [2_891_136, now()->getTimestamp()]])], [mysqlHistoryLook()]]);

    app(DatabaseHistories::class)->keep(app(SSHConnectionManager::class)->for($this->server), $history);

    expect(implode("\n", $this->ssh->commands()))->toContain('@@engine')->toContain('curl --fail-early')
        ->and(Activity::query()->where('description', SSHConnection::COMMAND_ACTIVITY)->get()->map(fn(Activity $activity): string => (string) $activity->properties['command'])->all())->toBe([]);
});

test('each minute sends the new part of the log, and only its end moves the newest moment on', function () {
    $history = mysqlHistoryOn($this->server);
    $copy = mysqlHistoryCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:50:00');
    $cut = mysqlHistoryPiece(12, 7, 0, 67_108_864);
    $end = mysqlHistoryPiece(12, 8, 67_108_864, 70_000_000);
    $at = now()->getTimestamp();
    $this->ssh->respondToSequence('curl --fail-early', [["@@sent {$cut}\n"], ["@@sent {$end}\n"]])
        ->respondToSequence('@@engine', [[mysqlHistoryLook([$cut => [67_108_864, 0], $end => [2_891_136, $at]])], [mysqlHistoryLook([$end => [2_891_136, $at]], "@@gap\n")], [mysqlHistoryLook(more: "@@gap\n")]]);

    app(DatabaseHistories::class)->keep(app(SSHConnectionManager::class)->for($this->server), $history);

    $config = collect($this->ssh->uploads())->first(fn(string $content): bool => str_contains($content, 'upload-file'));
    expect($config)->toContain("upload-file = \"/var/coresmith/history-mysql/send/{$end}.gz\"")->toContain('/' . MYSQL_HISTORY_FOLDER . '/' . MYSQL_HISTORY_LINE . "/log/{$end}.{$at}.gz?")->toContain("\nfail\n")->not->toContain('SECRET')
        ->and($copy->refresh()->covers_until->getTimestamp())->toBe($at)
        ->and($copy->log_bytes)->toBe(70_000_000);
});

test('part of a big change alone never counts as reaching the bucket', function () {
    $history = mysqlHistoryOn($this->server);
    $copy = mysqlHistoryCopy($history, '2026-12-16 11:58:00', null);
    $cut = mysqlHistoryPiece(12, 1, 0, 67_108_864);
    $end = mysqlHistoryPiece(12, 2, 67_108_864, 70_000_000);
    $rest = [$end => [2_891_136, now()->getTimestamp()]];
    $this->ssh->respondToSequence('curl --fail-early', [["@@sent {$cut}\n"], ["@@refused 503\n"]])->respondToSequence('@@engine', [[mysqlHistoryLook([$cut => [67_108_864, 0], ...$rest])], [mysqlHistoryLook($rest)]]);

    expect(mysqlHistoryKeep($history)->error)->toBe("The bucket answered 503, so MySQL's changes wait on db-01. Coresmith tries again every minute.")
        ->and($copy->refresh()->covers_until)->toBeNull()->and($copy->log_bytes)->toBe(67_108_864);
});

test('a log that cannot be read is never taken for one that was sent', function () {
    $history = mysqlHistoryOn($this->server);
    $copy = mysqlHistoryCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:59:00');
    $this->ssh->respondTo('@@engine', mysqlHistoryLook(engine: '0 0 0 800 2000000000'));

    expect(mysqlHistoryKeep($history)->error)->toBe('MySQL on db-01 stopped recording its changes for Coresmith. Turn this off and on again.')
        ->and($copy->refresh()->covers_until->format('H:i:s'))->toBe('11:59:00');
});

test('an earlier upload that still runs is left to finish, and the next minute carries on', function () {
    $history = mysqlHistoryOn($this->server);
    $copy = mysqlHistoryCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:58:00');
    $this->ssh->respondTo('curl --fail-early', "@@busy\n")->respondTo('@@engine', mysqlHistoryLook([mysqlHistoryPiece(12, 5, 0, 900) => [900, now()->getTimestamp()]]));

    expect(mysqlHistoryKeep($history)->error)->toBeNull()->and($copy->refresh()->covers_until->format('H:i:s'))->toBe('11:58:00')->and($copy->log_bytes)->toBe(0);
});

test('an idle MySQL is covered up to this moment', function () {
    $history = mysqlHistoryOn($this->server);
    $copy = mysqlHistoryCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:50:00');
    $this->ssh->respondTo('@@engine', mysqlHistoryLook());

    mysqlHistoryKeep($history);

    expect($copy->refresh()->covers_until->format('H:i:s'))->toBe('12:00:00');
});

test('a busy MySQL is copied again before its changes take too long to replay', function (int $logged, string $taken, bool $due) {
    $history = mysqlHistoryOn($this->server);
    mysqlHistoryCopy($history, $taken, '2026-12-16 11:50:00', ['log_bytes' => $logged]);
    $this->ssh->respondTo('@@engine', mysqlHistoryLook());

    mysqlHistoryKeep($history);

    expect($history->copies()->where('state', DatabaseHistoryCopy::RUNNING)->exists())->toBe($due);
})->with([
    'a quiet day' => [500_000_000, '2026-12-16 02:40:00', false],
    'two gigabytes of changes' => [2_200_000_000, '2026-12-16 02:40:00', true],
    'as many, but copied three hours ago' => [2_200_000_000, '2026-12-16 09:00:00', false],
]);

test('a table the copy cannot hold is named with the way out', function () {
    $history = mysqlHistoryOn($this->server);
    $copy = $history->copies()->create(['line' => MYSQL_HISTORY_LINE, 'bucket' => $history->bucket, 'folder' => MYSQL_HISTORY_FOLDER, 'state' => DatabaseHistoryCopy::RUNNING, 'major' => 800]);
    $this->ssh->respondTo('@@engine', mysqlHistoryLook(more: "@@copy failed {$copy->id} table blog.sessions MyISAM\n"));

    expect(mysqlHistoryKeep($history)->error)->toBe("Coresmith couldn't make a full copy of MySQL on db-01. blog.sessions uses MyISAM, and MySQL can't copy that kind of table while it runs. Change it to InnoDB (ALTER TABLE blog.sessions ENGINE=InnoDB). Coresmith tries again in half an hour.");
});

test('a table put in another folder later stops the next copy, not the live server', function () {
    $this->server->forceFill(['os_name' => 'debian'])->save();
    $history = mysqlHistoryOn($this->server);
    $copy = $history->copies()->create(['line' => MYSQL_HISTORY_LINE, 'bucket' => $history->bucket, 'folder' => MYSQL_HISTORY_FOLDER, 'state' => DatabaseHistoryCopy::RUNNING, 'major' => 1108]);
    $this->ssh->respondTo('@@engine', mysqlHistoryLook(more: "@@copy failed {$copy->id} elsewhere\n"));

    expect(mysqlHistoryKeep($history)->error)->toBe("Coresmith couldn't make a full copy of MariaDB on db-01. MariaDB on db-01 keeps some of its data in other folders, and Coresmith can't copy those yet. Coresmith tries again in half an hour.");
});

test('a finished copy starts at the log it opened', function () {
    $history = mysqlHistoryOn($this->server);
    $copy = $history->copies()->create(['line' => MYSQL_HISTORY_LINE, 'bucket' => $history->bucket, 'folder' => MYSQL_HISTORY_FOLDER, 'state' => DatabaseHistoryCopy::RUNNING, 'major' => 800]);
    $done = now()->subMinutes(2)->getTimestamp();
    $this->ssh->respondTo('@@engine', mysqlHistoryLook(more: "@@copy done {$copy->id} {$done} 0000000013 4096,\n"));

    mysqlHistoryKeep($history);

    expect($copy->refresh()->only(['state', 'starts_at', 'sizes']))->toBe(['state' => DatabaseHistoryCopy::DONE, 'starts_at' => '0000000013', 'sizes' => [4096]])
        ->and($copy->covers_until->format('H:i:s'))->toBe('12:00:00');
});

test('what an earlier copy said is never taken for the new one', function () {
    $history = mysqlHistoryOn($this->server);
    $earlier = mysqlHistoryCopy($history, '2026-12-15 02:40:00', '2026-12-16 11:58:00');
    $copy = $history->copies()->create(['line' => MYSQL_HISTORY_LINE, 'bucket' => $history->bucket, 'folder' => MYSQL_HISTORY_FOLDER, 'state' => DatabaseHistoryCopy::RUNNING, 'major' => 800]);
    $this->ssh->respondTo('@@engine', mysqlHistoryLook(more: "@@copy done {$earlier->id} 1797410000 0000000013 4096,\n"));

    expect(mysqlHistoryKeep($history)->error)->toBe("Coresmith couldn't make a full copy of MySQL on db-01. It tries again in half an hour.")->and($copy->refresh()->state)->toBe(DatabaseHistoryCopy::FAILED);
});

test('the log in the bucket has to join up, piece by piece', function (?array $last, array $next, LogStep $step) {
    $copy = mysqlHistoryCopy(mysqlHistoryOn($this->server), '2026-12-16 02:40:00', '2026-12-16 11:50:00');

    expect(app(MysqlHistory::class)->step($copy, $last === null ? null : mysqlHistoryPiece(...$last), mysqlHistoryPiece(...$next)))->toBe($step);
})->with([
    'the first one' => [null, [12, 40, 0, 900], LogStep::Next],
    'a first one that begins too late' => [null, [12, 41, 900, 1200], LogStep::Hole],
    'a first one from a later log' => [null, [13, 41, 0, 900], LogStep::Hole],
    'the next in the same log' => [[12, 40, 0, 900], [12, 41, 900, 1200], LogStep::Next],
    'the next log' => [[12, 41, 900, 1200], [13, 42, 0, 300], LogStep::Next],
    'one log skipped by a restart' => [[12, 41, 900, 1200], [14, 42, 0, 300], LogStep::Next],
    'sent twice, longer the second time' => [[12, 41, 900, 1200], [12, 41, 900, 1500], LogStep::Again],
    'a missing piece' => [[12, 40, 0, 900], [12, 42, 1200, 1500], LogStep::Hole],
    'the end of a log missing' => [[12, 40, 0, 900], [13, 42, 0, 300], LogStep::Hole],
    'a next one that does not join' => [[12, 40, 0, 900], [12, 41, 1000, 1500], LogStep::Hole],
]);

test('only the log up to the moment is brought back, with the longer of two pieces sent twice', function () {
    $copy = mysqlHistoryCopy(mysqlHistoryOn($this->server), '2026-12-16 02:40:00', '2026-12-16 11:50:00');
    $moment = CarbonImmutable::parse('2026-12-16 11:20:00', 'UTC')->getTimestamp();
    Http::fake(['s3.example.test/*' => Http::response(mysqlHistoryListing([
        mysqlHistoryPiece(12, 5, 0, 900) => $moment - 120,
        mysqlHistoryPiece(12, 6, 900, 1200) => $moment - 60,
        mysqlHistoryPiece(12, 6, 900, 1500) => $moment - 30,
        mysqlHistoryPiece(13, 7, 0, 67_108_864) => 0,
        mysqlHistoryPiece(13, 8, 67_108_864, 70_000_000) => $moment + 20,
        mysqlHistoryPiece(13, 10, 80_000_000, 90_000_000) => $moment + 90,
    ]))]);

    $log = app(HistoryBucket::class)->logUpTo($this->team->backupDestination()->first(), $copy, $moment);

    expect(array_column($log, 'name'))->toBe([mysqlHistoryPiece(12, 5, 0, 900), mysqlHistoryPiece(12, 6, 900, 1500), mysqlHistoryPiece(13, 7, 0, 67_108_864), mysqlHistoryPiece(13, 8, 67_108_864, 70_000_000)])
        ->and(array_column($log, 'at'))->toBe([$moment - 120, $moment - 30, 0, $moment + 20]);

    expect(fn() => app(HistoryBucket::class)->logUpTo($this->team->backupDestination()->first(), $copy, $moment + 60))->toThrow(HistoryRefused::class, "Some of MySQL's changes are missing from the bucket, so Coresmith can't rebuild that moment. The last one before the hole is Dec 16, 11:20.");
});

/**
 * @return array{DatabaseHistory, DatabaseHistoryCopy, int, int}
 */
function mysqlHistoryAcross(Server $server, int $moment): array
{
    $switched = $moment - 300;
    $history = mysqlHistoryOn($server, ['line' => '01kd0000000000000000000000', 'successors' => [MYSQL_HISTORY_LINE => [
        'line' => '01kd0000000000000000000000', 'folder' => MYSQL_HISTORY_FOLDER, 'last' => mysqlHistoryPiece(14, 9, 2000, 2600), 'first' => mysqlHistoryPiece(20, 1, 0, 800),
        'at' => $switched, 'start' => 'coresmith-log.000020', 'cut' => 'coresmith-log.000014:1500',
    ]]]);
    $copy = mysqlHistoryCopy($history, '2026-12-16 02:40:00', '2026-12-16 11:58:00', ['line' => MYSQL_HISTORY_LINE]);
    $listed = [
        MYSQL_HISTORY_LINE => [mysqlHistoryPiece(12, 5, 0, 900) => $moment - 600, mysqlHistoryPiece(13, 6, 0, 1000) => $moment - 500, mysqlHistoryPiece(14, 7, 0, 600) => $moment - 400, mysqlHistoryPiece(14, 8, 600, 2000) => $switched + 100, mysqlHistoryPiece(14, 9, 2000, 2600) => $switched + 120],
        '01kd0000000000000000000000' => [mysqlHistoryPiece(20, 1, 0, 800) => $moment - 240, mysqlHistoryPiece(20, 2, 800, 1400) => $moment + 30],
    ];
    Http::fake(function (Request $request) use ($listed) {
        $line = Str::betweenFirst(urldecode($request->url()), MYSQL_HISTORY_FOLDER . '/', '/log/');

        return Http::response('<?xml version="1.0"?><ListBucketResult><IsTruncated>false</IsTruncated>' . implode('', array_map(fn(string $name, int $at): string => '<Contents><Key>' . MYSQL_HISTORY_FOLDER . "/{$line}/log/{$name}.{$at}.gz</Key><Size>400</Size></Contents>", array_keys($listed[$line] ?? []), $listed[$line] ?? [])) . '</ListBucketResult>');
    });

    return [$history, $copy, $switched, $moment];
}

test('a rebuild across a switch reads the old server up to where the replica took over, then the new one from its first file', function (int $before, array $names, array $trims) {
    [, $copy, $switched, $moment] = mysqlHistoryAcross($this->server, CarbonImmutable::parse('2026-12-16 11:50:00', 'UTC')->getTimestamp());

    $log = app(HistoryBucket::class)->logUpTo($this->team->backupDestination()->first(), $copy, $moment - $before);

    expect(array_map(fn(array $piece): string => implode(' ', array_slice(array_map(intval(...), preg_split('/[.-]/', $piece['name'])), 0, 2)), $log))->toBe($names)
        ->and(array_column($log, 'trim'))->toBe($trims)
        ->and(array_column($log, 'line'))->toBe(array_map(fn(string $name): int => str_starts_with($name, '20 ') ? 1 : 0, $names))
        ->and(array_column($log, 'at')[3])->toBe($switched);
})->with([
    'a moment after the switch' => [0, ['12 5', '13 6', '14 7', '14 8', '20 1', '20 2'], [null, null, null, 1500, null, null]],
    'a moment before it' => [350, ['12 5', '13 6', '14 7', '14 8'], [null, null, null, 1500]],
]);

test('the rebuild plan says where the old server\'s log stops and which stretch each piece is from', function () {
    Notification::fake();
    [$history, $copy, , $moment] = mysqlHistoryAcross($this->server, CarbonImmutable::parse('2026-12-16 11:50:00', 'UTC')->getTimestamp());
    $made = mysqlHistoryBack($this->server);
    $this->ssh->respondTo("df -P -B1 '/var/lib'", "50000000000\n")->respondTo('innodb_doublewrite = 0', "@@size 900\n");

    app()->call([new GoBackInTime($made, $copy->id, CarbonImmutable::createFromTimestamp($moment)->format('YmdHis'), ''), 'handle']);

    $plan = array_map(fn(string $row): string => implode(' ', [Str::before($row, ' '), ...array_slice(explode(' ', $row), -2)]), array_filter(explode("\n", $this->ssh->uploads()["/var/coresmith/history-mysql/back-{$made->id}/log"])));
    expect(array_values($plan))->toBe([
        mysqlHistoryPiece(12, 5, 0, 900) . ' - 0', mysqlHistoryPiece(13, 6, 0, 1000) . ' - 0', mysqlHistoryPiece(14, 7, 0, 600) . ' - 0', mysqlHistoryPiece(14, 8, 600, 2000) . ' 1500 0',
        mysqlHistoryPiece(20, 1, 0, 800) . ' - 1', mysqlHistoryPiece(20, 2, 800, 1400) . ' - 1',
    ])->and($made->fresh()->restore['state'])->toBe('done');
});

test('what the old server logs after the switch carries its copies only up to the switch', function () {
    $switched = now()->subMinutes(5)->getTimestamp();
    $history = mysqlHistoryOn($this->server, ['line' => '01kd0000000000000000000000', 'successors' => [MYSQL_HISTORY_LINE => ['line' => '01kd0000000000000000000000', 'folder' => MYSQL_HISTORY_FOLDER, 'last' => mysqlHistoryPiece(14, 7, 0, 600), 'first' => null, 'at' => $switched, 'start' => 'coresmith-log.000020', 'cut' => 'coresmith-log.000014:1500']]]);
    $copy = mysqlHistoryCopy($history, '2026-12-16 02:40:00', CarbonImmutable::createFromTimestamp($switched - 60)->toDateTimeString(), ['line' => MYSQL_HISTORY_LINE]);
    $old = Server::factory()->for($this->team)->active()->create(['name' => 'db-02', 'os_name' => 'ubuntu']);
    $piece = mysqlHistoryPiece(14, 8, 600, 2000);
    $this->ssh->respondTo('@@engine', mysqlHistoryLook([$piece => [1400, $switched + 100]]))->respondTo('curl --fail-early', "@@sent {$piece}\n");

    app(DatabaseHistories::class)->finish(app(SSHConnectionManager::class)->for($old), $history, ['line' => MYSQL_HISTORY_LINE, 'bucket' => $history->bucket, 'folder' => MYSQL_HISTORY_FOLDER]);

    expect($copy->refresh()->covers_until->getTimestamp())->toBe($switched)->and($history->fresh()->successors[MYSQL_HISTORY_LINE]['last'])->toBe($piece);
});

test('the old server is asked again for its last changes while its engine is off after the switch', function (string $look, bool $released) {
    $history = mysqlHistoryOn($this->server, ['line' => '01kd0000000000000000000000']);
    $old = Server::factory()->for($this->team)->active()->create(['name' => 'db-02', 'os_name' => 'ubuntu']);
    $this->ssh->respondTo('@@disk', $look);
    $job = (new FinishHistory($history, $old, ['line' => MYSQL_HISTORY_LINE, 'bucket' => $history->bucket, 'folder' => MYSQL_HISTORY_FOLDER]))->withFakeQueueInteractions();

    app()->call([$job, 'handle']);

    $released ? $job->assertReleased(30) : $job->assertNotReleased();
})->with([
    'it is off' => ['@@now 1797422400' . "\n@@waiting 0\n@@disk 40\n", true],
    'it answers with nothing new' => [mysqlHistoryLook(), false],
]);

test('while a switch settles, the new server waits for its log place instead of starting another stretch', function (int $ago, bool $waits) {
    $after = '01kd0000000000000000000000';
    $history = mysqlHistoryOn($this->server, ['line' => $after, 'successors' => [MYSQL_HISTORY_LINE => ['line' => $after, 'folder' => MYSQL_HISTORY_FOLDER, 'last' => mysqlHistoryPiece(14, 8, 600, 2000), 'first' => null, 'at' => now()->subSeconds($ago)->getTimestamp(), 'start' => 'coresmith-log.000020', 'cut' => 'coresmith-log.000014:1500']]]);
    $this->ssh->respondTo('@@engine', mysqlHistoryLook(more: "@@gap\n"));

    mysqlHistoryKeep($history);

    expect($history->line === $after)->toBe($waits)->and(str_contains(mysqlHistorySaid(), 'from=${1:-} file='))->toBe(!$waits);
})->with(['just after the switch' => [30, true], 'long after it' => [900, false]]);

test('the old server stops sending once its log has passed where the replica took over', function () {
    $history = mysqlHistoryOn($this->server, ['line' => '01kd0000000000000000000000', 'successors' => [MYSQL_HISTORY_LINE => ['line' => '01kd0000000000000000000000', 'folder' => MYSQL_HISTORY_FOLDER, 'last' => mysqlHistoryPiece(14, 7, 0, 600), 'first' => null, 'at' => now()->subMinute()->getTimestamp(), 'start' => 'coresmith-log.000020', 'cut' => 'coresmith-log.000014:1500']]]);
    $old = Server::factory()->for($this->team)->active()->create(['name' => 'db-02', 'os_name' => 'ubuntu']);
    [$passes, $later] = [mysqlHistoryPiece(14, 8, 600, 2000), mysqlHistoryPiece(14, 9, 2000, 2600)];
    $this->ssh->respondToSequence('@@engine', [[mysqlHistoryLook([$passes => [1400, now()->getTimestamp()]])], [mysqlHistoryLook([$later => [600, now()->getTimestamp()]])], [mysqlHistoryLook()]])
        ->respondToSequence('curl --fail-early', [["@@sent {$passes}\n"], ["@@sent {$later}\n"]]);

    app(DatabaseHistories::class)->finish(app(SSHConnectionManager::class)->for($old), $history, ['line' => MYSQL_HISTORY_LINE, 'bucket' => $history->bucket, 'folder' => MYSQL_HISTORY_FOLDER]);

    expect(collect($this->ssh->commands())->filter(fn(string $command): bool => str_contains($command, 'curl --fail-early'))->count())->toBe(1)
        ->and($history->fresh()->successors[MYSQL_HISTORY_LINE]['last'])->toBe($passes);
});

test('the next stretch joins on only after the old one reached where the replica took over', function (?string $last, LogStep $step) {
    $link = ['first' => mysqlHistoryPiece(20, 1, 0, 800), 'start' => 'coresmith-log.000020', 'cut' => 'coresmith-log.000014:1500'];
    $copy = mysqlHistoryCopy(mysqlHistoryOn($this->server), '2026-12-16 02:40:00', '2026-12-16 11:58:00');

    expect(app(MysqlHistory::class)->joins($copy, $last, mysqlHistoryPiece(20, 1, 0, 800), $link))->toBe($step);
})->with([
    'the piece that spans it' => [mysqlHistoryPiece(14, 8, 600, 2000), LogStep::Next],
    'a piece that ends on it' => [mysqlHistoryPiece(14, 8, 600, 1500), LogStep::Next],
    'one that stops short' => [mysqlHistoryPiece(14, 7, 0, 600), LogStep::Hole],
    'nothing of the old one' => [null, LogStep::Hole],
]);

test('a switch joins the two stretches only where the old server\'s log reached the replica\'s and the new one began at its first file', function (array $change, bool $whole) {
    $link = ['last' => mysqlHistoryPiece(14, 9, 2000, 2600), 'first' => mysqlHistoryPiece(20, 1, 0, 800), 'start' => 'coresmith-log.000020', 'cut' => 'coresmith-log.000014:1500', ...$change];

    expect(app(MysqlHistory::class)->continues(mysqlHistoryOn($this->server), $link))->toBe($whole);
})->with([
    'it all meets' => [[], true],
    'the last piece ends at the point' => [['last' => mysqlHistoryPiece(14, 8, 600, 1500)], true],
    'the old log stops short' => [['last' => mysqlHistoryPiece(14, 7, 0, 600)], false],
    'the new log began later' => [['first' => mysqlHistoryPiece(21, 1, 0, 800)], false],
    'the new log began mid-file' => [['first' => mysqlHistoryPiece(20, 1, 400, 800)], false],
    'where the replica got to is unknown' => [['cut' => null], false],
]);

test('a moment is rebuilt from the copy and the log, and what goes wrong is said in plain words', function (string $output, string $error) {
    Notification::fake();
    $copy = mysqlHistoryCopy(mysqlHistoryOn($this->server), '2026-12-16 02:40:00', '2026-12-16 11:58:55');
    $made = mysqlHistoryBack($this->server);
    $moment = CarbonImmutable::parse('2026-12-16 11:20:00', 'UTC')->getTimestamp();
    $piece = mysqlHistoryPiece(12, 5, 0, 900);
    Http::fake(['s3.example.test/*' => Http::response(mysqlHistoryListing([$piece => $moment + 10]))]);
    $this->ssh->respondTo("df -P -B1 '/var/lib'", "50000000000\n")->respondTo('innodb_doublewrite = 0', $output, $error === '' ? 0 : 1);

    app()->call([new GoBackInTime($made, $copy->id, '20261216112000', ''), 'handle']);

    $uploads = $this->ssh->uploads();
    expect($made->fresh()->restore)->toMatchArray($error === '' ? ['state' => 'done', 'error' => null] : ['state' => 'failed', 'error' => $error])
        ->and(mysqlHistorySaid())->toContain("'/var/coresmith/history-mysql/back-{$made->id}' '{$moment}' 'blog' '/var/coresmith/backups/blog_back/.back-20261216112000.sql.gz' '85' '800 804'")
        ->and($uploads["/var/coresmith/history-mysql/back-{$made->id}/log"])->toStartWith("{$piece} " . ($moment + 10) . ' https://s3.example.test/acme/' . MYSQL_HISTORY_FOLDER);
})->with([
    'it works' => ["@@size 900\n", ''],
    'the version is gone' => ["@@stopped gone\n", "MySQL 8.0 isn't on db-01, and this moment was kept by that version."],
    'the copy does not start' => ["@@said Tablespace 5 was not found.\n@@stopped start\n", "MySQL didn't start on the full copy from the bucket. It said: Tablespace 5 was not found."],
    'the changes do not arrive' => ["@@stopped fetch\n", "db-01 couldn't bring MySQL's changes from the bucket. Try again."],
    'a table kept elsewhere in the copy' => ["@@stopped elsewhere\n", "MySQL on db-01 keeps some of its data in other folders, and Coresmith can't copy those yet."],
    'the log does not replay' => ["@@said ERROR 1032 (HY000) at line 9: Can't find record in 'posts'\n@@stopped log\n", "MySQL couldn't replay its changes up to that moment. It said: ERROR 1032 (HY000) at line 9: Can't find record in 'posts'"],
]);

test('a rebuild is told which versions can read its copy, and its MySQL takes what 8.0 logged', function (string $system, int $major, string $able) {
    Notification::fake();
    $this->server->forceFill(['os_name' => $system, 'os_version' => $system === 'debian' ? '13' : '9.8'])->save();
    $copy = mysqlHistoryCopy(mysqlHistoryOn($this->server, ['major' => $major]), '2026-12-16 02:40:00', '2026-12-16 11:58:55', ['major' => $major]);
    $made = mysqlHistoryBack($this->server);
    $moment = CarbonImmutable::parse('2026-12-16 11:20:00', 'UTC')->getTimestamp();
    Http::fake(['s3.example.test/*' => Http::response(mysqlHistoryListing([mysqlHistoryPiece(12, 5, 0, 900) => $moment + 10]))]);
    $this->ssh->respondTo("df -P -B1 '/var/lib'", "50000000000\n")->respondTo('innodb_doublewrite = 0', "@@size 900\n");

    app()->call([new GoBackInTime($made, $copy->id, '20261216112000', ''), 'handle']);

    $rebuild = collect($this->ssh->commands())->first(fn(string $command): bool => str_contains($command, 'innodb_doublewrite = 0'));
    expect($rebuild)->toEndWith("'85' '{$able}'")
        ->and($rebuild)->toContain('loose_mysql_native_password = ON', 'loose_restrict_fk_on_non_standard_key = OFF');
})->with([
    '8.0, which 8.4 can read too' => ['rocky', 800, '800 804'],
    '8.4' => ['rocky', 804, '804'],
    'MariaDB' => ['debian', 1108, '1108'],
]);

test('a second server gets the tool that unpacks MariaDB before a rebuild, and says so when it cannot', function (int $exit, string $output, ?string $error) {
    Notification::fake();
    $copy = mysqlHistoryCopy(mysqlHistoryOn($this->server), '2026-12-16 02:40:00', '2026-12-16 11:58:55');
    $made = mysqlHistoryBack($this->server);
    $this->server->forceFill(['os_name' => 'debian', 'os_version' => '13'])->save();
    $moment = CarbonImmutable::parse('2026-12-16 11:20:00', 'UTC')->getTimestamp();
    Http::fake(['s3.example.test/*' => Http::response(mysqlHistoryListing([mysqlHistoryPiece(12, 5, 0, 900) => $moment + 10]))]);
    $this->ssh->respondTo("df -P -B1 '/var/lib'", "50000000000\n")->respondTo('mariadb-backup=$(dpkg-query', $output, $exit);

    app()->call([new GoBackInTime($made, $copy->id, '20261216112000', ''), 'handle']);

    $commands = collect($this->ssh->commands());
    $installed = $commands->search(fn(string $command): bool => str_contains($command, 'mariadb-backup=$(dpkg-query'));
    $rebuilt = $commands->search(fn(string $command): bool => str_contains($command, 'innodb_doublewrite = 0'));

    expect($installed)->toBeInt()
        ->and($made->fresh()->restore)->toMatchArray(['state' => $error === null ? 'done' : 'failed', 'error' => $error]);
    $error === null ? expect($rebuilt)->toBeGreaterThan($installed) : expect($rebuilt)->toBeFalse();
})->with([
    'it installs' => [0, '', null],
    'it does not' => [1, "@@said E: Unable to locate package mariadb-backup\n", "db-01 couldn't install mariadb-backup, which copies MariaDB while it runs. It said: E: Unable to locate package mariadb-backup"],
]);

test('a bucket that cannot be reached is said without its signed address', function () {
    Notification::fake();
    $copy = mysqlHistoryCopy(mysqlHistoryOn($this->server), '2026-12-16 02:40:00', '2026-12-16 11:58:55');
    $made = mysqlHistoryBack($this->server);
    Http::fake(fn() => throw new ConnectionException('cURL error 7 for https://s3.example.test/acme/?X-Amz-Signature=abc'));
    $this->ssh->respondTo("df -P -B1 '/var/lib'", "50000000000\n");

    app()->call([new GoBackInTime($made, $copy->id, '20261216112000', ''), 'handle']);

    expect($made->fresh()->restore)->toMatchArray(['state' => 'failed', 'error' => "Coresmith couldn't reach the bucket. Check it's online, then delete blog_back and try again."]);
});

test('a server that goes turns both engines off, and each clears its own folder', function () {
    Queue::fake();
    $mysql = mysqlHistoryOn($this->server);
    $postgres = DatabaseHistory::query()->create(['server_id' => $this->server->id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::ON, 'line' => MYSQL_HISTORY_LINE, 'bucket' => $mysql->bucket, 'folder' => 'coresmith/northwind/db-01/postgresql-history/01kb']);

    $this->actingAs(mysqlHistoryOwner($this->team))->delete(route('servers.destroy', $this->server))->assertRedirect();

    expect(mysqlHistorySaid())->toContain('rm -rf ~postgres/coresmith-log')->toContain('rm -f /etc/mysql/mariadb.conf.d/coresmith-history.cnf')
        ->and([$mysql->refresh()->state, $postgres->refresh()->state])->toBe([DatabaseHistory::STOPPING, DatabaseHistory::STOPPING]);
    Queue::assertPushed(EndHistory::class, 2);

    $asked = collect();
    Http::fake(function (Request $request) use ($asked) {
        $asked->push(urldecode($request->url()));

        return Http::response(mysqlHistoryListing([]));
    });
    app()->call([new EndHistory($mysql), 'handle']);
    expect($asked)->toHaveCount(1)->and($asked[0])->toContain('prefix=' . MYSQL_HISTORY_FOLDER . '/')->and(DatabaseHistory::query()->pluck('type')->all())->toBe([DatabaseType::Postgresql]);
});

test('it stops when the last MySQL database goes, whatever PostgreSQL keeps', function () {
    Queue::fake();
    ManagedDatabase::factory()->for($this->server)->for($this->team)->create(['type' => DatabaseType::Postgresql, 'status' => ManagedDatabase::READY, 'is_external' => false]);
    $history = mysqlHistoryOn($this->server);
    $this->blog->delete();

    expect(mysqlHistoryKeep($history)->state)->toBe(DatabaseHistory::STOPPING);
    Queue::assertPushed(EndHistory::class, fn(EndHistory $job): bool => $job->history->is($history));
});

test('a server that comes from another Coresmith stops keeping MySQL too', function (string $answer, bool $stops) {
    $this->ssh->respondTo('still-logged', $answer);

    app(MysqlHistory::class)->turnOffLeftover(app(SSHConnectionManager::class)->for($this->server));

    expect(str_contains(mysqlHistorySaid(), 'rm -rf /var/coresmith/history-mysql'))->toBe($stops);
})->with([['still-logged', true], ['', false]]);

test('the email names the engine', function () {
    $history = mysqlHistoryOn($this->server);

    expect((new HistoryTroubleNotification($history, true))->toMail($this->team)->introLines)->toBe(["MySQL's changes on db-01 reach your bucket again, so you can make a database as it was at any minute."]);
});

test('where the log would keep a password as typed, it is sent as a hash', function (string $answer, Closure $secret) {
    $this->server->forceFill(['os_name' => 'debian'])->save();
    $this->ssh->respondTo("PLUGIN_TYPE = '\\''PASSWORD VALIDATION'\\''", $answer);

    app(DatabaseManager::class)->changePassword(app(SSHConnectionManager::class)->for($this->server), $this->blog, 'password');

    expect($this->ssh->sent())->toBe([['mysql --protocol=socket', "ALTER USER 'blog'@'localhost' IDENTIFIED BY {$secret()};"]]);
})->with([
    'MariaDB with its log on' => ["1\n", fn(): string => "PASSWORD '*2470C0C06DEE42FD1618BB99005ADCA2EC9D1E19'"],
    'the same on Amazon Linux, which warns first' => ["mysql: Deprecated program name. It will be removed in a future release, use '/usr/bin/mariadb' instead\n1\n", fn(): string => "PASSWORD '*2470C0C06DEE42FD1618BB99005ADCA2EC9D1E19'"],
    'MySQL that someone put on Debian' => ["0\n", fn(): string => "'password'"],
    'no answer' => ['', fn(): string => "'password'"],
]);

test('the room a rebuild needs counts the changes it has to bring back', function () {
    $copy = mysqlHistoryCopy(mysqlHistoryOn($this->server), '2026-12-16 02:40:00', '2026-12-16 11:50:00', ['log_bytes' => 1_500_000_000]);

    expect($copy->roomToRebuild())->toBe(2_300_000_000 + 1024 ** 3 + 1_500_000_000);
});

test('its scripts parse, and never remove a folder they could not name', function (string $script) {
    $file = tempnam(sys_get_temp_dir(), 'history');
    file_put_contents($file, $script);
    exec('bash -n ' . escapeshellarg($file) . ' 2>&1', $said, $code);
    unlink($file);

    expect($code)->toBe(0, implode("\n", $said))->and(preg_match('/rm -r?f "?\$(?!\{\w+:\?\})/', $script))->toBe(0);
})->with([
    'state' => MysqlHistoryScripts::STATE, 'turn' => MysqlHistoryScripts::TURN, 'install' => MysqlHistoryScripts::INSTALL, 'start' => MysqlHistoryScripts::START, 'look' => MysqlHistoryScripts::LOOK, 'ship' => MysqlHistoryScripts::SHIP,
    'copy' => MysqlHistoryScripts::COPY, 'rebuild' => MysqlHistoryScripts::REBUILD, 'off' => MysqlHistoryScripts::OFF, 'sweep' => MysqlHistoryScripts::SWEEP,
]);
