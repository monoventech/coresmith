<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Jobs\SendBackupOffsite;
use App\Models\BackupDestination;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\OffsiteBackups;
use App\Services\Database\OffsiteRetention;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeSSHTransport;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 02:40:00'));
});

function retentionDestination(?Team $team, ?int $days = 30, array $attributes = []): BackupDestination
{
    return BackupDestination::factory()->create(['team_id' => $team?->id, 'region' => 'eu-west-1', 'bucket' => 'my-bucket', 'prefix' => 'backups', 'keep_days' => $days, ...$attributes]);
}

function retentionDatabase(Team $team, array $attributes = []): ManagedDatabase
{
    return ManagedDatabase::factory()->for($team)->for(Server::factory()->for($team)->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null]))
        ->create(['type' => DatabaseType::Postgresql, 'name' => 'shop', 'last_offsite_key' => 'backups/acme/forge-01/shop/shop-20261216023000.sql.gz', ...$attributes]);
}

function retentionBucket(array $keys, int $delete = 204): void
{
    $objects = implode('', array_map(fn(string $key): string => "<Contents><Key>{$key}</Key><Size>2048</Size></Contents>", $keys));

    Http::fake(fn(Request $request) => $request->method() === 'DELETE'
        ? Http::response($delete === 204 ? '' : '<?xml version="1.0"?><Error><Code>AccessDenied</Code><Message>Access Denied.</Message></Error>', $delete)
        : Http::response("<?xml version=\"1.0\"?><ListBucketResult>{$objects}<IsTruncated>false</IsTruncated></ListBucketResult>"));
}

/** @return list<string> */
function retentionDeleted(): array
{
    return Http::recorded(fn(Request $request): bool => $request->method() === 'DELETE')
        ->map(fn(array $pair): string => ltrim((string) parse_url($pair[0]->url(), PHP_URL_PATH), '/'))
        ->values()->all();
}

test('backups older than the limit go, the newest three stay whatever their age, and nothing else is touched', function () {
    $team = Team::factory()->create(['slug' => 'acme']);
    $database = retentionDatabase($team);
    $folder = 'backups/acme/forge-01/shop';
    retentionBucket([
        "{$folder}/shop-20261001023000.sql.gz",
        "{$folder}/shop-20261115023000.sql.gz",
        "{$folder}/shop-20261117023000.sql.gz",
        "{$folder}/shop-20261214023000.sql.gz",
        "{$folder}/shop-20261215023000.sql.gz",
        "{$folder}/shop-20261216023000.sql.gz",
        "{$folder}/notes.txt",
        "{$folder}/shop-latest.sql.gz",
        "{$folder}/old/shop-20260101023000.sql.gz",
    ]);

    app(OffsiteRetention::class)->afterBackup($destination = retentionDestination($team), $database);

    expect(retentionDeleted())->toBe(["{$folder}/shop-20261001023000.sql.gz", "{$folder}/shop-20261115023000.sql.gz"])
        ->and($destination->fresh()->cleanup_error)->toBeNull();
});

test('a database that stopped being backed up keeps its last three copies', function () {
    $team = Team::factory()->create(['slug' => 'acme']);
    retentionBucket(array_map(fn(string $stamp): string => "backups/acme/forge-01/shop/shop-{$stamp}.sql.gz", ['20250101023000', '20250102023000', '20250103023000', '20250104023000']));

    app(OffsiteRetention::class)->afterBackup(retentionDestination($team, 7), retentionDatabase($team));

    expect(retentionDeleted())->toBe(['backups/acme/forge-01/shop/shop-20250101023000.sql.gz']);
});

test('nothing is looked at while backups are kept forever or the database is being restored', function () {
    $team = Team::factory()->create(['slug' => 'acme']);
    retentionBucket([]);

    app(OffsiteRetention::class)->afterBackup($destination = retentionDestination($team, null), retentionDatabase($team));
    $destination->update(['keep_days' => 7]);
    app(OffsiteRetention::class)->afterBackup($destination, retentionDatabase($team, ['restore' => ['state' => 'running']]));

    Http::assertNothingSent();
});

test('old backups are cleared about once a day, and a refusal is tried again after the next backup', function () {
    $team = Team::factory()->create(['slug' => 'acme']);
    $database = retentionDatabase($team);
    $destination = retentionDestination($team, 7);
    $old = array_map(fn(string $stamp): string => "backups/acme/forge-01/shop/shop-{$stamp}.sql.gz", ['20261001023000', '20261214023000', '20261215023000', '20261216023000']);
    retentionBucket($old, 403);

    app(OffsiteRetention::class)->afterBackup($destination, $database);

    expect($destination->fresh()->cleanup_error)->toBe("The bucket didn't let Coresmith delete old backups: Access Denied. Allow its access key s3:DeleteObject, or keep every backup and set a lifecycle rule on the bucket.");

    Http::swap(new Factory);
    retentionBucket($old);
    app(OffsiteRetention::class)->afterBackup($destination, $database);

    expect(retentionDeleted())->toHaveCount(1)
        ->and($destination->fresh()->cleanup_error)->toBeNull();

    $this->travel(1)->hours();
    app(OffsiteRetention::class)->afterBackup($destination, $database);
    Http::assertSentCount(2);

    $this->travel(20)->hours();
    app(OffsiteRetention::class)->afterBackup($destination, $database);
    Http::assertSentCount(4);
});

