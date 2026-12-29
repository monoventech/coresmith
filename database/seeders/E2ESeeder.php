<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\AiProviderType;
use App\Enums\ApplicationStatus;
use App\Enums\ApplicationType;
use App\Enums\DeploymentStatus;
use App\Enums\MonitorKind;
use App\Enums\PowerState;
use App\Enums\ServerStatus;
use App\Enums\ServiceKind;
use App\Enums\SourceProviderType;
use App\Enums\TeamRole;
use App\Enums\TerminalMode;
use App\Enums\TerminalStatus;
use App\Exceptions\ProcessDidNotStart;
use App\Http\Controllers\ProjectController;
use App\Jobs\CheckDefaultDomain;
use App\Jobs\InstallRuntimes;
use App\Jobs\ReadSchedulerLog;
use App\Models\AiProvider;
use App\Models\AiSetting;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\CheckIn;
use App\Models\CloudProvider;
use App\Models\Deployment;
use App\Models\GitHubApp;
use App\Models\ManagedDatabase;
use App\Models\MonitorAlert;
use App\Models\Project;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Models\Service;
use App\Models\SourceProvider;
use App\Models\SqliteDatabase;
use App\Models\SshKey;
use App\Models\Team;
use App\Models\TeamDomain;
use App\Models\TeamInvitation;
use App\Models\TeamSsoConnection;
use App\Models\TerminalSession;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Cloud\CloudCatalog;
use App\Services\Cloud\Tasks\CloudTask;
use App\Services\Database\Backup;
use App\Services\Database\BackupListing;
use App\Services\Database\DatabaseBackups;
use App\Services\Database\DeletedDatabases;
use App\Services\Deployment\DeploymentPhases;
use App\Services\Git\GitHub\RepositoryCatalog;
use App\Services\Git\OAuthRepositoryCatalog;
use App\Services\Moves\MoveCodes;
use App\Services\Moves\MoveFile;
use App\Services\Moves\Servers\MoveSnapshot;
use App\Services\Network\SeededAddressResolver;
use App\Services\Panel\CronJobs;
use App\Services\Panel\ProjectPresenter;
use App\Services\Panel\SmartToggles;
use App\Services\Process\ProcessStartAdvice;
use App\Services\Runtime\JsTooling;
use App\Services\Runtime\ResolvedRuntime;
use App\Services\Runtime\Stack;
use App\Services\Server\Audit\PreProvisioningAudit;
use App\Services\Server\CertificateCheck;
use App\Services\Server\PortAllocator;
use App\Services\Server\ProcessStates;
use App\Services\Server\ProvisioningLog;
use App\Services\Server\SchedulerLogReader;
use App\Services\Server\ServerReachability;
use App\Services\Services\LocalNetwork;
use App\Services\SSH\HostKeyFingerprint;
use App\Services\SSH\KeyPairGenerator;
use App\Services\SSH\SSHConnection;
use App\Services\Teams\TeamAccess;
use App\Services\Updates\ReleaseLayout;
use App\Services\Updates\UpdatePaths;
use App\Stacks\GoFrameworks;
use App\Stacks\RustFrameworks;
use Carbon\CarbonImmutable;
use Database\Seeders\Support\CloudCatalogs;
use Database\Seeders\Support\DemoLog;
use Database\Seeders\Support\MonovenTenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use phpseclib3\Exception\UnableToConnectException;
use Spatie\Activitylog\Models\Activity;

final class E2ESeeder extends Seeder
{
    public const OWNER_EMAIL = 'owner@coresmith.test';

    public const ADMIN_EMAIL = 'jonas@coresmith.test';

    public const TIDEWATER_CONNECTOR_EMAIL = 'ivo@coresmith.test';

    public const MEMBER_EMAIL = 'member@coresmith.test';

    public const SIGNOUT_EMAIL = 'signout@coresmith.test';

    public const ROLE_EMAIL = 'rowan@coresmith.test';

    public const NARROWED_EMAIL = 'narrowed@coresmith.test';

    public const PARTIAL_EMAIL = 'partial@coresmith.test';

    public const DEVELOPER_EMAIL = 'developer@coresmith.test';

    public const ACME_OWNER_EMAIL = 'elin@coresmith.test';

    public const ACME_MEMBER_EMAIL = 'tomas@coresmith.test';

    public const WAITING_INVITATION_TOKEN = 'e2eWaitingInvitation00000000000000000000';

    public const EXPIRED_INVITATION_TOKEN = 'e2eExpiredInvitation00000000000000000000';

    public const PASSWORD = 'password-for-e2e';

    public const PROJECTS = ['chromium' => 'chr', 'firefox' => 'ffx', 'webkit' => 'wbk', 'mobile-chrome' => 'mch', 'mobile-safari' => 'msf'];

    public const LARKSPUR_BITBUCKET_ID = '6f1d2c3b-4a5e-4f60-8a7b-9c0d1e2f3a4b';

    public const METRICS_AHEAD_MINUTES = 6 * 60;

    public const ORIGINAL_HOST_KEY = 'SHA256:AAAAoriginalkeyfingerprintAAAAAAAAAAAAAAAAAA';

    public const PRESENTED_HOST_KEY = 'SHA256:BBBBimpostorkeyfingerprintBBBBBBBBBBBBBBBBBB';

    private Team $team;

    private Server $bench;

    private SourceProvider $github;

    public static function aiFake(): string
    {
        return 'http://127.0.0.1:' . (getenv('E2E_AI_PORT') ?: '8128') . '/v1';
    }

    public static function terminalId(string $code): string
    {
        return '01kv' . str_repeat('0', 19) . $code;
    }

    public function run(): void
    {
        $tenant = (new MonovenTenant(self::METRICS_AHEAD_MINUTES, self::METRICS_AHEAD_MINUTES))->build([
            'owner' => self::OWNER_EMAIL,
            'admin' => self::ADMIN_EMAIL,
            'member' => self::MEMBER_EMAIL,
            'password' => self::PASSWORD,
        ]);

        $this->team = $tenant->team;
        $this->github = $tenant->github;
        $password = Hash::make(self::PASSWORD);

        $this->team->members()->attach(User::factory()->create(['name' => 'Sam Okafor', 'email' => self::SIGNOUT_EMAIL, 'password' => $password]), ['role' => TeamRole::Member->value]);
        $this->team->members()->attach(User::factory()->create(['name' => 'Rowan Hale', 'email' => self::ROLE_EMAIL, 'password' => $password]), ['role' => TeamRole::Member->value]);

        $narrowed = User::factory()->create(['name' => 'Noor Haddad', 'email' => self::NARROWED_EMAIL, 'password' => $password]);
        $this->team->members()->attach($narrowed, ['role' => TeamRole::Admin->value, 'sees_everything' => false]);
        app(TeamAccess::class)->grant($this->team, $narrowed, $tenant->servers['forge-01']);
        app(TeamAccess::class)->grant($this->team, $narrowed, $tenant->applications['warehouse']);
        SourceProvider::factory()->githubApp(GitHubApp::factory()->create(['team_id' => $this->team->id, 'user_id' => $narrowed->id, 'name' => 'Coresmith for Noor Haddad']))->create(['team_id' => $this->team->id, 'user_id' => $narrowed->id, 'name' => 'noor-h']);

        $partial = User::factory()->create(['name' => 'Ines Duarte', 'email' => self::PARTIAL_EMAIL, 'password' => $password]);
        $this->team->members()->attach($partial, ['role' => TeamRole::Admin->value, 'sees_everything' => false]);
        app(TeamAccess::class)->sync($this->team, $partial, false, [], [], [$this->team->projects()->where('name', 'Storefront')->sole()->id], [], [$tenant->applications['storefront']->id]);

        $developer = User::factory()->create(['name' => 'Lena Brandt', 'email' => self::DEVELOPER_EMAIL, 'password' => $password]);
        $this->team->members()->attach($developer, ['role' => TeamRole::Developer->value, 'sees_everything' => false]);
        $atlas = $this->team->projects()->where('name', 'Atlas')->sole();
        app(TeamAccess::class)->sync($this->team, $developer, false, [$tenant->servers['forge-02']->id], [], [$atlas->id], [], $atlas->applications()->pluck('id')->all(), $atlas->databases()->pluck('id')->all());
        $this->application('side-notes', 9620, ['created_by' => $developer->id, 'domain' => 'side-notes.lena.dev'], $tenant->servers['forge-02']);
        $this->server('lena-01', '198.51.100.44', ServerStatus::Active)->forceFill(['created_by' => $developer->id])->save();
        $lenaKey = (new KeyPairGenerator)->generate()->publicKey;
        SshKey::factory()->for($developer)->create(['name' => 'lena@laptop', 'public_key' => $lenaKey, 'fingerprint' => (string) HostKeyFingerprint::fromPublicKey($lenaKey)]);

        $this->movers();
        $this->twoFactorUsers($password);

        $this->bench = $this->server('bench-01', '198.51.100.40', ServerStatus::Active);
        $this->bench->forceFill(['meta' => [...(array) $this->bench->meta, 'cpu_model' => '-']])->save();

        $hetzner = CloudProvider::factory()->for($this->team)->create(['name' => 'Hetzner Cloud', 'api_token' => 'hetzner-e2e-never-sent']);
        CloudCatalog::put($hetzner, CloudCatalogs::hetzner(), 30 * 24 * 3600);
        $this->cloudServers($hetzner);
        CloudProvider::factory()->linode()->for($this->team)->create(['name' => 'Linode', 'api_token' => 'linode-e2e-never-sent', 'token_failed_at' => now()->subDay()]);

        $this->application('retired-blog', 8000, ['power_state' => PowerState::Stopped]);
        $this->rolledBack($this->application('rolled-back', 8010));
        $this->heldByAQueuedDeploy($this->application('held-app', 9190));
        $this->realtime('reverb-unset', 9170);
        $this->releaseMovedOn($this->realtime('release-moved-on', 9250));
        $this->cancelFixtures($tenant->owner);
        $this->certificatesChecked($this->application('certs-app', 9180, [
            'domain' => 'certs.monoven.io',
            'additional_domains' => ['soon.monoven.io', 'gone.monoven.io', 'dark.monoven.io'],
        ]));
        $this->wwwRedirect($this->application('apex-shop', 9950, ['domain' => 'apex-shop.invalid']));
        $this->crashedAfterSwap($this->application('crashy', 8030));
        $this->didNotStart($this->rails('dev-mode', 8300, "RAILS_ENV=development\nSECRET_KEY_BASE=" . bin2hex(random_bytes(16))));
        $this->rollbackDidNotStart($this->rails('failed-rollback', 8310));
        $this->succeeded($this->rails('solid-jobs', 8320), 2 * 24 * 60, 'v1.0.0');
        $this->workerDidNotStart($this->rails('stuck-worker', 8330));
        $this->workerDidNotStartAfterGoingLive($this->rails('no-sidekiq', 8340, attributes: ['processes' => [['name' => 'sidekiq', 'command' => 'bundle exec sidekiq']]]));
        $this->rollbackLeftAWorkerStopped($this->rails('rollback-sidekiq', 8350, attributes: ['processes' => [['name' => 'sidekiq', 'command' => 'bundle exec sidekiq']]]));
        $this->failedClone($this->application('wrong-branch', 8040, ['repository_branch' => 'release/2.0']));
        $this->failedStorageCopy($this->rails('storage-copy', 8360));
        $this->succeeded($this->python('celery-tasks', 8370), 3 * 60, 'v0.4.0');

        $hungry = $this->application('hungry', 8050, ['app_size' => 'small']);
        $this->succeeded($hungry, 6 * 60, 'v3.1.0');

        activity()
            ->performedOn($hungry)
            ->withProperties(['process' => 'queue', 'at' => now()->subMinutes(40)->toIso8601String(), 'limit_mb' => 256])
            ->log('app_oom_killed');

        $legacy = $this->application('legacy-api', 8060, [
            'type' => ApplicationType::Js,
            'framework' => null,
            'js_runtime' => 'node',
            ...MonovenTenant::stack(['nodejs' => ['20.20.2', '.nvmrc', '20']], null, new JsTooling('npm', true, false, true)),
        ]);
        $this->succeeded($legacy, 3 * 24 * 60, 'v2.3.0');
        $this->scriptFailedLatest($this->application('scripted', 9930, ['custom_blueprint' => "bun install --frozen-lockfile\nbun run check\n"]));
        ManagedDatabase::factory()->for($this->team)->for($this->bench)->create(['name' => 'fresh_db', 'db_user' => 'fresh_db', 'db_password' => null, 'status' => ManagedDatabase::CREATING]);
        ManagedDatabase::factory()->for($this->team)->for($this->bench)->create(['name' => 'broken_db', 'db_user' => 'broken_db', 'db_password' => null, 'status' => ManagedDatabase::FAILED]);
        $archive = ManagedDatabase::factory()->postgres()->for($this->team)->for($this->bench)->create(['name' => 'bench_archive', 'db_user' => 'bench_archive', 'last_backup_at' => now()->subHours(20)]);
        app(DatabaseBackups::class)->keep($archive, new BackupListing(array_map(
            fn(string $stamp, int $size): Backup => new Backup($stamp, Backup::at($stamp), $size, path: "/var/coresmith/backups/bench_archive/bench_archive-{$stamp}.sql.gz"),
            ['20261201023000', '20261130023000'],
            [1_468_006, 2_048],
        )), 31_536_000);
        $deleted = ManagedDatabase::factory()->postgres()->for($this->team)->for($this->bench)->create(['name' => 'bench_orders', 'db_user' => 'bench_orders', 'created_at' => now()->subMonths(2), 'dropped_at' => now()->subHours(3), 'deleted_at' => now()->subHours(3), 'backups_kept_until' => now()->addDays(7)->subHours(3)]);
        app(DatabaseBackups::class)->keep($deleted, new BackupListing(array_map(
            fn(string $stamp): Backup => new Backup($stamp, Backup::at($stamp), 524_288, path: "/var/coresmith/backups/bench_orders/bench_orders-{$stamp}.sql.gz"),
            ['20261221023000', '20261220023000'],
        )), 31_536_000);
        ManagedDatabase::factory()->postgres()->for($this->team)->for($this->bench)->create(['name' => 'bench_ledger_old', 'db_user' => 'bench_ledger_old', 'created_at' => now()->subMonths(3), 'dropped_at' => now()->subDays(9), 'deleted_at' => now()->subDays(9), 'backups_kept_until' => now()->subDays(2)]);
        SqliteDatabase::factory()->for(Application::query()->where('slug', 'relay-edge')->sole())->create([
            'files' => [['path' => 'storage/relay.db', 'bytes' => 18_874_368], ['path' => 'storage/sessions.sqlite', 'bytes' => 90_112]],
            'last_backup_at' => now()->subHours(5),
        ]);
        $this->application('forge-copy', 9970, ['env_variables' => "APP_ENV=production\nDB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_PORT=5432\nDB_DATABASE=forge\nDB_USERNAME=forge\nDB_PASSWORD=copied-from-forge"]);

        foreach (array_values(self::PROJECTS) as $index => $code) {
            $invitee = User::factory()->create(['name' => 'Invitee ' . $code, 'email' => "invitee-{$code}@coresmith.test", 'password' => $password]);
            Team::factory()->create(['name' => 'Invitee ' . $code, 'slug' => 'invitee-' . $code, 'owner_id' => $invitee->id])->members()->attach($invitee, ['role' => TeamRole::Owner->value]);
            $this->team->members()->attach(User::factory()->create(['name' => 'Narrow ' . $code, 'email' => "narrow-{$code}@coresmith.test", 'password' => $password]), ['role' => TeamRole::Member->value]);

            $newPassword = User::factory()->create(['name' => 'New password ' . $code, 'email' => "new-password-{$code}@coresmith.test", 'password' => $password]);
            $newPasswordTeam = Team::factory()->create(['name' => 'New password ' . $code, 'slug' => 'new-password-' . $code, 'owner_id' => $newPassword->id]);
            $newPasswordTeam->members()->attach($newPassword, ['role' => TeamRole::Owner->value]);
            $newPassword->forceFill(['current_team_id' => $newPasswordTeam->id])->save();

            $this->failedLatest($this->application("deploy-{$code}", 8100 + $index * 30));
            $scratch = $this->application("scratch-{$code}", 8110 + $index * 30);
            $this->aiDeployment($scratch, "ai-{$code}", 8950 + $index * 10);
            $this->bundledSsr($scratch, "rust-ssr-{$code}", 8250 + $index * 10, ApplicationType::Rust);
            $this->bundledSsr($scratch, "go-ssr-{$code}", 8850 + $index * 10, ApplicationType::Go);
            $this->application("doomed-{$code}", 8120 + $index * 30);
            $this->application("filed-{$code}", 9400 + $index * 10);
            $this->application("setup-{$code}", 9650 + $index * 10);
            $this->application("named-{$code}", 9550 + $index * 10);
            $this->application("copied-{$code}", 9850 + $index * 10, ['env_variables' => "APP_ENV=production\nDB_CONNECTION=mysql\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=forge\nDB_USERNAME=forge\nDB_PASSWORD=" . bin2hex(random_bytes(8))]);
            $this->application("migrate-{$code}", 9750 + $index * 10);
            $this->application("stock-{$code}", 9450 + $index * 10)->replicate()->forceFill([
                'name' => "redirect-{$code}",
                'slug' => "redirect-{$code}",
                'handle' => "redirect-{$code}",
                'system_user' => "coresmith-app-redirect-{$code}",
                'domain' => "redirect-{$code}.invalid",
                'repository_url' => "https://github.com/monoventech/redirect-{$code}",
                'base_port' => 8900 + $index * 10,
                'current_release' => null,
            ])->saveQuietly();
            $runtimes = $this->server("runtimes-{$code}", '198.51.100.' . (70 + $index), ServerStatus::Active);
            $runtimes->forceFill(['installed_runtimes' => ['php' => ['8.4.1', '8.3.33']]])->save();
            $this->application("rt-{$code}", 8000, MonovenTenant::stack(['php' => ['8.4.1', 'composer.json', '^8.4']], ['name' => 'laravel', 'major' => 13]), $runtimes);
            $pinned = $this->application("rt-pin-{$code}", 8010, MonovenTenant::stack(['php' => ['8.4.1', '.tool-versions', '8.4.1']], ['name' => 'laravel', 'major' => 13]), $runtimes);
            $bunbox = $this->server("bunbox-{$code}", '198.51.100.' . (100 + $index), ServerStatus::Active);
            $bunbox->forceFill(['installed_runtimes' => ['bun' => ['1.4.2']]])->save();
            $this->bunApplication($pinned, $bunbox, "bun-api-{$code}", 8000, '>=1.1');
            $this->bunApplication($pinned, $bunbox, "bun-pin-{$code}", 8010, 'bun@1.4.2');

            ManagedDatabase::factory()->redis()->for($this->team)->for($this->bench)->create(['name' => "doomed_{$code}", 'db_user' => "doomed_{$code}"]);
            ManagedDatabase::factory()->redis()->for($this->team)->for($this->bench)->create(['name' => "memo_{$code}", 'db_user' => null, 'port' => 6400 + $index]);
            ManagedDatabase::factory()->for($this->team)->for($this->bench)->create(['name' => "reveal_{$code}", 'db_user' => "reveal_{$code}"]);
            ManagedDatabase::factory()->for($this->team)->for($this->bench)->create(['name' => "stuck_{$code}", 'db_user' => "stuck_{$code}", 'db_password' => null, 'status' => ManagedDatabase::FAILED]);

            $this->server("rename-{$code}", '198.51.100.' . (50 + $index), ServerStatus::Active);
            $shell = $this->server("shell-{$code}", '198.51.100.' . (90 + $index), ServerStatus::Active);
            TerminalSession::query()->create([
                'id' => self::terminalId($code),
                'team_id' => $this->team->id,
                'server_id' => $shell->id,
                'user_id' => User::query()->where('email', self::OWNER_EMAIL)->value('id'),
                'mode' => TerminalMode::Root,
                'status' => TerminalStatus::Open,
                'started_at' => now(),
                'last_input_at' => now(),
                'last_seen_at' => now(),
            ]);
            $this->server("detach-{$code}", '127.0.0.1', ServerStatus::Active)->forceFill(['ssh_port' => 1])->save();
            $this->rekeyed("rekeyed-{$code}", '203.0.113.' . (20 + $index));
            $this->rekeyed("dismiss-{$code}", '203.0.113.' . (40 + $index));
            $this->application("busy-{$code}", 9200 + $index * 10);
            $this->application("php-{$code}", 9300 + $index * 10, ['app_size' => 'medium']);
            $held = $this->application("held-{$code}", 9500 + $index * 10, ['current_release' => '20261112-091400', ...MonovenTenant::stack(['php' => ['8.4.20', 'composer.json', '^8.2']], ['name' => 'laravel', 'major' => 13])]);
            Deployment::factory()->for($held)->create([
                'release' => '20261112-091400',
                'status' => DeploymentStatus::Succeeded,
                'stack' => ['runtimes' => ['php' => ['runtime' => 'php', 'version' => '8.4.20', 'source' => 'composer.json', 'detail' => '^8.2', 'held_by' => ['nette/schema 1.3.2', 'nette/utils 4.0.5'], 'newest' => '8.5.10']]],
            ]);
            $this->server("live-{$code}", '198.51.100.' . (80 + $index), ServerStatus::Active);
            $this->realtime("realtime-{$code}", 9120 + $index * 10, [
                'env_variables' => "APP_ENV=staging\nQUEUE_CONNECTION=redis\nREVERB_APP_ID=realtime-{$code}\nREVERB_APP_KEY=key-{$code}\nREVERB_APP_SECRET=" . bin2hex(random_bytes(16)),
                'processes' => [['name' => 'queue', 'command' => SmartToggles::HORIZON_COMMAND]],
            ]);
        }

        $this->githubFixtures($tenant->applications['atlas']);
        $this->domainReach($tenant->applications['atlas']);
        $this->repositoryChecks();
        $this->answered500();
        $this->cronFixtures();

        $this->rekeyed('rekeyed-server', '203.0.113.30');
        $this->unreachable('down-01', '198.51.100.70');
        $this->shortOfMemory('hot-01', '198.51.100.71');
        $this->ssrDidNotStart($this->realtime('ssr-failed', 9220, [], Server::query()->where('name', 'hot-01')->sole()));
        $this->server('empty-server', '203.0.113.11', ServerStatus::Pending);
        $this->aiFixtures();
        $this->connectFixtures();
        $this->tagFixtures();
        $this->processFixtures();
        $this->databasePasswordFixtures();
        $this->serverWithNoFreePorts();
        $this->serverWithManyDatabases();
        $this->serviceFixtures($tenant->owner, $developer, $tenant->servers['forge-02']);
        $this->auditFixtures();
        $this->invitations($tenant->owner);
        $this->auditTrail($tenant->owner);

        $this->otherTeams($tenant->owner, $password);
        $this->connectionWithoutItsApp($tenant->owner);
        $this->encoreStorage();

        activity()
            ->withProperties(['from' => '0.1.0', 'to' => '0.1.1', 'trigger' => 'auto', 'duration_seconds' => 94, 'signature' => 'unchecked'])
            ->createdAt(now()->addMinutes(self::METRICS_AHEAD_MINUTES))
            ->log('panel_updated');

        $this->managedPanel();
    }

