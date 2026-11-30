<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DeploymentStatus;
use App\Enums\TeamRole;
use App\Exceptions\DeploymentAborted;
use App\Jobs\CheckDomainReach;
use App\Jobs\DeployApplication;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\User;
use App\Services\Deployment\DeploymentCommands;
use App\Services\Runtime\AsdfManager;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSSHTransport;

beforeEach(fn() => Bus::fake([CheckDomainReach::class]));

const PINNED_COMMIT = '3f2a9c1d8e7b6a5f4e3d2c1b0a9f8e7d6c5b4a39';

function pinnedCommitApp(): Application
{
    $server = Server::factory()->create();

    return Application::factory()->for($server->team)->for($server)->create([
        'slug' => 'pinned-shop',
        'domain' => 'shop.example.com',
        'type' => ApplicationType::Php,
        'framework' => 'laravel',
        'php_version' => '8.4.5',
        'repository_url' => 'https://github.com/monoven/example.git',
        'repository_branch' => 'main',
        'run_migrations' => false,
        'base_port' => 8000,
    ]);
}

function pinnedCommitRun(Deployment $deployment, FakeSSHTransport $transport): void
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        (new DeployApplication($deployment, '20261130-170000'))->handle(app(SSHConnectionManager::class), new DeploymentCommands(new AsdfManager));
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }
}

function pinnedCommitRan(FakeSSHTransport $transport, string $needle): bool
{
    return array_filter($transport->commands(), fn(string $command): bool => str_contains($command, $needle)) !== [];
}

function pinnedCommitArchive(FakeSSHTransport $transport): string
{
    return (string) collect($transport->commands())->first(fn(string $command): bool => str_contains($command, ' archive '));
}

test('a pinned deploy builds the pinned commit instead of the branch head, and records it', function () {
    $deployment = Deployment::factory()->for(pinnedCommitApp())->create(['pinned_commit' => PINNED_COMMIT]);
    $transport = (new FakeSSHTransport)->respondTo('df /', "40\n", 0)->respondTo('%an%n%s', PINNED_COMMIT . "\nAda\nShip it\n", 0);

    pinnedCommitRun($deployment, $transport);

    expect(pinnedCommitArchive($transport))->toContain('archive ' . PINNED_COMMIT . ' |')->not->toContain('main')
        ->and($deployment->fresh()->commit_hash)->toBe(PINNED_COMMIT)
        ->and($deployment->fresh()->log)->toContain('commit: deploying 3f2a9c1, the commit this deploy was asked for')
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded);
});

test('a deploy with no pin builds the branch head as before', function () {
    $deployment = Deployment::factory()->for(pinnedCommitApp())->create();
    $transport = (new FakeSSHTransport)->respondTo('df /', "40\n", 0);

    pinnedCommitRun($deployment, $transport);

    expect(pinnedCommitArchive($transport))->toContain('main')->not->toContain(PINNED_COMMIT)
        ->and(pinnedCommitRan($transport, 'cat-file -e'))->toBeFalse();
});

test('a pinned commit the repository no longer has fails the deploy and says what to do', function () {
    $deployment = Deployment::factory()->for(pinnedCommitApp())->create(['pinned_commit' => PINNED_COMMIT]);
    $transport = (new FakeSSHTransport)->respondTo('df /', "40\n", 0)->respondTo('cat-file -e ' . PINNED_COMMIT, 'fatal: Not a valid object name', 128);

    expect(fn() => pinnedCommitRun($deployment, $transport))->toThrow(DeploymentAborted::class);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_reason)->toBe("Commit 3f2a9c1 is no longer in the repository, so Coresmith can't deploy it here. Deploy the latest commit instead.")
        ->and(pinnedCommitArchive($transport))->toBe('');
});

test('Deploy this commit pins one of the app\'s releases, and refuses any other commit', function () {
    Queue::fake();
    $application = pinnedCommitApp();
    $owner = User::factory()->create();
    $application->team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Succeeded, 'commit_hash' => PINNED_COMMIT, 'release' => '20261129-090000']);
    $deploy = route('servers.applications.deploy', [$application->server, $application]);

    $this->actingAs($owner)->post($deploy, ['commit' => PINNED_COMMIT])
        ->assertSessionHas('success', 'Deploying ' . $application->name . ' at commit 3f2a9c1. The current release keeps serving until the new one goes live.');

    expect(Deployment::query()->latest('number')->first()->pinned_commit)->toBe(PINNED_COMMIT);

    $this->actingAs($owner)->post($deploy, ['commit' => str_repeat('a', 40)])
        ->assertSessionHasErrors(['commit' => "That commit isn't one of {$application->name}'s releases."]);

    Queue::assertPushed(DeployApplication::class, 1);
});