test('a successful upload clears old backups, and trouble clearing them never fails the upload', function () {
    $team = Team::factory()->create(['slug' => 'acme']);
    $database = retentionDatabase($team);
    $destination = retentionDestination($team, 7);
    Http::fake(['*' => Http::response('', 500)]);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo('stat -c %s', "1024\n")->respondTo('mktemp', "/tmp/tmp.UpLoAd1234\n"));

    try {
        app()->call([new SendBackupOffsite($database, '/var/coresmith/backups/shop/shop-20261216023000.sql.gz'), 'handle']);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    expect($database->fresh()->last_offsite_error)->toBeNull()
        ->and($database->fresh()->last_offsite_at)->not->toBeNull()
        ->and($destination->fresh()->cleanup_error)->toStartWith("Coresmith couldn't list the bucket to delete old backups.")->toEndWith('Check the bucket name, region and keys.');
});

test('a renamed server or team goes on using the folder its backups are in', function () {
    $team = Team::factory()->create(['slug' => 'acme']);
    $database = retentionDatabase($team);
    $destination = retentionDestination($team);
    $offsite = app(OffsiteBackups::class);
    $key = fn(): string => $offsite->objectKey($destination->fresh(), $database->fresh(), '/var/coresmith/backups/shop/shop-20261217023000.sql.gz');

    $database->server->update(['name' => 'web-eu']);
    $team->update(['slug' => 'acme-labs']);

    expect($key())->toBe('backups/acme/forge-01/shop/shop-20261217023000.sql.gz');

    $destination->update(['prefix' => 'other']);
    expect($key())->toBe('other/acme-labs/web-eu/shop/shop-20261217023000.sql.gz');

    $destination->update(['prefix' => null]);
    expect($key())->toBe('acme-labs/web-eu/shop/shop-20261217023000.sql.gz');

    $destination->update(['prefix' => 'backups']);
    $database->update(['last_offsite_key' => null]);
    expect($key())->toBe('backups/acme-labs/web-eu/shop/shop-20261217023000.sql.gz');
});

test("Coresmith's own copies follow the same rule", function () {
    $folder = 'backups/coresmith/deploy.example.com';
    retentionBucket([
        "{$folder}/coresmith-20261001-040000.tar.gz",
        "{$folder}/coresmith-20261213-040000.tar.gz",
        "{$folder}/coresmith-20261214-040000.tar.gz",
        "{$folder}/coresmith-20261215-040000.tar.gz",
        "{$folder}/something-else.tar.gz",
    ]);

    app(OffsiteRetention::class)->afterCopy(retentionDestination(null, 14), "{$folder}/coresmith-20261216-040000.tar.gz");

    expect(retentionDeleted())->toBe(["{$folder}/coresmith-20261001-040000.tar.gz"]);
});

test('an owner chooses how long backups stay, and an older form leaves the choice alone', function () {
    $team = Team::factory()->create();
    $owner = User::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $save = fn(array $input) => $this->actingAs($owner->fresh())->put(route('settings.offsite-backups.update'), ['region' => 'eu-central-1', 'bucket' => 'acme-backups', 'access_key_id' => 'AKIAEXAMPLE', 'secret_access_key' => 'a-secret', ...$input]);
    $shown = fn(): array => $this->actingAs($owner)->get(route('teams.index'))->viewData('page')['props']['offsite'];

    $save(['keep_days' => '30'])->assertSessionHasNoErrors();
    $destination = $team->backupDestination()->sole();
    expect($shown()['keep_days'])->toBe(30);

    $destination->forceFill(['cleanup_error' => 'Access Denied.'])->save();
    expect($shown()['cleanup_error'])->toBe('Access Denied.');

    $save([])->assertSessionHasNoErrors();
    expect($destination->fresh()->keep_days)->toBe(30)
        ->and($destination->fresh()->cleanup_error)->toBe('Access Denied.');

    $save(['keep_days' => ''])->assertSessionHasNoErrors();
    expect($destination->fresh()->keep_days)->toBeNull()
        ->and($destination->fresh()->cleanup_error)->toBeNull();

    $save(['keep_days' => '3'])->assertSessionHasErrors(['keep_days' => 'Choose how long to keep backups from the list.']);
});