    private function managedPanel(): void
    {
        $paths = UpdatePaths::fromConfig();

        File::deleteDirectory($paths->root());
        File::deleteDirectory($paths->state());
        File::ensureDirectoryExists($paths->releases() . '/0.1.0-0000000/public');
        File::ensureDirectoryExists($paths->shared() . '/storage');
        File::put($paths->shared() . '/.env', "APP_ENV=e2e\n");

        $release = app(ReleaseLayout::class)->seal($paths->releases() . '/0.1.0-0000000', [
            'version' => '0.1.0',
            'commit' => '0000000',
            'tag' => 'v0.1.0',
            'signature' => 'unchecked',
            'fingerprint' => null,
            'built_by' => 'installer',
        ]);

        symlink($release->path, $paths->current());
    }

    private function cloudServers(CloudProvider $hetzner): void
    {
        $creating = $this->cloudServer($hetzner, 'creating-server', '4720');
        CloudTask::start($creating, CloudTask::CREATE, 'create', ['image_label' => 'Ubuntu 24.04', 'region_label' => 'Falkenstein (fsn1)']);
        CloudTask::advance($creating, 'boot');
        ProvisioningLog::append($creating, 'creating creating-server at Hetzner Cloud, cx22 in fsn1 with Ubuntu 24.04');
        ProvisioningLog::append($creating->fresh(), 'Hetzner Cloud accepted it as server 4720, waiting for it to boot');

        $failed = $this->cloudServer($hetzner, 'failed-create', '4721', '203.0.113.121');
        CloudTask::start($failed, CloudTask::CREATE, 'create', ['image_label' => 'Ubuntu 24.04', 'region_label' => 'Falkenstein (fsn1)']);
        CloudTask::advance($failed, 'ssh');
        CloudTask::fail($failed, "failed-create is running at 203.0.113.121, but Coresmith couldn't sign in over SSH within 10 minutes. The last error was: SSH authentication failed for root@203.0.113.121. Try again to keep waiting, or destroy it and provision another.");

        $lost = $this->cloudServer($hetzner, 'lost-create', null);
        CloudTask::start($lost, CloudTask::CREATE, 'create', ['image_label' => 'Ubuntu 24.04', 'region_label' => 'Falkenstein (fsn1)', 'uncertain' => 3]);
        CloudTask::fail($lost, "Coresmith couldn't get an answer from Hetzner Cloud after three tries. Check the Hetzner Cloud console for a server called lost-create: if there is one, delete it there, then remove this server and provision it again.");

        $refused = $this->cloudServer($hetzner, 'refused-create', null);
        CloudTask::start($refused, CloudTask::CREATE, 'create', ['image_label' => 'Ubuntu 24.04', 'region_label' => 'Falkenstein (fsn1)']);
        CloudTask::fail($refused, 'Hetzner Cloud refused the request. Hetzner Cloud said: server type cx22 is not available in hel1. Remove this server and provision it again with another size or region.');

        foreach (array_values(self::PROJECTS) as $index => $code) {
            Server::factory()->fromProvider($hetzner)->create([
                'name' => "destroy-{$code}",
                'ip_address' => '203.0.113.' . (140 + $index),
                'status' => ServerStatus::Active,
                'provider_server_id' => "48{$index}0",
                'provider_monthly_cost' => '3.79',
                'provider_currency' => 'EUR',
                'meta' => ['cpu_cores' => 2, 'memory_mb' => 4096, 'disk_gb' => 40],
                'host_key_fingerprint' => null,
            ]);
        }

        $protected = Server::factory()->fromProvider($hetzner)->create([
            'name' => 'destroy-failed',
            'ip_address' => '203.0.113.139',
            'status' => ServerStatus::Active,
            'provider_server_id' => '4799',
            'provider_monthly_cost' => '3.79',
            'provider_currency' => 'EUR',
            'host_key_fingerprint' => null,
        ]);
        CloudTask::start($protected, CloudTask::DESTROY, 'delete');
        CloudTask::fail($protected, "Hetzner Cloud refused the request. Hetzner Cloud said: server is protected. Try again once that's fixed, or delete it in the Hetzner Cloud console and then detach it here.");

        $this->destroying($hetzner, 'destroying-server', '4797', '203.0.113.138');

        foreach (array_values(self::PROJECTS) as $index => $code) {
            $this->destroying($hetzner, "gone-{$code}", '48' . (50 + $index), '203.0.113.' . (160 + $index));
        }

        foreach (array_values(self::PROJECTS) as $index => $code) {
            Server::factory()->fromProvider($hetzner)->create([
                'name' => "resize-{$code}",
                'ip_address' => '203.0.113.' . (150 + $index),
                'status' => ServerStatus::Active,
                'provider_server_id' => "49{$index}0",
                'provider_monthly_cost' => '3.79',
                'provider_currency' => 'EUR',
                'meta' => ['cpu_cores' => 2, 'memory_mb' => 4096, 'disk_gb' => 40],
                'host_key_fingerprint' => null,
            ]);
        }

        $stuck = Server::factory()->fromProvider($hetzner)->create([
            'name' => 'resize-failed',
            'ip_address' => '203.0.113.159',
            'status' => ServerStatus::Active,
            'provider_server_id' => '4998',
            'provider_monthly_cost' => '3.79',
            'provider_currency' => 'EUR',
            'meta' => ['cpu_cores' => 2, 'memory_mb' => 4096, 'disk_gb' => 40],
            'host_key_fingerprint' => null,
        ]);
        CloudTask::start($stuck, CloudTask::RESIZE, 'change', ['from' => 'cx22', 'to' => 'cx32', 'power_cycle' => true]);
        CloudTask::fail($stuck, 'Hetzner Cloud refused the request. Hetzner Cloud said: no capacity. resize-failed was started again on cx22.');

        foreach (array_values(self::PROJECTS) as $index => $code) {
            $retry = $this->cloudServer($hetzner, "retry-{$code}", '47' . (30 + $index));
            CloudTask::start($retry, CloudTask::CREATE, 'create', ['image_label' => 'Ubuntu 24.04', 'region_label' => 'Falkenstein (fsn1)']);
            CloudTask::advance($retry, 'boot');
            CloudTask::fail($retry, "Hetzner Cloud didn't finish starting retry-{$code} within 10 minutes. It may still be starting: try again to keep waiting, or destroy it.");
        }
    }

    private function destroying(CloudProvider $account, string $name, string $instance, string $ip): void
    {
        $server = Server::factory()->fromProvider($account)->create([
            'name' => $name,
            'ip_address' => $ip,
            'status' => ServerStatus::Active,
            'provider_server_id' => $instance,
            'provider_monthly_cost' => '3.79',
            'provider_currency' => 'EUR',
            'meta' => ['cpu_cores' => 2, 'memory_mb' => 4096, 'disk_gb' => 40],
            'host_key_fingerprint' => null,
        ]);

        CloudTask::start($server, CloudTask::DESTROY, 'delete', ['requested' => true, 'instance' => $instance]);
        ProvisioningLog::append($server, "destroying {$name} at Hetzner Cloud");
    }

