<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\ServerStatus;
use App\Exceptions\SSHCommandFailedException;
use App\Jobs\BackupDatabase;
use App\Jobs\SendBackupOffsite;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSSHTransport;

function backupJobDatabase(array $attributes = []): ManagedDatabase
{
    $server = Server::factory()->create(['name' => 'forge-01', 'host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'status' => ServerStatus::Active]);

    return ManagedDatabase::factory()->for($server->team)->for($server)->create(['type' => DatabaseType::Postgresql, 'name' => 'shop', ...$attributes]);
}

function backupJobRun(BackupDatabase $job, FakeSSHTransport $transport): ?string
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return app()->call([$job, 'handle']);
}

beforeEach(function () {
    Queue::fake([SendBackupOffsite::class]);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 02:30:00'));
});

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

test('a backup kept on its server is recorded, clears an old problem and leaves the newest seven', function () {
    $database = backupJobDatabase(['last_backup_error' => 'An old problem.']);
    $transport = new FakeSSHTransport;

    $path = backupJobRun(new BackupDatabase($database, '20261215023000'), $transport);

    expect($path)->toBe('/var/coresmith/backups/shop/shop-20261215023000.sql.gz')
        ->and($database->fresh()->last_backup_at?->toDateTimeString())->toBe('2026-12-15 02:30:00')
        ->and($database->fresh()->last_backup_error)->toBeNull()
        ->and(implode("\n", $transport->commands()))->toContain('tail -n +8');

    Queue::assertNothingPushed();
});

test('a backup going to S3 is pruned only once the upload has worked', function () {
    $database = backupJobDatabase();
    $transport = new FakeSSHTransport;

    backupJobRun(new BackupDatabase($database, '20261215023000', offsite: true), $transport);

    expect(implode("\n", $transport->commands()))->not->toContain('tail -n +8')
        ->and($database->fresh()->last_backup_at)->not->toBeNull();

    Queue::assertPushed(SendBackupOffsite::class, fn(SendBackupOffsite $job): bool => $job->dumpPath === '/var/coresmith/backups/shop/shop-20261215023000.sql.gz');
});

test('a backup that would fill the disk is skipped, says so on the database, and sends nothing', function () {
    $database = backupJobDatabase(['last_backup_at' => now()->subDay()]);
    $transport = (new FakeSSHTransport)->respondTo('set -o pipefail', "coresmith-backup-would-fill-disk\n", 75);

    $path = backupJobRun(new BackupDatabase($database, '20261215023000', offsite: true), $transport);

    expect($path)->toBeNull()
        ->and($database->fresh()->last_backup_error)->toBe("There isn't room on forge-01 for a backup of shop: it would fill the disk past 85%. Free some space on it, then back up again.")
        ->and($database->fresh()->last_backup_at?->toDateTimeString())->toBe('2026-12-14 02:30:00')
        ->and(implode("\n", $transport->commands()))->not->toContain('chmod 600')
        ->and(implode("\n", $transport->commands()))->not->toContain('tail -n +8');

    Queue::assertNothingPushed();
});

test('a backup that failed says what the server said, or to check the server is online', function () {
    $database = backupJobDatabase();

    (new BackupDatabase($database, '20261215023000'))->failed(new SSHCommandFailedException("pg_dump: error: connection to server on socket failed\n", 1));

    expect($database->fresh()->last_backup_error)->toBe('The last backup of shop failed: pg_dump: error: connection to server on socket failed');

    (new BackupDatabase($database, '20261215023000'))->failed(new RuntimeException('Timed out'));

    expect($database->fresh()->last_backup_error)->toBe('The last backup of shop failed. Check that forge-01 is online, then back up again.');
});