    private function cloudServer(CloudProvider $account, string $name, ?string $instance, ?string $ip = null): Server
    {
        return Server::factory()->fromProvider($account)->creating()->create([
            'name' => $name,
            'ip_address' => $ip,
            'provider_server_id' => $instance,
            'provider_monthly_cost' => '3.79',
            'provider_currency' => 'EUR',
            'host_key_fingerprint' => null,
        ]);
    }

    private function aiDeployment(Application $template, string $name, int $port): void
    {
        $application = $template->replicate()->forceFill([
            'name' => $name,
            'slug' => $name,
            'handle' => $name,
            'system_user' => 'coresmith-app-' . $name,
            'domain' => $name . '.bench.monoven.io',
            'repository_url' => 'https://github.com/monoventech/' . $name,
            'base_port' => $port,
            'type' => ApplicationType::Js,
            'framework' => 'vue',
            'current_release' => null,
        ]);
        $application->saveQuietly();

        $started = CarbonImmutable::now()->subMinutes(20);

        Deployment::factory()->for($application)->create([
            'release' => $started->format('Ymd-His'),
            'branch' => 'main',
            'commit_hash' => 'a1c4e5f' . substr(hash('sha1', $name), 0, 33),
            'commit_message' => 'Add the sales chart',
            'commit_author' => 'Priya Nair',
            'status' => DeploymentStatus::Failed,
            'log' => implode("\n", [
                '[09:15:00] clone: fetching over https',
                'Cloning into release ' . $started->format('Ymd-His'),
                '[09:15:03] deps: installing dependencies',
                '$ npm ci',
                'added 312 packages in 9s',
                '[09:15:40] build: building the release',
                '$ npm run build',
                '> vite build',
                'transforming...',
                'error during build:',
                'Could not resolve "./components/Chart.vue" from "resources/js/app.js"',
                '[09:15:52] deploy failed: Build assets failed',
            ]),
            'started_at' => $started,
            'finished_at' => $started->addSeconds(52),
            'created_at' => $started,
        ]);
    }

    private function aiFixtures(): void
    {
        $provider = AiProvider::query()->create([
            'team_id' => $this->team->id,
            'type' => AiProviderType::OpenAiCompatible,
            'base_url' => self::aiFake(),
            'models' => ['fake-large', 'fake-small'],
            'checked_at' => now(),
        ]);

        AiSetting::query()->create([
            'team_id' => $this->team->id,
            'enabled' => true,
            'main_provider_id' => $provider->id,
            'main_model' => 'fake-large',
            'small_provider_id' => $provider->id,
            'small_model' => 'fake-small',
        ]);
    }

    private function auditTrail(User $owner): void
    {
        $developer = User::query()->where('email', self::DEVELOPER_EMAIL)->first();

        foreach (range(1, 55) as $index) {
            activity()
                ->performedOn($this->team)
                ->causedBy($index % 5 === 0 && $developer !== null ? $developer : $owner)
                ->withProperties(['name' => "deploy-token-{$index}"])
                ->createdAt(now()->subDays(10)->subHours($index))
                ->log('api_token_created');
        }

        activity()->performedOn($this->team)->withProperties(['bucket' => 's3://monoven-backups/'])->createdAt(now()->subDays(9))->log('offsite_backup_copied');
        activity()
            ->performedOn(Server::query()->where('name', 'forge-01')->sole())
            ->withProperties(['command' => 'systemctl reload caddy', 'exit_code' => 0, 'output_length' => 0])
            ->createdAt(now()->subDays(8))
            ->log(SSHConnection::COMMAND_ACTIVITY);
    }

    private function invitations(User $owner): void
    {
        TeamInvitation::factory()->for($this->team)->withToken(self::WAITING_INVITATION_TOKEN)->create(['email' => 'waiting@coresmith.test', 'invited_by' => $owner->id]);
        TeamInvitation::factory()->for($this->team)->withToken(self::EXPIRED_INVITATION_TOKEN)->expired()->create(['email' => 'expired@coresmith.test', 'invited_by' => $owner->id]);
    }

    private function databasePasswordFixtures(): void
    {
        $vault = $this->server('vault-01', '127.0.0.1', ServerStatus::Active);
        $vault->forceFill(['ssh_port' => 1])->save();

        ManagedDatabase::factory()->for($this->team)->for($vault)->create(['name' => 'vault_production', 'db_user' => 'vault_app']);
        ManagedDatabase::factory()->redis()->for($this->team)->for($vault)->create(['name' => 'vault_cache', 'db_user' => null]);

        $unused = $this->server('vault-02', '127.0.0.1', ServerStatus::Active);
        $unused->forceFill(['ssh_port' => 1, 'meta' => [...(array) $unused->meta, 'installed_databases' => ['redis']]])->save();
    }

    private function bundledSsr(Application $template, string $name, int $port, ApplicationType $type): void
    {
        $language = $type === ApplicationType::Rust ? ['rust' => ['1.100.1', 'Cargo.toml', '1.85']] : ['go' => ['1.27.0', 'go.mod', '1.27']];
        $attributes = MonovenTenant::stack([...$language, 'nodejs' => ['24.11.1', 'package.json', '>=22']], tooling: new JsTooling('npm', true, true, false, ssr: true), packages: ['inertia' => true]);

        $template->replicate()->forceFill([
            'name' => $name,
            'slug' => $name,
            'handle' => $name,
            'system_user' => 'coresmith-app-' . $name,
            'domain' => $name . '.bench.monoven.io',
            'repository_url' => 'https://github.com/monoventech/' . $name,
            'base_port' => $port,
            'type' => $type,
            'framework' => $type === ApplicationType::Rust ? RustFrameworks::LARAVEL : GoFrameworks::LARAVEL,
            'toggles' => [],
            'ssr_port' => null,
            ...$attributes,
        ])->saveQuietly();
    }

    private function bunApplication(Application $template, Server $server, string $name, int $port, string $detail): void
    {
        $template->replicate()->forceFill([
            'server_id' => $server->id,
            'name' => $name,
            'slug' => $name,
            'handle' => $name,
            'system_user' => 'coresmith-app-' . $name,
            'domain' => $name . '.bench.monoven.io',
            'repository_url' => 'https://github.com/monoventech/' . $name,
            'base_port' => $port,
            'type' => ApplicationType::Js,
            'framework' => null,
            'js_runtime' => 'bun',
            ...MonovenTenant::stack(['bun' => ['1.4.2', 'package.json', $detail]]),
        ])->saveQuietly();
    }

    private function serverWithNoFreePorts(): void
    {
        $full = $this->server('full-01', '127.0.0.1', ServerStatus::Active);
        $full->forceFill(['ssh_port' => 1])->save();

        $spent = $this->application('spent-0', PortAllocator::RANGE_START, ['deleted_at' => now()->subDay()], $full);

        foreach (range(PortAllocator::RANGE_START + PortAllocator::BLOCK_SIZE, PortAllocator::RANGE_END, PortAllocator::BLOCK_SIZE) as $index => $port) {
            $name = 'spent-' . ($index + 1);

            $spent->replicate()->forceFill(['name' => $name, 'slug' => $name, 'system_user' => 'coresmith-app-' . $name, 'domain' => $name . '.bench.monoven.io', 'base_port' => $port])->saveQuietly();
        }
    }

    private function serverWithManyDatabases(): void
    {
        $full = Server::query()->where('name', 'full-01')->sole();

        foreach (range(1, 55) as $index) {
            $name = sprintf('archive_%02d', $index);

            ManagedDatabase::factory()->for($this->team)->for($full)->create(['name' => $name, 'db_user' => $name]);
        }
    }

    private function serviceFixtures(User $owner, User $developer, Server $shared): void
    {
        $server = $this->server('agents-01', '203.0.113.60', ServerStatus::Active);
        $server->forceFill([
            'meta' => [...(array) $server->meta, 'memory_mb' => 16000, 'systemd' => 255, LocalNetwork::META => (new LocalNetwork(true, [], ['203.0.113.60'], ['127.0.0.53']))->toMeta()],
            'installed_runtimes' => ['nodejs' => ['24.11.1'], 'python' => ['3.14.2']],
        ])->save();
        $service = fn(string $name, array $attributes = []): Service => Service::factory()->for($this->team)->for($server)->create([
            'name' => $name,
            'slug' => $name,
            'system_user' => Service::USER_PREFIX . $name,
            'created_by' => $owner->id,
            'command' => 'node bot.js',
            'active_state' => 'active',
            'memory_bytes' => 84 * 1024 * 1024,
            'started_at' => now()->subHours(3),
            'read_at' => now(),
            ...$attributes,
        ]);

        foreach (array_values(self::PROJECTS) as $code) {
            $service("bot-{$code}", ['variables' => "BOT_TOKEN=secret-{$code}\n"]);
            $service("doomed-{$code}");
            $service("runner-{$code}", ['kind' => ServiceKind::Amp, 'folder' => 'code', 'command' => "amp --no-tui --runner-id runner-{$code}", 'memory_mb' => 4096, 'wanted' => false, 'awaits_sign_in' => true, 'active_state' => null, 'memory_bytes' => null, 'started_at' => null]);
            CheckIn::factory()->for($this->team)->create(['name' => "pi-{$code}", 'created_by' => $owner->id, 'last_at' => now()->subSeconds(40)]);
        }

        $service('lena-runner', ['server_id' => $shared->id, 'created_by' => $developer->id]);
        CheckIn::factory()->for($this->team)->create(['name' => 'garage-pi', 'created_by' => $owner->id, 'last_at' => now()->subHours(2), 'quiet_since' => now()->subMinutes(115)]);
        CheckIn::factory()->for($this->team)->create(['name' => 'lena-nas', 'created_by' => $developer->id, 'last_at' => now()->subSeconds(20)]);
    }

    private function processFixtures(): void
    {
        $server = $this->server('busy-01', '203.0.113.176', ServerStatus::Active);
        $queue = [['name' => 'queue', 'command' => SmartToggles::QUEUE_COMMAND]];
        $this->application('busy-shop', 9700, ['processes' => $queue, 'toggles' => ['reverb' => true]], $server);
        $this->application('busy-api', 9720, ['processes' => $queue], $server);
        $this->application('busy-blog', 9710, ['power_state' => PowerState::Sleeping], $server);
        $orders = new Stack(['go' => new ResolvedRuntime('go', '1.27.4', 'go.mod', '>=1.27.4', true)], languageTooling: ['mains' => ['.' => 'orders', 'cmd/reconciler' => 'reconciler', 'cmd/nightly' => 'nightly'], 'web' => '.', 'vendored' => false, 'templ' => null, 'listen' => [], 'flag' => null, 'grpc' => false, 'goose' => null, 'encore' => ['service' => 'orders', 'workers' => [['name' => 'order-reconciler', 'binary' => 'reconciler', 'args' => [], 'stop' => null], ['name' => 'nightlyreconciliationofallorders', 'binary' => 'nightly', 'args' => [], 'stop' => null]]]]);
        $this->application('busy-orders', 9730, ['type' => ApplicationType::Go, 'framework' => 'encore', ...$orders->applicationAttributes(), 'env_variables' => null, 'processes' => [['name' => 'orderreconciler', 'command' => '/var/coresmith/apps/busy-orders/current/.coresmith/bin/reconciler', 'encore_worker' => 'order-reconciler'], ['name' => 'nightlyreconciliationofallorders', 'command' => '/var/coresmith/apps/busy-orders/current/.coresmith/bin/nightly', 'encore_worker' => 'nightlyreconciliationofallorders']]], $server);
        $started = '@' . now()->subHours(3)->getTimestamp();
        $reading = fn(int $restarts): array => ProcessStates::parse(implode("\n\n", [
            "Id=coresmith-app-busy-shop-fpm.service\nActiveState=active\nSubState=running\nNRestarts=0\nMemoryCurrent=104857600\nActiveEnterTimestamp={$started}",
            "Id=coresmith-app-busy-shop-queue.service\nActiveState=active\nSubState=running\nNRestarts={$restarts}\nMemoryCurrent=62914560\nActiveEnterTimestamp={$started}",
            "Id=coresmith-app-busy-shop-reverb.service\nActiveState=failed\nSubState=failed\nNRestarts=0\nMemoryCurrent=[not set]\nActiveEnterTimestamp=",
            "Id=coresmith-app-busy-api-fpm.service\nActiveState=active\nSubState=running\nNRestarts=0\nMemoryCurrent=83886080\nActiveEnterTimestamp={$started}",
            "Id=coresmith-app-busy-api-queue.service\nActiveState=active\nSubState=running\nNRestarts=0\nMemoryCurrent=52428800\nActiveEnterTimestamp={$started}",
            "Id=coresmith-app-busy-blog-fpm.service\nActiveState=inactive\nSubState=dead\nNRestarts=0\nMemoryCurrent=[not set]\nActiveEnterTimestamp=",
            "Id=coresmith-app-busy-orders-web.service\nActiveState=active\nSubState=running\nNRestarts=0\nMemoryCurrent=31457280\nActiveEnterTimestamp={$started}",
            "Id=coresmith-app-busy-orders-orderreconciler.service\nActiveState=active\nSubState=running\nNRestarts=0\nMemoryCurrent=20971520\nActiveEnterTimestamp={$started}",
            "Id=coresmith-app-busy-orders-nightlyreconciliationofallorders.service\nActiveState=active\nSubState=running\nNRestarts=0\nMemoryCurrent=12582912\nActiveEnterTimestamp={$started}",
        ]));

        app(ProcessStates::class)->record($server, $reading(0));
        app(ProcessStates::class)->record($server, $reading(14));
    }

    private function tagFixtures(): void
    {
        foreach (array_values(self::PROJECTS) as $index => $code) {
            $this->server("tags-{$code}", '203.0.113.' . (170 + $index), ServerStatus::Active);
        }

        $this->server('tagged-01', '203.0.113.175', ServerStatus::Active)->forceFill(['tags' => ['production', 'eu']])->save();
    }

    private function connectFixtures(): void
    {
        foreach (array_values(self::PROJECTS) as $code) {
            $this->server("connect-{$code}", '127.0.0.1', ServerStatus::Pending)->forceFill(['ssh_port' => 1])->save();
        }

        $this->server('refused-01', '203.0.113.12', ServerStatus::Pending)->forceFill([
            'ssh_user' => 'deploy',
            'last_connection_error' => 'The server refused the password for deploy. Check it and try again.',
        ])->save();

        $this->server('coresmith-box', '127.0.0.1', ServerStatus::Pending)->forceFill([
            'runs_coresmith' => true,
            'last_connection_error' => "sshd doesn't listen on 127.0.0.1, so Coresmith can't reach it from this machine and the old settings are back. Check ListenAddress in /etc/ssh/sshd_config.",
        ])->save();
    }

    private function auditFixtures(): void
    {
        $blocked = [
            ['key' => 'port_80', 'severity' => 'blocker', 'title' => 'Port 80 is in use by nginx', 'detail' => 'Coresmith needs port 80 to serve your apps over HTTPS. Stop and disable nginx, or let Coresmith do it.', 'fix' => 'stop-nginx'],
            ['key' => 'app_port_8080', 'severity' => 'warning', 'title' => 'Port 8080 is in use by node', 'detail' => 'It is inside the range Coresmith gives apps (8000–9999). Apps get other ports, or stop the process to free it.', 'fix' => null],
            ['key' => 'mysql', 'severity' => 'info', 'title' => 'MySQL is already running', 'detail' => 'Coresmith creates app databases on it and never reconfigures, restarts or removes it.', 'fix' => null],
            ['key' => 'apparmor', 'severity' => 'info', 'title' => 'AppArmor is on', 'detail' => 'Coresmith works alongside it, nothing to change.', 'fix' => null],
        ];
        $ready = [
            ['key' => 'app_users', 'severity' => 'warning', 'title' => '1 app account from an earlier Coresmith setup', 'detail' => 'Coresmith may have set this server up before. Provisioning reuses it.', 'fix' => null],
            ['key' => 'ports_free', 'severity' => 'info', 'title' => 'Ports 80 and 443 are free', 'detail' => 'Coresmith takes them when provisioning runs.', 'fix' => null],
        ];
        $done = fn(array $findings): array => ['state' => 'done', 'ran_at' => now()->addHours(5)->toIso8601String(), 'findings' => $findings];

        $connected = now()->subMinutes(5);

        $this->server('audit-server', '203.0.113.60', ServerStatus::Pending)->forceFill(['audit' => $done($blocked), 'last_connected_at' => $connected])->save();
        $this->server('checking-server', '203.0.113.61', ServerStatus::Pending)->forceFill(['audit' => ['state' => 'running', 'started_at' => now()->addHours(5)->toIso8601String()], 'last_connected_at' => $connected])->save();
        $panelHost = $this->server('panel-host', '203.0.113.63', ServerStatus::Pending);
        $panelHost->forceFill(['audit' => $done(app(PreProvisioningAudit::class)->report("== users\ncoresmith\n== panel\n/opt/coresmith\n/etc/systemd/system/coresmith-horizon.service\n", $panelHost)->toArray()), 'last_connected_at' => $connected])->save();
        $ownHost = $this->server('own-host', '127.0.0.2', ServerStatus::Pending);
        $ownHost->forceFill(['audit' => $done(app(PreProvisioningAudit::class)->report("== users\ncoresmith\n== panel\n/opt/coresmith\n", $ownHost)->toArray()), 'last_connected_at' => $connected])->save();

        foreach (array_values(self::PROJECTS) as $index => $code) {
            $this->server("blocked-{$code}", '203.0.113.' . (70 + $index), ServerStatus::Pending)->forceFill(['audit' => $done($blocked), 'last_connected_at' => $connected])->save();
            $this->server("ready-{$code}", '203.0.113.' . (80 + $index), ServerStatus::Pending)->forceFill(['audit' => $done($ready), 'last_connected_at' => $connected])->save();
        }

        $failed = fn(Server $server) => $server->forceFill([
            'last_connected_at' => $connected,
            'status' => ServerStatus::Failed,
            'provisioning_phase' => 3,
            'provisioning_error' => "Directories failed. The command exited with code 1.\nmkdir: cannot create directory '/var/coresmith': Read-only file system",
            'provisioning_log' => "[09:12:01] phase 1 of 8, Operating system: started\n[09:12:03] phase 1 of 8, Operating system: done\n[09:12:03] phase 2 of 8, Base system: started\n[09:14:40] phase 2 of 8, Base system: done\n[09:14:40] phase 3 of 8, Runtimes: started\n[09:16:02] phase 3 of 8, Runtimes: done\n[09:16:02] phase 4 of 8, Directories: started\n[09:16:03] phase 4 of 8, Directories: failed. SSH command failed with exit code 1.",
        ])->save();

        $failed($this->server('halfway-server', '203.0.113.62', ServerStatus::Pending));

        foreach (array_values(self::PROJECTS) as $index => $code) {
            $failed($this->server("stalled-{$code}", '203.0.113.' . (90 + $index), ServerStatus::Pending));
        }
    }

    private function answered500(): void
    {
        $application = $this->application('answered-500', 9900);
        $this->succeeded($application, 2 * 60, 'v2.0.0');
        $application->deployments()->latest('id')->firstOrFail()->forceFill(['live_status' => 500, 'live_detail' => 'No application encryption key has been specified.'])->save();
    }

    private function repositoryChecks(): void
    {
        foreach (array_values(self::PROJECTS) as $index => $code) {
            $this->application("unchecked-{$code}", 9700 + $index * 10, [
                'repository_url' => "git@gitlab.com:acme/unchecked-{$code}.git",
                'status' => ApplicationStatus::Pending,
                'current_release' => null,
                'repository_check_pending' => true,
            ]);
            $this->application("proposal-{$code}", 9800 + $index * 10, [
                'web_directory' => '/',
                'status' => ApplicationStatus::Pending,
                'current_release' => null,
                'repository_check_pending' => true,
                'repository_check' => [
                    'state' => 'proposal',
                    'commit' => '9f3c2e1a4b5c6d7e8f9012345678901234567890',
                    'blockers' => [
                        ['field' => 'framework', 'reason' => "There is no artisan file at the repository's root, so this isn't a Laravel app.", 'fix' => 'Pick Plain PHP, or Symfony if it uses Symfony.'],
                        ['field' => 'web_directory', 'reason' => 'There is no index.php, so the web root / would serve nothing.', 'fix' => 'Set the web root to /public, where index.php is.'],
                    ],
                    'proposal' => [
                        'verdict' => 'ready',
                        'fields' => ['type' => 'php', 'framework' => '', 'js_runtime' => null, 'web_directory' => '/public', 'version' => '8.5.10'],
                        'sources' => [],
                        'unsettled' => [],
                        'blockers' => [],
                        'label' => 'Plain PHP, PHP 8.5.10',
                    ],
                ],
            ]);
        }
    }

    private function githubFixtures(Application $atlas): void
    {
        $this->repositoryCatalog();

        $removed = $this->removedConnection();

        $this->linkedApplication('linked-app', 8070);
        $this->linkedApplication('pushing-app', 8080, ['quick_deploy' => true, 'polled_at' => now()->subSeconds(30), 'current_release' => '20261001-120000']);
        $this->linkedApplication('orphaned-app', 8090, ['source_provider_id' => $removed->id]);
        $this->logAt($atlas, 'application_relinked', ['from' => $removed->id, 'to' => $this->github->id, 'repository' => 'monoventech/atlas'], CarbonImmutable::now()->subHours(6));

        foreach (array_values(self::PROJECTS) as $index => $code) {
            $this->linkedApplication("linked-{$code}", 8400 + $index * 10, ['current_release' => '20261001-120000']);
        }
    }

    private function repositoryCatalog(): void
    {
        $listing = [
            ['70000001', 'monoventech/atlas', true, 'main', ['main', 'dev']],
            ['70000002', 'monoventech/ledger', true, 'main', ['main', 'dev']],
            ['70000003', 'monoventech/relay', true, 'trunk', ['trunk', 'release/2.0']],
            ['70000004', 'monoventech/storefront', false, 'main', ['main', 'dev']],
        ];
        $expires = now()->addYear();
        $repositories = [];

        foreach ($listing as $position => [$id, $fullName, $private, $default, $branches]) {
            $repositories[] = [
                'id' => $id,
                'full_name' => $fullName,
                'private' => $private,
                'default_branch' => $default,
                'archived' => false,
                'pushed_at' => now()->subHours(($position + 1) * 18)->toIso8601ZuluString(),
            ];

            Cache::put(RepositoryCatalog::branchesKey($this->github, $id), $branches, $expires);
        }

        Cache::put(RepositoryCatalog::key($this->github), ['total' => count($repositories), 'truncated' => false, 'repositories' => $repositories], $expires);
    }

    private function connectionWithoutItsApp(User $owner): void
    {
        $stray = Team::factory()->create(['name' => 'Stray Works', 'slug' => 'stray', 'owner_id' => $owner->id]);
        $stray->members()->attach($owner, ['role' => TeamRole::Owner->value]);

        foreach (array_values(self::PROJECTS) as $code) {
            CloudProvider::factory()->for($stray)->create(['name' => "Sandbox {$code}", 'api_token' => "hetzner-stray-{$code}-never-sent"]);
        }

        Server::factory()->for($stray)->create([
            'name' => 'stray-01',
            'region' => 'lon1',
            'ip_address' => '198.51.100.92',
            'status' => ServerStatus::Active,
            'os_name' => 'ubuntu',
            'os_version' => '24.04',
            'provisioning_phase' => 8,
            'last_connected_at' => now(),
        ]);

        $connection = SourceProvider::factory()->for($stray)->create([
            'type' => SourceProviderType::GitHubApp->value,
            'github_app_id' => strtolower((string) Str::ulid()),
            'name' => 'stray-works',
            'account_type' => 'Organization',
            'repository_selection' => 'selected',
            'installation_id' => '51846',
            'access_token' => null,
            'token_expires_at' => null,
        ]);
        $expires = now()->addYear();

        Cache::put(RepositoryCatalog::key($connection), ['total' => 1, 'truncated' => false, 'repositories' => [
            ['id' => '70000201', 'full_name' => 'stray-works/harbor', 'private' => true, 'default_branch' => 'main', 'archived' => false, 'pushed_at' => now()->subDay()->toIso8601ZuluString()],
        ]], $expires);
        Cache::put(RepositoryCatalog::branchesKey($connection, '70000201'), ['main'], $expires);
    }

    private function removedConnection(): SourceProvider
    {
        $connection = SourceProvider::factory()->for($this->team)->create([
            'github_app_id' => $this->github->github_app_id,
            'name' => 'monoven-labs',
            'account_type' => 'Organization',
            'repository_selection' => 'selected',
            'installation_id' => '51843',
        ]);

        $connection->disconnect();

        return $connection;
    }

    private function otherTeams(User $owner, string $password): void
    {
        $acme = Team::factory()->create(['name' => 'Acme Labs', 'slug' => 'acme', 'owner_id' => $owner->id]);
        $acme->members()->attach($owner, ['role' => TeamRole::Admin->value]);
        $acme->members()->attach(User::factory()->create(['name' => 'Elin Larsen', 'email' => self::ACME_OWNER_EMAIL, 'password' => $password]), ['role' => TeamRole::Owner->value]);
        $acme->members()->attach(User::factory()->create(['name' => 'Tomas Novak', 'email' => self::ACME_MEMBER_EMAIL, 'password' => $password]), ['role' => TeamRole::Member->value]);

        $acmeWeb = Server::factory()->for($acme)->create([
            'name' => 'acme-web',
            'region' => 'lon1',
            'ip_address' => '198.51.100.90',
            'status' => ServerStatus::Active,
            'os_name' => 'ubuntu',
            'os_version' => '24.04',
            'provisioning_phase' => 8,
            'last_connected_at' => now(),
        ]);

        $portal = Application::factory()->for($acme)->for($acmeWeb)->create([
            'name' => 'acme-portal',
            'slug' => 'acme-portal',
            'system_user' => 'coresmith-app-acme-portal',
            'type' => ApplicationType::Php,
            'framework' => 'laravel',
            'php_version' => null,
            'domain' => 'portal.acme.test',
            'repository_url' => 'https://github.com/acme/portal',
            'repository_branch' => 'main',
            'base_port' => 8000,
            'status' => ApplicationStatus::Deploying,
        ]);

        $started = CarbonImmutable::now()->subMinutes(3);
        $release = $started->format('Ymd-His');

        Deployment::factory()->for($portal)->create([
            'release' => $release,
            'branch' => 'main',
            'commit_hash' => 'a1b2c3d' . substr(hash('sha1', 'acme-portal'), 0, 33),
            'commit_message' => 'Move to PHP 8.5',
            'commit_author' => 'Maya Lindqvist',
            'status' => DeploymentStatus::Running,
            'started_at' => $started,
            'stale_after' => $started->addSeconds(InstallRuntimes::window()),
            'created_at' => $started,
            'stack' => MonovenTenant::stack(['php' => ['8.5.10', 'composer.json', '^8.5']], ['name' => 'laravel', 'major' => 13])['stack'],
            'log' => implode("\n", [
                '[' . $started->format('H:i:s') . '] release ' . $release . ' · branch main · triggered by Maya Lindqvist',
                '[' . $started->addSeconds(1)->format('H:i:s') . '] clone: fetching over https',
                'commit a1b2c3d by Maya Lindqvist',
                '[' . $started->addSeconds(9)->format('H:i:s') . '] deps: resolving runtimes from the repository',
                'PHP 8.5.10 from composer.json (^8.5), active until Dec 2027, not installed yet',
                '[' . $started->addSeconds(10)->format('H:i:s') . '] deps: installing PHP 8.5.10, compiling it, usually 5–15 minutes the first time',
            ]),
        ]);

        TeamDomain::factory()->for($acme)->create(['hostname' => 'panel.acme.test']);
        TeamSsoConnection::factory()->for($acme)->create(['issuer' => 'https://idp.acme.invalid', 'client_id' => 'coresmith-e2e', 'email_domain' => 'acme.test']);

        $northwind = Team::factory()->create(['name' => 'Northwind Ops', 'slug' => 'northwind', 'owner_id' => $owner->id]);
        $northwind->members()->attach($owner, ['role' => TeamRole::Admin->value]);
        TeamDomain::factory()->for($northwind)->verified()->create(['hostname' => 'panel.northwind.test']);
        TeamSsoConnection::factory()->for($northwind)->enabled()->create(['issuer' => 'https://idp.northwind.invalid', 'client_id' => 'coresmith-e2e', 'email_domain' => 'northwind.test']);
        Server::factory()->for($northwind)->create([
            'name' => 'northwind-web',
            'region' => 'fra1',
            'ip_address' => '198.51.100.91',
            'status' => ServerStatus::Active,
            'os_name' => 'ubuntu',
            'os_version' => '24.04',
            'provisioning_phase' => 8,
            'last_connected_at' => now(),
        ]);

        foreach (array_values(self::PROJECTS) as $index => $code) {
            $lab = Team::factory()->create(['name' => 'Lab ' . $code, 'slug' => 'lab-' . $code, 'owner_id' => $owner->id]);
            $lab->members()->attach($owner, ['role' => TeamRole::Owner->value]);
            $this->registeredApp($lab, $owner, "lab-{$code}", (string) (1041300 + $index));
            CloudProvider::factory()->vultr()->for($lab)->create(['name' => 'Spare', 'api_token' => "vultr-{$code}-never-sent"]);
        }

        $paused = Team::factory()->create(['name' => 'Paused Works', 'slug' => 'paused', 'owner_id' => $owner->id]);
        $paused->members()->attach($owner, ['role' => TeamRole::Owner->value]);
        SourceProvider::factory()->for($paused)->githubApp($this->registeredApp($paused, $owner, 'paused-works', '1041310'))->create([
            'name' => 'paused-works',
            'account_type' => 'Organization',
            'repository_selection' => 'all',
            'installation_id' => '51844',
            'suspended_at' => now()->subDay(),
            'access_token' => null,
            'token_expires_at' => null,
        ]);

        $tidewater = Team::factory()->create(['name' => 'Tidewater Ops', 'slug' => 'tidewater', 'owner_id' => $owner->id]);
        $tidewater->members()->attach($owner, ['role' => TeamRole::Owner->value]);
        $ivo = User::factory()->create(['name' => 'Ivo Brandt', 'email' => self::TIDEWATER_CONNECTOR_EMAIL]);
        $tidewater->members()->attach($ivo, ['role' => TeamRole::Admin->value, 'sees_everything' => true]);
        SourceProvider::factory()->for($tidewater)->create([
            'type' => SourceProviderType::GitLab->value,
            'name' => 'tidewater-ops',
            'installation_id' => null,
            'scopes' => SourceProviderType::GitLab->scopes(),
            'connected_by' => $ivo->id,
        ]);
        TeamInvitation::factory()->for($tidewater)->create(['email' => 'harbour@coresmith.test', 'role' => TeamRole::Developer, 'invited_by' => $ivo->id]);

        $foundry = Team::factory()->create(['name' => 'Foundry', 'slug' => 'foundry', 'owner_id' => $owner->id]);
        $foundry->members()->attach($owner, ['role' => TeamRole::Owner->value]);
        SourceProvider::factory()->for($foundry)->create(['name' => 'foundry-works', 'access_token' => 'ghs_foundry_never_sent']);

        $kiln = Team::factory()->create(['name' => 'Kiln', 'slug' => 'kiln', 'owner_id' => $owner->id]);
        $kiln->members()->attach($owner, ['role' => TeamRole::Owner->value]);
        SourceProvider::factory()->for($kiln)->create(['name' => 'kiln-works', 'access_token' => 'ghs_kiln_never_sent']);
        $kilnCloud = CloudProvider::factory()->for($kiln)->create(['name' => 'Hetzner Cloud', 'api_token' => 'kiln-e2e-never-sent']);
        $kiln01 = Server::factory()->fromProvider($kilnCloud)->creating()->create(['name' => 'kiln-01', 'host_key_fingerprint' => null]);
        CloudTask::start($kiln01, CloudTask::CREATE, 'create', ['image_label' => 'Ubuntu 24.04', 'region_label' => 'Falkenstein (fsn1)']);
        CloudTask::advance($kiln01, 'ssh');

        foreach (['Quench' => null, 'Temper' => now()->subMinutes(5)] as $name => $connectedAt) {
            $slug = strtolower($name);
            $team = Team::factory()->create(['name' => $name, 'slug' => $slug, 'owner_id' => $owner->id]);
            $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
            SourceProvider::factory()->for($team)->create(['name' => "{$slug}-works", 'access_token' => "ghs_{$slug}_never_sent"]);
            Server::factory()->for($team)->create(['name' => "{$slug}-01", 'status' => ServerStatus::Pending, 'host_key_fingerprint' => null, 'last_connected_at' => $connectedAt]);
        }

        $this->harbor($owner);
        $this->gitHosts($owner);
        $this->quarry($owner);
    }

    private function quarry(User $owner): void
    {
        $quarry = Team::factory()->create(['name' => 'Quarry', 'slug' => 'quarry', 'owner_id' => $owner->id]);
        $quarry->members()->attach($owner, ['role' => TeamRole::Owner->value]);
        $pit = Server::factory()->active()->for($quarry)->create(['name' => 'quarry-01', 'host_key_fingerprint' => null]);
        $seams = collect(range(1, ProjectController::PROJECTS_PER_PAGE + 1))->map(fn(int $n): Project => Project::factory()->for($quarry)->create(['name' => sprintf('Seam %02d', $n)]));

        foreach (range(1, ProjectPresenter::CARD_APPS + 2) as $n) {
            Application::factory()->for($quarry)->for($pit)->create(['base_port' => 8600 + $n * 10, 'name' => "seam-{$n}", 'slug' => "quarry-seam-{$n}", 'domain' => "seam-{$n}.example.invalid", 'project_id' => $seams->first()->id]);
        }

        foreach (range(1, ProjectController::UNFILED_PER_PAGE + 1) as $n) {
            $name = sprintf('rubble-%02d', $n);
            Application::factory()->for($quarry)->for($pit)->create(['base_port' => 8700 + $n * 10, 'name' => $name, 'slug' => "quarry-{$name}", 'domain' => "{$name}.example.invalid"]);
        }

        foreach (range(1, DeletedDatabases::PER_PAGE + 1) as $n) {
            $name = sprintf('spoil_%02d', $n);
            $spoil = ManagedDatabase::factory()->postgres()->for($quarry)->for($pit)->create(['name' => $name, 'db_user' => $name, 'created_at' => now()->subMonth(), 'dropped_at' => now()->subHours($n), 'deleted_at' => now()->subHours($n), 'backups_kept_until' => now()->addDays(7)->subHours($n)]);
            app(DatabaseBackups::class)->keep($spoil, new BackupListing([new Backup('20261221023000', Backup::at('20261221023000'), 524_288, path: "/var/coresmith/backups/{$name}/{$name}-20261221023000.sql.gz")]), 31_536_000);
        }
    }

    private function harbor(User $owner): void
    {
        $harbor = Team::factory()->create(['name' => 'Harbor', 'slug' => 'harbor', 'owner_id' => $owner->id, 'app_domain' => 'apps.harbor.invalid']);
        $harbor->members()->attach($owner, ['role' => TeamRole::Owner->value]);
        $read = now()->toIso8601String();
        $dock = Server::factory()->active()->for($harbor)->create(['name' => 'harbor-01', 'host_key_fingerprint' => null, 'public_addresses' => ['ipv4' => '203.0.113.40', 'ipv4_open' => true, 'ipv6' => ['2001:db8::40'], 'private' => [], 'checked_at' => $read]]);
        $pier = Server::factory()->active()->for($harbor)->create(['name' => 'harbor-02', 'host_key_fingerprint' => null, 'public_addresses' => ['ipv4' => '198.51.100.41', 'ipv4_open' => true, 'ipv6' => [], 'private' => [], 'checked_at' => $read]]);

        $ledger = Application::factory()->for($harbor)->for($dock)->create(['base_port' => 8900, 'name' => 'ledger', 'slug' => 'harbor-ledger', 'domain' => 'ledger.example.invalid', 'additional_domains' => ['ledger.apps.harbor.invalid'], 'default_domain' => 'ledger.apps.harbor.invalid', 'current_release' => '20261129-091500', 'status' => ApplicationStatus::Active]);
        Cache::put(CertificateCheck::cacheKey($ledger), ['domains' => [
            'ledger.example.invalid' => ['expires_at' => null, 'checked_at' => $read],
            'ledger.apps.harbor.invalid' => ['expires_at' => now()->addDays(80)->toIso8601String(), 'checked_at' => $read],
        ]], now()->addYear());
        $ledger->forceFill(['domain_reach' => [
            'ledger.example.invalid' => [
                'ready' => false,
                'problems' => ["ledger.example.invalid doesn't point anywhere yet. Add an A record pointing at 203.0.113.40, then check again."],
                'notes' => [],
                'records' => [['type' => 'A', 'name' => 'ledger.example.invalid', 'value' => '203.0.113.40', 'note' => null]],
                'checked_at' => $read,
            ],
            'ledger.apps.harbor.invalid' => ['ready' => true, 'problems' => [], 'notes' => [], 'records' => [], 'checked_at' => $read],
        ]])->save();
        Application::factory()->for($harbor)->for($dock)->create(['base_port' => 8910, 'name' => 'quay', 'slug' => 'harbor-quay', 'domain' => 'quay.example.invalid', 'default_domain_off' => true, 'current_release' => '20261129-091600', 'status' => ApplicationStatus::Active]);
        Application::factory()->for($harbor)->for($dock)->create(['base_port' => 8920, 'name' => 'wharf', 'slug' => 'harbor-wharf', 'domain' => 'wharf.apps.harbor.invalid', 'default_domain' => 'wharf.apps.harbor.invalid', 'current_release' => '20261129-091700', 'status' => ApplicationStatus::Active]);

        foreach (array_values(self::PROJECTS) as $index => $code) {
            Application::factory()->for($harbor)->for($dock)->create(['base_port' => 8950 + $index * 10, 'name' => "berth-{$code}", 'slug' => "harbor-berth-{$code}", 'domain' => "berth-{$code}.apps.harbor.invalid", 'default_domain' => "berth-{$code}.apps.harbor.invalid", 'current_release' => '20261129-091800', 'status' => ApplicationStatus::Active]);
        }

        Cache::put(CheckDefaultDomain::cacheKey($harbor), [
            'domain' => 'apps.harbor.invalid',
            'checked_at' => $read,
            'servers' => [
                ['id' => (string) $dock->getKey(), 'name' => 'harbor-01', 'usable' => true, 'via' => 'wildcard', 'lines' => ['*.apps.harbor.invalid points here.'], 'records' => []],
                ['id' => (string) $pier->getKey(), 'name' => 'harbor-02', 'usable' => false, 'via' => null, 'lines' => ["*.apps.harbor.invalid points at harbor-01, so apps on harbor-02 can't use it. Give them a domain of their own, or connect Cloudflare in Settings so Coresmith adds each app's record."], 'records' => [['type' => 'A', 'name' => '*.apps.harbor.invalid', 'value' => '198.51.100.41', 'note' => null]]],
            ],
        ], now()->addDays(CheckDefaultDomain::KEEP_DAYS));
        Cache::put(SeededAddressResolver::CACHE_KEY, ['*.apps.harbor.invalid' => ['203.0.113.40'], 'coresmith.example.com' => []], now()->addYear());
        $this->harborMoves($harbor, $dock, $pier);
    }

    private function gitHosts(User $owner): void
    {
        $larkspur = Team::factory()->create(['name' => 'Larkspur', 'slug' => 'larkspur', 'owner_id' => $owner->id]);
        $larkspur->members()->attach($owner, ['role' => TeamRole::Owner->value]);
        $lark = Server::factory()->active()->for($larkspur)->create(['name' => 'lark-01', 'ip_address' => '203.0.113.60', 'host_key_fingerprint' => null]);
        $expires = now()->addYear();
        $connection = fn(SourceProviderType $type, string $name): SourceProvider => SourceProvider::factory()->for($larkspur)->create([
            'type' => $type->value,
            'name' => $name,
            'installation_id' => null,
            'access_token' => "{$type->value}-e2e-never-sent",
            'refresh_token' => null,
            'token_expires_at' => $expires,
            'scopes' => $type->scopes(),
            'connected_by' => $owner->id,
        ]);
        $gitlab = $connection(SourceProviderType::GitLab, 'larkspur');
        $bitbucket = $connection(SourceProviderType::Bitbucket, 'larkspur-bb');

        Cache::put(OAuthRepositoryCatalog::key($gitlab), ['total' => 2, 'truncated' => false, 'repositories' => [
            ['id' => '51001', 'full_name' => 'larkspur/shop', 'ssh_url' => 'git@gitlab.com:larkspur/shop.git', 'default_branch' => 'main', 'private' => true],
            ['id' => '51002', 'full_name' => 'larkspur/docs', 'ssh_url' => 'git@gitlab.com:larkspur/docs.git', 'default_branch' => 'trunk', 'private' => false],
        ]], $expires);
        Cache::put(OAuthRepositoryCatalog::branchesKey($gitlab, '51001'), ['main', 'develop'], $expires);
        Cache::put(OAuthRepositoryCatalog::branchesKey($gitlab, '51002'), ['trunk'], $expires);
        Cache::put(OAuthRepositoryCatalog::key($bitbucket), ['total' => 1, 'truncated' => false, 'repositories' => [
            ['id' => self::LARKSPUR_BITBUCKET_ID, 'full_name' => 'larkspur/ledger', 'ssh_url' => 'git@bitbucket.org:larkspur/ledger.git', 'default_branch' => 'main', 'private' => true],
        ]], $expires);
        Cache::put(OAuthRepositoryCatalog::branchesKey($bitbucket, self::LARKSPUR_BITBUCKET_ID), ['main', 'release'], $expires);

        $app = fn(string $name, int $port, array $attributes = []): Application => Application::factory()->for($larkspur)->for($lark)->create([
            'name' => $name,
            'slug' => "lark-{$name}",
            'system_user' => "coresmith-app-lark-{$name}",
            'source_provider_id' => $gitlab->id,
            'repository_id' => '51001',
            'repository_url' => 'git@gitlab.com:larkspur/shop.git',
            'repository_provider' => 'gitlab',
            'repository_branch' => 'main',
            'base_port' => $port,
            ...$attributes,
        ]);

        $shop = $app('shop', 8000, ['repository_key_id' => '7', 'quick_deploy' => true, 'current_release' => '20261220-101500', 'status' => ApplicationStatus::Active]);
        WebhookEndpoint::query()->create(['application_id' => $shop->id, 'provider' => 'gitlab', 'secret' => Str::random(40), 'active' => true, 'hook_id' => '9', 'last_status' => 202, 'last_delivered_at' => now()->subMinutes(12)]);
        $app('docs', 8010, ['repository_id' => '51002', 'repository_url' => 'git@gitlab.com:larkspur/docs.git', 'repository_branch' => 'trunk']);

        foreach (array_values(self::PROJECTS) as $index => $code) {
            $app("refused-{$code}", 8100 + $index * 10, ['repository_link_error' => "GitLab didn't let Coresmith add the deploy key and webhook to larkspur/shop. It said: 403 Forbidden. Copy the public key and add it to the repository yourself, or make larkspur a maintainer of the repository, then try again."]);
        }
    }

    private function harborMoves(Team $harbor, Server $dock, Server $pier): void
    {
        $commit = str_repeat('7e1c', 10);
        $app = fn(Server $server, string $name, int $port, array $attributes = []): Application => Application::query()->forceCreate([
            'team_id' => $harbor->getKey(),
            'server_id' => $server->getKey(),
            'name' => $name,
            'slug' => "harbor-{$name}",
            'type' => ApplicationType::Php,
            'framework' => 'laravel',
            'repository_url' => "https://github.com/monoven/{$name}.git",
            'repository_branch' => 'main',
            'system_user' => "coresmith-app-harbor-{$name}",
            'base_port' => $port,
            'php_version' => '8.5.5',
            'default_domain_off' => true,
            ...$attributes,
        ]);
        $read = now()->toIso8601String();
        $deployed = fn(Application $application, Server $server, string $release, array $attributes = []): Deployment => Deployment::factory()->for($application)->create([
            'server_id' => $server->getKey(),
            'status' => DeploymentStatus::Succeeded,
            'release' => $release,
            'commit_hash' => $commit,
            'commit_message' => 'Ship the harbor timetable',
            'started_at' => now()->subHours(3),
            'finished_at' => now()->subHours(3)->addMinutes(2),
            ...$attributes,
        ]);
        $moving = function (Application $application, Server $from, Server $to, int $port, array $move) {
            $snapshot = MoveSnapshot::take($application->fresh());
            $application->forceFill(['server_id' => $to->getKey(), 'base_port' => $port, 'current_release' => $move['release'] ?? null])->save();

            return ApplicationMove::create([
                'application_id' => $application->getKey(),
                'team_id' => $application->team_id,
                'from_server_id' => $from->getKey(),
                'to_server_id' => $to->getKey(),
                'snapshot' => $snapshot,
                ...array_diff_key($move, ['release' => true]),
            ]);
        };

        $app($dock, 'barge', 8700, ['status' => ApplicationStatus::Pending, 'env_variables' => "APP_ENV=production\nDB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_DATABASE=barge"]);

        $hull = $app($dock, 'hull', 8710, ['domain' => 'hull.example.invalid', 'current_release' => '20261130-080000', 'status' => ApplicationStatus::Active]);
        $deployed($hull, $dock, '20261130-080000');
        $failed = $deployed($hull, $pier, '20261130-093000', ['status' => DeploymentStatus::Failed, 'trigger' => 'move', 'failure_reason' => 'npm run build exited with 1. Fix the build, then move hull again.']);
        ApplicationMove::create(['application_id' => $hull->getKey(), 'team_id' => $harbor->getKey(), 'from_server_id' => $dock->getKey(), 'to_server_id' => $pier->getKey(), 'deployment_id' => $failed->getKey(), 'state' => ApplicationMove::FAILED, 'snapshot' => MoveSnapshot::take($hull->fresh()), 'failure' => $failed->failure_reason, 'finished_at' => now()->subMinutes(30)]);

        foreach (array_values(self::PROJECTS) as $index => $code) {
            $app($dock, "skiff-{$code}", 8750 + $index * 10, ['status' => ApplicationStatus::Pending]);

            $raft = $app($dock, "raft-{$code}", 8800 + $index * 10, ['status' => ApplicationStatus::Pending, 'env_variables' => "APP_ENV=production\nDB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_DATABASE=raft_{$code}"]);
            $raft->databases()->attach(ManagedDatabase::factory()->postgres()->for($harbor)->for($dock)->create(['name' => "raft_{$code}", 'db_user' => "raft_{$code}"]));

            $voyage = $app($dock, "voyage-{$code}", 8200 + $index * 10, ['domain' => "voyage-{$code}.example.invalid", 'current_release' => '20261130-090000', 'status' => ApplicationStatus::Active]);
            $deployed($voyage, $dock, '20261130-090000');
            $pending = Deployment::factory()->for($voyage)->create(['server_id' => $pier->getKey(), 'status' => DeploymentStatus::Pending, 'trigger' => 'move', 'pinned_commit' => $commit]);
            $moving($voyage, $dock, $pier, 8400 + $index * 10, ['deployment_id' => $pending->getKey(), 'state' => ApplicationMove::DEPLOYING]);

            $ferry = $app($dock, "ferry-{$code}", 8300 + $index * 10, ['domain' => "ferry-{$code}.example.invalid", 'additional_domains' => ["www.ferry-{$code}.example.invalid"], 'current_release' => '20261130-090000', 'status' => ApplicationStatus::Active]);
            $deployed($ferry, $dock, '20261130-090000');
            $live = $deployed($ferry, $pier, '20261130-120000', ['trigger' => 'move', 'pinned_commit' => $commit, 'started_at' => now()->subMinutes(40), 'finished_at' => now()->subMinutes(38)]);
            $moving($ferry, $dock, $pier, 8500 + $index * 10, ['deployment_id' => $live->getKey(), 'state' => ApplicationMove::CUT_OVER, 'cut_over_at' => now()->subMinutes(38), 'release' => '20261130-120000']);
            $ferry->forceFill(['domain_reach' => [
                "ferry-{$code}.example.invalid" => ['ready' => true, 'problems' => [], 'notes' => [], 'records' => [], 'checked_at' => $read],
                "www.ferry-{$code}.example.invalid" => ['ready' => false, 'problems' => ["www.ferry-{$code}.example.invalid points at 203.0.113.40, which isn't harbor-02. Point it at 198.51.100.41, then check again."], 'notes' => [], 'records' => [['type' => 'A', 'name' => "www.ferry-{$code}.example.invalid", 'value' => '198.51.100.41', 'note' => null]], 'checked_at' => $read],
            ]])->save();
        }
    }

    private function registeredApp(Team $team, User $owner, string $login, string $appId): GitHubApp
    {
        return GitHubApp::factory()->withoutWebhook()->for($team)->create([
            'app_id' => $appId,
            'slug' => "coresmith-{$login}",
            'name' => "Coresmith {$login}",
            'owner_login' => $login,
            'owner_type' => 'Organization',
            'html_url' => "https://github.com/apps/coresmith-{$login}",
            'created_by' => $owner->id,
        ]);
    }

    public static function moverEmail(string $code): string
    {
        return "mover-{$code}@coresmith.test";
    }

    public static function twoFactorEmail(string $code): string
    {
        return "two-factor-{$code}@coresmith.test";
    }

    public static function twoFactorSecret(string $code): string
    {
        return str_pad('CORESMITHTWOFACTOR' . strtoupper($code), 32, 'A');
    }

    private function twoFactorUsers(string $password): void
    {
        foreach (array_values(self::PROJECTS) as $code) {
            $user = User::factory()->withTwoFactor()->create([
                'name' => "Two-factor {$code}",
                'email' => self::twoFactorEmail($code),
                'password' => $password,
                'two_factor_secret' => encrypt(self::twoFactorSecret($code)),
            ]);
            $team = Team::factory()->create(['name' => "Two-factor {$code}", 'slug' => "two-factor-{$code}", 'owner_id' => $user->id]);
            $team->members()->attach($user, ['role' => TeamRole::Owner->value]);
            $user->forceFill(['current_team_id' => $team->id])->save();
        }
    }

    private function movers(): void
    {
        $codes = app(MoveCodes::class);
        $password = Hash::make(self::PASSWORD);

        foreach (array_values(self::PROJECTS) as $index => $code) {
            $mover = User::factory()->create(['name' => 'Jordan Mover', 'email' => self::moverEmail($code), 'password' => $password]);
            $landed = Team::factory()->create(['name' => "Landed {$code}", 'slug' => "landed-{$code}", 'owner_id' => $mover->getKey()]);
            $landed->members()->attach($mover, ['role' => TeamRole::Owner->value]);
            $mover->forceFill(['current_team_id' => $landed->getKey()])->save();

            $ip = '192.0.2.' . (220 + $index);
            $cloud = (new KeyPairGenerator)->generate('coresmith-cloud');
            Server::factory()->for($landed)->create([
                'name' => "landed-{$code}-01",
                'ip_address' => $ip,
                'ssh_private_key' => $cloud->privateKey,
                'ssh_public_key' => $cloud->publicKey,
                'status' => ServerStatus::Moving,
                'os_name' => 'ubuntu',
                'os_version' => '24.04',
                'provisioning_phase' => 8,
                'host_key_fingerprint' => 'SHA256:' . substr(base64_encode(hash('sha256', "landed-{$code}", true)), 0, 43),
                'takeover' => ['state' => 'failed', 'error' => "Coresmith couldn't reach landed-{$code}-01 at {$ip}:22. Check it's on and reachable, then try again.", 'attempts' => 1, 'cloud_key' => $cloud->publicKey],
            ]);

            $move = $codes->create($mover);
            $move->forceFill(['file' => app(MoveFile::class)->seal($this->arrivals($code, $index), $codes->read($codes->text($move)))])->save();

            $this->leaving($mover, "Leaving {$code}", "leaving-{$code}", '203.0.113.' . (160 + $index));
            $this->leaving($mover, "Homelab {$code}", "homelab-{$code}", '192.168.0.' . (10 + $index));
            $away = $this->leaving($mover, "On The Way {$code}", "on-the-way-{$code}", '203.0.113.' . (170 + $index));
            $away->forceFill(['moving_at' => now()->subHour(), 'moving_to' => 'https://app.coresmith.io', 'moving_edition' => 'cloud', 'move_file' => "{\"format\":1}\n"])->save();
            $away->servers()->update(['status' => ServerStatus::Moving->value]);
        }
    }

    private function leaving(User $owner, string $name, string $slug, string $ip): Team
    {
        $team = Team::factory()->create(['name' => $name, 'slug' => $slug, 'owner_id' => $owner->getKey()]);
        $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
        $server = Server::factory()->for($team)->active()->create(['name' => "{$slug}-01", 'ip_address' => $ip, 'host_key_fingerprint' => 'SHA256:' . substr(base64_encode(hash('sha256', $slug, true)), 0, 43)]);
        Application::factory()->for($team)->for($server)->create(['name' => "{$slug}-site", 'slug' => "{$slug}-site", 'system_user' => 'coresmith-app-' . substr(md5($slug), 0, 8)]);

        return $team;
    }

    /**
     * @return array<string, mixed>
     */
    private function arrivals(string $code, int $index): array
    {
        $key = (new KeyPairGenerator)->generate('coresmith-cloud');

        return [
            'id' => (string) Str::uuid(),
            'made_at' => now()->toIso8601String(),
            'from' => 'https://app.coresmith.io',
            'team' => ['name' => "Arrivals {$code}", 'slug' => "arrivals-{$code}"],
            'members' => [['email' => "teammate-{$code}@coresmith.test", 'role' => TeamRole::Member->value]],
            'cloud_providers' => [],
            'servers' => [[
                'ref' => 's1', 'cloud_provider' => null, 'name' => "arrivals-{$code}-01", 'ip_address' => '192.0.2.' . (200 + $index), 'ssh_port' => 22, 'ssh_user' => 'root',
                'ssh_private_key' => $key->privateKey, 'ssh_public_key' => $key->publicKey, 'host_key_fingerprint' => 'SHA256:' . substr(base64_encode(hash('sha256', "arrivals-{$code}", true)), 0, 43),
                'os_name' => 'ubuntu', 'os_version' => '24.04', 'provisioning_phase' => 8, 'installed_runtimes' => [], 'meta' => ['cpu_cores' => 2, 'memory_mb' => 4096, 'disk_gb' => 80],
                'audit_logging_enabled' => false, 'region' => 'fsn1',
            ]],
            'source_providers' => [['ref' => 'gh', 'type' => SourceProviderType::GitHubApp->value, 'name' => 'Arrivals on GitHub', 'custom_host' => null]],
            'applications' => [[
                'ref' => 'a1', 'server' => 's1', 'source_provider' => 'gh', 'name' => 'storefront', 'slug' => "arrivals-{$code}-storefront", 'type' => ApplicationType::Php->value,
                'framework' => 'laravel', 'repository_url' => 'https://github.com/arrivals/storefront', 'repository_id' => '9001', 'system_user' => "coresmith-app-arr{$code}",
                'base_port' => 8100, 'php_version' => '8.5.5', 'status' => ApplicationStatus::Active->value,
            ]],
            'webhook_endpoints' => [],
            'databases' => [[
                'server' => 's1', 'type' => 'mysql', 'name' => 'storefront', 'db_user' => 'storefront', 'db_password' => Str::random(24), 'host' => '127.0.0.1', 'port' => 3306,
                'status' => 'active', 'privilege_level' => 'full', 'extensions' => [], 'is_external' => false,
            ]],
            'backup_destination' => null,
        ];
    }

    private function server(string $name, string $ip, ServerStatus $status): Server
    {
        return Server::factory()->for($this->team)->create([
            'name' => $name,
            'region' => 'ams3',
            'ip_address' => $ip,
            'status' => $status,
            'os_name' => $status === ServerStatus::Active ? 'ubuntu' : null,
            'os_version' => $status === ServerStatus::Active ? '24.04' : null,
            'meta' => $status === ServerStatus::Active ? ['cpu_cores' => 2, 'memory_mb' => 4096, 'disk_gb' => 80] : null,
            'provisioning_phase' => $status === ServerStatus::Active ? 8 : null,
            'host_key_fingerprint' => $status === ServerStatus::Active ? 'SHA256:' . substr(base64_encode(hash('sha256', $name, true)), 0, 43) : null,
            'last_connected_at' => $status === ServerStatus::Active ? now() : null,
        ]);
    }

    private function unreachable(string $name, string $ip): void
    {
        $server = $this->server($name, $ip, ServerStatus::Active);

        $server->forceFill([
            'unreachable_since' => now()->subMinutes(25),
            'connection_failures' => 25,
            'last_connection_error' => ServerReachability::reason($server, new UnableToConnectException('Cannot connect to ' . $ip . ':22. Error 111. Connection refused')),
            'last_connected_at' => now()->subMinutes(26),
        ])->save();
    }

    private function shortOfMemory(string $name, string $ip): void
    {
        $server = $this->server($name, $ip, ServerStatus::Active);
        $newest = CarbonImmutable::now()->startOfMinute()->addMinutes(self::METRICS_AHEAD_MINUTES);

        foreach ([97, 97, 98] as $step => $memory) {
            ServerMetric::factory()->for($server)->create([
                'memory_percent' => $memory,
                'disk_percent' => 40,
                'recorded_at' => $newest->subMinutes(2 - $step),
            ]);
        }
    }

    private function rekeyed(string $name, string $ip): void
    {
        $this->server($name, $ip, ServerStatus::Active)->forceFill([
            'host_key_fingerprint' => self::ORIGINAL_HOST_KEY,
            'pending_host_key_fingerprint' => self::PRESENTED_HOST_KEY,
            'host_key_changed_at' => now()->subMinutes(9),
        ])->save();
    }

    /**
     * @param  array{schedule: string, command: string}  $scheduler
     */
    private function cronRuns(array $scheduler): void
    {
        $reports = ['schedule' => '0 6 * * *', 'command' => 'php artisan reports:send'];
        $backup = ['schedule' => '0 3 * * 0', 'command' => 'php artisan backup:clean'];
        $sync = ['schedule' => '*/15 * * * *', 'command' => 'node scripts/sync.js'];
        $runs = $this->application('cron-runs', 8560, ['cron_jobs' => [$scheduler, $reports, $backup, $sync]]);
        $seen = now()->subDays(8)->getTimestamp();

        $this->succeeded($runs, 4 * 60, 'v1.0.0');
        $runs->forceFill(['cron_runs' => [
            CronJobs::id($scheduler) => ['seen' => $seen, 'last' => ['started' => now()->subSeconds(40)->getTimestamp(), 'seconds' => 1, 'exit' => 0], 'running' => null],
            CronJobs::id($reports) => ['seen' => $seen, 'last' => ['started' => now()->subHours(2)->getTimestamp(), 'seconds' => 12, 'exit' => 1], 'running' => null],
            CronJobs::id($backup) => ['seen' => $seen, 'last' => ['started' => now()->subDays(7)->getTimestamp(), 'seconds' => 40, 'exit' => 0], 'running' => null],
        ]])->save();

        MonitorAlert::open($runs->server, MonitorKind::Cron, $runs, level: 'missed', peak: (float) now()->subHour()->getTimestamp(), job: CronJobs::id($backup));
    }

    private function cronFixtures(): void
    {
        $scheduler = ['schedule' => '* * * * *', 'command' => 'php artisan schedule:run'];
        $unreachable = "Couldn't reach bench-01 over SSH. Check it's online, then try again.";

        $cronJobs = $this->application('cron-jobs', 8500, ['cron_jobs' => [
            $scheduler,
            ['schedule' => '0 3 * * *', 'command' => 'php artisan backup:run', 'description' => 'Nightly backup'],
            ['schedule' => '30 8 * * 1', 'command' => 'php artisan report:weekly'],
            ['schedule' => '15 9-17 * * 1-5', 'command' => "php artisan prices:sync\nphp artisan cache:clear --tags=prices", 'description' => 'Price sync'],
        ]]);
        $this->succeeded($cronJobs, 4 * 60, 'v1.2.0');
        $this->schedulerLog($cronJobs, [
            '[2026-11-06 08:11:00] Running [schedule:run] first line',
            ...array_map(fn(int $minute): string => sprintf('[2026-11-06 08:%02d:00] Running [inspire] .... 4ms DONE', $minute + 12), range(0, 44)),
            "[2026-11-06 08:57:00] Running [report:weekly]\tqueued",
            '[2026-11-06 08:58:00] ' . str_repeat('prices:sync updated a long list of products without pausing ', 7),
            '[2026-11-06 08:59:00] Running [backup:run] .... 1s DONE',
            '[2026-11-06 09:00:00] Running [prune] .... DONE',
        ]);

        $this->succeeded($this->application('cron-failed', 8510, ['cron_jobs' => [$scheduler], 'cron_error' => $unreachable]), 4 * 60, 'v1.0.0');
        $cronPaused = $this->application('cron-paused', 8520, ['cron_jobs' => [$scheduler], 'power_state' => PowerState::Stopped]);
        $this->succeeded($cronPaused, 26 * 60, 'v1.0.0');
        Cache::put(ReadSchedulerLog::cacheKey($cronPaused), ['lines' => [], 'error' => "Couldn't read the scheduler log on bench-01.", 'read_at' => now()->subDay()->timestamp], now()->addYear());
        $this->succeeded($this->application('cron-full', 8550, ['cron_jobs' => array_map(fn(int $minute): array => ['schedule' => "{$minute} * * * *", 'command' => "php artisan report:{$minute}"], range(0, CronJobs::MAX_ENTRIES - 1))]), 4 * 60, 'v1.0.0');
        $this->application('cron-new', 8530, ['cron_jobs' => [$scheduler]]);
        $this->cronRuns($scheduler);
        $this->succeeded($this->application('cron-waiting', 8540, ['cron_jobs' => [$scheduler], 'cron_pending_since' => now()->subMinutes(10)]), 4 * 60, 'v1.0.0');

        foreach (array_values(self::PROJECTS) as $index => $code) {
            $this->succeeded($this->application("cron-{$code}", 8600 + $index * 30), 3 * 60, 'v1.0.0');
            $this->succeeded($this->application("cron-toggle-{$code}", 8610 + $index * 30, ['cron_jobs' => [$scheduler]]), 3 * 60, 'v1.0.0');
            $this->succeeded($this->application("cron-failed-{$code}", 8620 + $index * 30, ['cron_jobs' => [$scheduler], 'cron_error' => $unreachable]), 3 * 60, 'v1.0.0');
        }
    }

    /**
     * @param  list<string>  $lines
     */
    private function schedulerLog(Application $application, array $lines): void
    {
        $lines = array_map(fn(string $line): string => mb_substr($line, 0, SchedulerLogReader::LINE_LENGTH), $lines);

        Cache::put(ReadSchedulerLog::cacheKey($application), ['lines' => array_slice($lines, -SchedulerLogReader::LINES), 'error' => null, 'read_at' => now()->subDay()->timestamp], now()->addYear());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function domainReach(Application $atlas): void
    {
        $domain = (string) $atlas->domain;

        $atlas->forceFill(['domain_reach' => [
            $domain => [
                'ready' => false,
                'problems' => ["{$domain} points at 203.0.113.7, which doesn't answer on ports 80 and 443 from the internet. Add an AAAA record pointing at 2001:db8::7, remove the A record and turn on Cloudflare's proxy for {$domain}, so visitors without IPv6 reach it too. Keep the A record only if you can forward ports 80 and 443 to 192.168.0.248. Then check again."],
                'notes' => [],
                'records' => [['type' => 'AAAA', 'name' => $domain, 'value' => '2001:db8::7', 'note' => "Best fix, with Cloudflare's proxy on"]],
                'checked_at' => now()->subMinutes(20)->toIso8601String(),
            ],
        ]])->save();

        $atlas->server->forceFill(['public_addresses' => [
            'ipv4' => '203.0.113.7',
            'ipv4_open' => false,
            'ipv6' => ['2001:db8::7'],
            'checked_at' => now()->subMinutes(20)->toIso8601String(),
        ]])->save();
    }

    private function application(string $name, int $port, array $attributes = [], ?Server $server = null): Application
    {
        return Application::factory()->for($this->team)->for($server ?? $this->bench)->create([
            'name' => $name,
            'slug' => $name,
            'system_user' => 'coresmith-app-' . $name,
            'type' => ApplicationType::Php,
            'framework' => 'laravel',
            ...MonovenTenant::stack(['php' => ['8.5.10', 'composer.json', '^8.4']], ['name' => 'laravel', 'major' => 13]),
            'domain' => $name . '.bench.monoven.io',
            'repository_url' => 'https://github.com/monoventech/' . $name,
            'repository_branch' => 'main',
            'base_port' => $port,
            'status' => ApplicationStatus::Active,
            'env_variables' => "APP_ENV=staging\nDB_PASSWORD=" . bin2hex(random_bytes(12)),
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function linkedApplication(string $name, int $port, array $attributes = []): Application
    {
        return $this->application($name, $port, [
            'source_provider_id' => $this->github->id,
            'repository_id' => '70000003',
            'repository_url' => 'https://github.com/monoventech/relay.git',
            'repository_provider' => 'github',
            'repository_branch' => 'trunk',
            ...$attributes,
        ]);
    }

    private function rolledBack(Application $application): void
    {
        $older = $this->succeeded($application, 3 * 24 * 60, 'v1.4.0');
        $newer = $this->succeeded($application, 2 * 60, 'v1.5.0');

        $this->logAt($application, 'application_rolled_back', ['from' => $newer, 'to' => $older, 'runtimes' => 'unchanged'], CarbonImmutable::now()->subMinutes(90));

        $application->forceFill(['current_release' => $older])->save();
    }

    private function certificatesChecked(Application $application): void
    {
        $this->succeeded($application, 2 * 60, 'v1.0.0');

        $now = CarbonImmutable::now();
        $checked = $now->toIso8601String();

        Cache::put(CertificateCheck::cacheKey($application), ['domains' => [
            'certs.monoven.io' => ['expires_at' => $now->addDays(60)->toIso8601String(), 'checked_at' => $checked],
            'soon.monoven.io' => ['expires_at' => $now->addDays(3)->toIso8601String(), 'checked_at' => $checked],
            'gone.monoven.io' => ['expires_at' => $now->subDays(2)->toIso8601String(), 'checked_at' => $checked],
            'dark.monoven.io' => ['expires_at' => null, 'checked_at' => $checked, 'missing_since' => $now->subHours(2)->toIso8601String()],
        ]], $now->addYear());

        $application->forceFill(['domain_reach' => [
            'dark.monoven.io' => ['ready' => true, 'problems' => [], 'notes' => [], 'records' => [], 'checked_at' => $checked],
        ]])->save();
    }

    private function wwwRedirect(Application $application): void
    {
        $now = CarbonImmutable::now();
        $checked = $now->toIso8601String();

        Cache::put(CertificateCheck::cacheKey($application), ['domains' => [
            'apex-shop.invalid' => ['expires_at' => $now->addDays(60)->toIso8601String(), 'checked_at' => $checked],
            'www.apex-shop.invalid' => ['expires_at' => null, 'checked_at' => $checked],
        ]], $now->addYear());

        $application->forceFill(['domain_reach' => [
            'apex-shop.invalid' => ['ready' => true, 'problems' => [], 'notes' => [], 'records' => [], 'checked_at' => $checked],
            'www.apex-shop.invalid' => [
                'ready' => false,
                'problems' => [],
                'notes' => [
                    'www.apex-shop.invalid sends visitors to apex-shop.invalid once it points at this server.',
                    "www.apex-shop.invalid doesn't point anywhere yet. Add an A record pointing at 203.0.113.10, then check again.",
                ],
                'records' => [['type' => 'A', 'name' => 'www.apex-shop.invalid', 'value' => '203.0.113.10', 'note' => null]],
                'checked_at' => $checked,
            ],
        ]])->save();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function realtime(string $name, int $port, array $attributes = [], ?Server $server = null): Application
    {
        $application = $this->application($name, $port, [
            ...MonovenTenant::stack(
                ['php' => ['8.5.10', 'composer.json', '^8.4']],
                ['name' => 'laravel', 'major' => 13],
                new JsTooling('bun', true, true, false, ssr: true),
                packages: ['horizon' => true, 'reverb' => true, 'inertia' => true],
            ),
            'domain' => $name . '.monoven.io',
            ...$attributes,
        ], $server);

        $this->succeeded($application, 6 * 60, 'v1.0.0');

        return $application;
    }

    private function releaseMovedOn(Application $application): void
    {
        $application->forceFill([
            'toggles' => ['reverb' => true, SmartToggles::INERTIA_SSR => true],
            'ssr_port' => 13790,
            'stack' => [...(array) $application->stack, 'tooling' => [...(array) ((array) $application->stack)['tooling'], 'ssr' => false], 'packages' => ['horizon' => true, 'reverb' => false, 'inertia' => true]],
        ])->save();
    }

    private function ssrDidNotStart(Application $application): void
    {
        $application->forceFill(['toggles' => [SmartToggles::INERTIA_SSR => true], 'ssr_port' => 13791])->save();

        activity()
            ->performedOn($application)
            ->withProperties(['toggle' => SmartToggles::INERTIA_SSR, 'label' => 'Inertia SSR', 'error' => 'The SSR server did not start on port 13791. Pass Number(process.env.INERTIA_SSR_PORT) as the port in your SSR entry, then deploy again.'])
            ->log(SmartToggles::START_FAILED);
    }

    private function heldByAQueuedDeploy(Application $application): void
    {
        $this->succeeded($application, 3 * 24 * 60, 'v1.0.0');
        $this->succeeded($application, 2 * 60, 'v1.1.0');
        $this->queued($application);
    }

    private function queued(Application $application): void
    {
        Deployment::factory()->for($application)->create([
            'branch' => 'main',
            'commit_hash' => null,
            'commit_message' => null,
            'status' => DeploymentStatus::Pending,
            'created_at' => CarbonImmutable::now()->subMinutes(5),
        ]);
    }

    private function cancelFixtures(User $owner): void
    {
        $cancel = $this->server('cancel-01', '198.51.100.72', ServerStatus::Active);

        foreach (array_values(self::PROJECTS) as $index => $code) {
            $this->runningForTwoHours($this->application("cancel-{$code}", 9000 + $index * 10, server: $cancel));
            $this->runningForTwoHours($this->application("streamed-{$code}", 9230 + $index * 10, server: $cancel));
            $this->queued($this->application("queued-{$code}", 9050 + $index * 10));
        }

        $this->runningForTwoHours($this->application('migrating-app', 9100, server: $cancel), ['build: building the release', 'migrate: running migrations against release {release}']);
        $this->runningForTwoHours($this->application('stopping-app', 9120, server: $cancel), [], $owner);
        $this->cancelledBy($this->application('cancelled-app', 9110), $owner);
    }

    /**
     * @param  list<string>  $after
     */
    private function runningForTwoHours(Application $application, array $after = [], ?User $stopping = null): void
    {
        $started = CarbonImmutable::now()->subHours(2);
        $release = $started->format('Ymd-His');
        $markers = ['clone: fetching over https', 'deps: installing dependencies', ...$after];
        $log = ['[' . $started->format('H:i:s') . '] release ' . $release . ' · branch main · triggered by Maya Lindqvist'];

        foreach ($markers as $step => $marker) {
            $log[] = '[' . $started->addSeconds(1 + $step * 20)->format('H:i:s') . '] ' . str_replace('{release}', $release, $marker);
        }

        if ($stopping !== null) {
            $log[] = "cancel: {$stopping->name} asked to stop the deploy";
        }

        Deployment::factory()->for($application)->create([
            'release' => $release,
            'branch' => 'main',
            'commit_hash' => substr(hash('sha1', $application->name), 0, 40),
            'commit_message' => 'Ship ' . $application->name,
            'commit_author' => 'Maya Lindqvist',
            'status' => DeploymentStatus::Running,
            'started_at' => $started,
            'created_at' => $started,
            'stale_after' => CarbonImmutable::now()->addHours(6),
            'cancel_requested_at' => $stopping === null ? null : $started->addMinutes(3),
            'cancelled_by' => $stopping?->id,
            'log' => implode("\n", $log),
        ]);

        $application->forceFill(['status' => ApplicationStatus::Deploying])->save();
    }

    private function cancelledBy(Application $application, User $owner): void
    {
        $this->succeeded($application, 3 * 60, 'v2.0.0');

        $started = CarbonImmutable::now()->subMinutes(10);
        $release = $started->format('Ymd-His');
        $at = fn(int $seconds): string => '[' . $started->addSeconds($seconds)->format('H:i:s') . ']';

        Deployment::factory()->for($application)->create([
            'release' => $release,
            'branch' => 'main',
            'commit_hash' => substr(hash('sha1', $application->name . 'cancelled'), 0, 40),
            'commit_message' => 'Try the new pricing page',
            'commit_author' => 'Maya Lindqvist',
            'status' => DeploymentStatus::Cancelled,
            'started_at' => $started,
            'finished_at' => $started->addSeconds(41),
            'created_at' => $started,
            'cancel_requested_at' => $started->addSeconds(35),
            'cancelled_by' => $owner->id,
            'log' => implode("\n", [
                $at(0) . ' release ' . $release . ' · branch main · triggered by Maya Lindqvist',
                $at(1) . ' clone: fetching over https',
                $at(4) . ' deps: installing dependencies',
                $at(30) . ' build: building the release',
                "cancel: {$owner->name} asked to stop the deploy",
                $at(41) . ' deploy cancelled. the current release is untouched.',
            ]),
        ]);
    }

    private function failedLatest(Application $application): void
    {
        $this->succeeded($application, 2 * 24 * 60, 'v0.9.0');

        $started = CarbonImmutable::now()->subMinutes(50);
        $release = $started->format('Ymd-His');

        Deployment::factory()->for($application)->create([
            'release' => $release,
            'branch' => 'main',
            'commit_hash' => 'c47ab90' . substr(hash('sha1', $application->name), 0, 33),
            'commit_message' => 'Move pricing into its own module',
            'commit_author' => 'Priya Nair',
            'status' => DeploymentStatus::Failed,
            'log' => DemoLog::failed($application, $release, 'main', 'c47ab90', 'Priya Nair', $started),
            'started_at' => $started,
            'finished_at' => $started->addSeconds(108),
            'created_at' => $started,
        ]);
    }

    private function scriptFailedLatest(Application $application): void
    {
        $this->succeeded($application, 2 * 24 * 60, 'v0.9.0');

        $started = CarbonImmutable::now()->subMinutes(30);
        $release = $started->format('Ymd-His');

        Deployment::factory()->for($application)->create([
            'release' => $release,
            'branch' => 'main',
            'commit_hash' => 'd52e81a' . substr(hash('sha1', $application->name), 0, 33),
            'commit_message' => 'Check the types before every deploy',
            'commit_author' => 'Priya Nair',
            'status' => DeploymentStatus::Failed,
            'log' => DemoLog::scriptFailed($application, $release, 'main', 'd52e81a', 'Priya Nair', $started),
            'failure_reason' => 'It stopped with exit code 2. Its output is in the log. Fix it under Deploy script on the app page, then deploy again.',
            'started_at' => $started,
            'finished_at' => $started->addSeconds(14),
            'created_at' => $started,
        ]);
    }

    private function crashedAfterSwap(Application $application): void
    {
        $this->succeeded($application, 3 * 60, 'v2.3.0');

        $started = CarbonImmutable::now()->subMinutes(20);
        $release = $started->format('Ymd-His');
        $clock = fn(int $seconds): string => '[' . $started->addSeconds($seconds)->format('H:i:s') . ']';
        $reason = "Crash loop: coresmith-app-crashy-fpm kept stopping in the minute after going live. releases/{$release} is live but not serving, so roll back to the previous release or fix the error in the log.";

        Deployment::factory()->for($application)->create([
            'release' => $release,
            'branch' => 'main',
            'commit_hash' => 'd41c0de' . substr(hash('sha1', 'crashy'), 0, 33),
            'commit_message' => 'Swap the payment gateway',
            'commit_author' => 'Priya Nair',
            'status' => DeploymentStatus::Failed,
            'failure_reason' => $reason,
            'log' => implode("\n", [
                $clock(0) . " release {$release} · branch main · triggered by push",
                $clock(1) . ' clone: fetching over https',
                $clock(9) . ' deps: installing dependencies',
                $clock(41) . ' build: building the release',
                $clock(55) . ' health: checking the release before it goes live',
                'health: index.php present',
                $clock(56) . " swap: current → releases/{$release}",
                "symlink: current → releases/{$release} (atomic swap)",
                $clock(60) . ' watch: keeping an eye on the processes for 60 seconds',
                'PHP Fatal error:  Uncaught Error: Class "App\\Billing\\Gateway" not found in /var/coresmith/apps/crashy/current/app/Providers/AppServiceProvider.php:31',
                $reason,
                $clock(91) . " deploy failed after the symlink swap. releases/{$release} is live, check its processes.",
            ]),
            'started_at' => $started,
            'finished_at' => $started->addSeconds(91),
            'created_at' => $started,
        ]);

        $application->forceFill(['current_release' => $release, 'status' => ApplicationStatus::Failed])->save();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function rails(string $name, int $port, ?string $env = null, array $attributes = []): Application
    {
        return $this->application($name, $port, [
            'type' => ApplicationType::Ruby,
            'framework' => 'rails',
            'php_version' => null,
            ...MonovenTenant::stack(['ruby' => ['3.4.10', '.ruby-version', '3.4.10']], ['name' => 'rails', 'major' => 8], null, ['sidekiq' => false, 'solid_queue' => true]),
            'env_variables' => $env ?? "RAILS_ENV=production\nSECRET_KEY_BASE=" . bin2hex(random_bytes(16)),
            ...$attributes,
        ]);
    }

    private function python(string $name, int $port): Application
    {
        $attributes = MonovenTenant::stack(['python' => ['3.14.10', '.python-version', '3.14']]);
        $attributes['stack']['language_tooling'] = ['manager' => 'uv', 'server' => 'gunicorn', 'module' => 'tasks.wsgi:application', 'collectstatic' => true, 'migrate' => 'django', 'celery' => 'tasks'];

        return $this->application($name, $port, [
            'type' => ApplicationType::Python,
            'framework' => 'django',
            'php_version' => null,
            ...$attributes,
            'env_variables' => 'SECRET_KEY=' . bin2hex(random_bytes(32)) . "\nALLOWED_HOSTS={$name}.bench.monoven.io",
        ]);
    }

    private function didNotStart(Application $application): void
    {
        $this->succeeded($application, 26 * 60, 'v1.2.0');

        $started = CarbonImmutable::now()->subMinutes(20);
        $gems = "/var/coresmith/apps/{$application->slug}/releases/" . $started->format('Ymd-His') . '/vendor/bundle/ruby/3.4.0/gems';

        $release = $this->wentLiveButDidNotStart($application, $started, '5e1d0a2', 'Add the stock alerts mailer', 'web', [
            "{$gems}/bootsnap-1.18.4/lib/bootsnap/load_path_cache/core_ext/kernel_require.rb:30:in 'Kernel#require': cannot load such file -- debug/prelude (LoadError)",
            "\tfrom {$gems}/railties-8.0.2/lib/rails/initializable.rb:32:in 'Rails::Initializable::Initializer#run'",
        ], 'This Rails app runs with RAILS_ENV=development, but its gems were installed for production only. Set RAILS_ENV=production in its environment variables, then deploy again.');

        $application->forceFill(['current_release' => $release, 'status' => ApplicationStatus::Failed])->save();
    }

    private function rollbackDidNotStart(Application $application): void
    {
        $healthy = $this->succeeded($application, 9 * 60, 'v2.0.0');
        $port = $application->base_port;
        $advice = "Port {$port} is already taken by another process. Find it with ss -tlnp | grep {$port}, stop it, then deploy again.";

        $broken = $this->wentLiveButDidNotStart($application, CarbonImmutable::now()->subHours(5), '9b0c3f1', 'Serve the reports from Puma', 'web', [
            "Address already in use - bind(2) for \"127.0.0.1\" port {$port} (Errno::EADDRINUSE)",
        ], $advice);

        $this->logAt($application, 'rollback_processes_failed', [
            'from' => $broken,
            'to' => $healthy,
            'error' => (new ProcessDidNotStart("coresmith-app-{$application->slug}-web", 'activating', '', $advice))->getMessage(),
        ], CarbonImmutable::now()->subHours(4));

        $application->forceFill(['current_release' => $healthy, 'status' => ApplicationStatus::Failed])->save();
    }

    private function rollbackLeftAWorkerStopped(Application $application): void
    {
        $older = $this->succeeded($application, 7 * 60, 'v1.0.0');
        $newer = $this->succeeded($application, 4 * 60, 'v1.1.0');

        $this->logAt($application, 'rollback_worker_failed', [
            'from' => $newer,
            'to' => $older,
            'worker' => 'Sidekiq',
            'error' => (new ProcessDidNotStart("coresmith-app-{$application->slug}-sidekiq", 'activating', '', 'The process log says why. Fix it and deploy again, or roll back to the previous release.'))->getMessage(),
        ], CarbonImmutable::now()->subHours(3));

        $application->forceFill(['current_release' => $older])->save();
    }

    private function workerDidNotStartAfterGoingLive(Application $application): void
    {
        $this->succeeded($application, 30 * 60, 'v3.0.0');

        $release = $this->wentLiveButDidNotStart($application, CarbonImmutable::now()->subMinutes(45), 'c0ffee1', 'Add the nightly export', 'sidekiq', [
            'bundler: command not found: sidekiq',
            'Install missing gem executables with `bundle install`',
        ], 'The process log says why. Fix it and deploy again, or roll back to the previous release.');

        $application->forceFill(['current_release' => $release])->save();
    }

    /**
     * @param  list<string>  $output
     */
    private function wentLiveButDidNotStart(Application $application, CarbonImmutable $started, string $sha, string $message, string $process, array $output, string $advice): string
    {
        $release = $started->format('Ymd-His');
        $clock = fn(int $seconds): string => '[' . $started->addSeconds($seconds)->format('H:i:s') . ']';
        $unit = 'coresmith-app-' . $application->slug . '-' . $process;
        $units = ['coresmith-app-' . $application->slug . '-web', ...array_map(fn(array $worker): string => 'coresmith-app-' . $application->slug . '-' . $worker['name'], (array) $application->processes)];
        $reason = (new ProcessDidNotStart($unit, 'activating', '', $advice))->getMessage();

        Deployment::factory()->for($application)->create([
            'release' => $release,
            'branch' => 'main',
            'commit_hash' => $sha . substr(hash('sha1', $application->name . $sha), 0, 33),
            'commit_message' => $message,
            'commit_author' => 'Priya Nair',
            'status' => DeploymentStatus::Failed,
            'failure_reason' => $reason,
            'start_failed' => true,
            'failed_worker' => app(SmartToggles::class)->failedWorker($application, $unit),
            'log' => implode("\n", [
                $clock(0) . " release {$release} · branch main · triggered by push",
                $clock(1) . ' clone: fetching over https',
                "commit {$sha} by Priya Nair",
                $clock(9) . ' deps: installing dependencies',
                '$ bundle install',
                'Bundle complete! 23 Gemfile dependencies, 91 gems now installed.',
                $clock(38) . ' build: building the release',
                '$ RAILS_ENV=production bundle exec rails assets:precompile',
                $clock(51) . " migrate: running migrations against release {$release}",
                '$ RAILS_ENV=production bundle exec rails db:migrate',
                $clock(54) . ' health: checking the release before it goes live',
                'health: Gemfile present',
                $clock(55) . " swap: current → releases/{$release}",
                "symlink: current → releases/{$release} (atomic swap)",
                $clock(55) . ' watch: starting ' . implode(', ', $units),
                "{$unit}.service: Main process exited, code=exited, status=1/FAILURE",
                ...$output,
                $reason,
                $clock(61) . " deploy failed after the symlink swap. releases/{$release} is live, check its processes.",
            ]),
            'started_at' => $started,
            'finished_at' => $started->addSeconds(61),
            'created_at' => $started,
        ]);

        return $release;
    }

    private function workerDidNotStart(Application $application): void
    {
        $this->succeeded($application, 3 * 24 * 60, 'v0.4.0');

        $journal = "coresmith-app-{$application->slug}-jobs.service: Main process exited, code=exited, status=127/n/a\nbin/jobs: No such file or directory";
        $failure = new ProcessDidNotStart("coresmith-app-{$application->slug}-jobs", 'activating', $journal, '');
        $error = $failure->describe(app(ProcessStartAdvice::class)->forSwitch($application, $journal));

        $this->logAt($application, 'toggle_changed', ['toggle' => 'solid_queue', 'label' => 'Solid Queue', 'on' => true], CarbonImmutable::now()->subMinutes(35));
        $this->logAt($application, 'toggle_start_failed', ['toggle' => 'solid_queue', 'label' => 'Solid Queue', 'error' => $error, 'log' => $journal], CarbonImmutable::now()->subMinutes(34));
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function logAt(Application $application, string $description, array $properties, CarbonImmutable $at): void
    {
        $activity = activity()->performedOn($application)->withProperties($properties)->log($description);

        if ($activity instanceof Activity) {
            $activity->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
        }
    }

    private function failedClone(Application $application): void
    {
        $this->succeeded($application, 26 * 60, 'v1.0.0');

        $started = CarbonImmutable::now()->subMinutes(35);
        $reason = "Branch release/2.0 is not in the repository. Check the branch name in the app's settings, then deploy again.";

        Deployment::factory()->for($application)->create([
            'release' => $started->format('Ymd-His'),
            'branch' => 'release/2.0',
            'status' => DeploymentStatus::Failed,
            'failure_reason' => $reason,
            'log' => implode("\n", [
                '[' . $started->format('H:i:s') . '] release ' . $started->format('Ymd-His') . ' · branch release/2.0 · triggered by push',
                '[' . $started->addSecond()->format('H:i:s') . '] clone: fetching over https',
                'fatal: not a valid object name: release/2.0',
                $reason,
                '[' . $started->addSeconds(4)->format('H:i:s') . '] deploy failed. the current release is untouched.',
            ]),
            'started_at' => $started,
            'finished_at' => $started->addSeconds(4),
            'created_at' => $started,
        ]);
    }

    private function failedStorageCopy(Application $application): void
    {
        $this->succeeded($application, 3 * 60, 'v1.4.0');

        $started = CarbonImmutable::now()->subMinutes(25);
        $release = $started->format('Ymd-His');
        $sha = substr(hash('sha1', $application->name . 'uploads'), 0, 7);

        Deployment::factory()->for($application)->create([
            'release' => $release,
            'branch' => 'main',
            'commit_hash' => $sha . substr(hash('sha1', $sha), 0, 33),
            'commit_message' => 'Keep uploads in Active Storage',
            'commit_author' => 'Priya Nair',
            'status' => DeploymentStatus::Failed,
            'failed_step' => DeploymentPhases::STORAGE,
            'log' => implode("\n", [
                '[' . $started->format('H:i:s') . "] release {$release} · branch main · triggered by push",
                '[' . $started->addSecond()->format('H:i:s') . '] clone: fetching over https',
                "commit {$sha} by Priya Nair",
                'Error: file is not a database',
                "Could not copy /var/coresmith/apps/{$application->slug}/current/storage/production.sqlite3.",
                "Could not copy the live release's storage into shared/storage, so nothing was changed. Fix the error above, then deploy again.",
                '[' . $started->addSeconds(6)->format('H:i:s') . '] deploy failed. the current release is untouched.',
            ]),
            'started_at' => $started,
            'finished_at' => $started->addSeconds(6),
            'created_at' => $started,
        ]);
    }

    private function encoreStorage(): void
    {
        foreach (['chr', 'ffx', 'wbk'] as $index => $browser) {
            $name = "storage-{$browser}";
            $tooling = ['mains' => ['.' => $name], 'web' => '.', 'vendored' => false, 'templ' => null, 'listen' => [], 'flag' => null, 'grpc' => false, 'goose' => null, 'encore' => ['service' => $name, 'buckets' => ['avatars', 'exports']]];
            $stack = new Stack(['go' => new ResolvedRuntime('go', '1.27.4', 'go.mod', '>=1.27.4', true)], languageTooling: $tooling);
            $application = $this->application($name, 8750 + $index * 10, ['type' => ApplicationType::Go, 'framework' => 'encore', ...$stack->applicationAttributes(), 'env_variables' => null]);
            $this->succeeded($application, 4 * 60, 'v1.0.0');
        }
    }

    private function succeeded(Application $application, int $minutesAgo, string $tag): string
    {
        $finished = CarbonImmutable::now()->subMinutes($minutesAgo);
        $started = $finished->subSeconds(96);
        $release = $started->format('Ymd-His');
        $sha = substr(hash('sha1', $application->name . $tag), 0, 7);

        Deployment::factory()->for($application)->create([
            'release' => $release,
            'branch' => 'main',
            'commit_hash' => $sha . substr(hash('sha1', $sha), 0, 33),
            'commit_message' => 'Ship ' . $tag,
            'commit_author' => 'Maya Lindqvist',
            'tag' => $tag,
            'tag_signed' => true,
            'status' => DeploymentStatus::Succeeded,
            'log' => DemoLog::succeeded($application, $release, 'main', $sha, 'Maya Lindqvist', $tag, $started, 96),
            'started_at' => $started,
            'finished_at' => $finished,
            'created_at' => $started,
        ]);

        $application->forceFill(['current_release' => $release])->save();

        return $release;
    }
}
