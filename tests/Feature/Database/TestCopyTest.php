<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\Plan;
use App\Enums\PlanFeature;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Services\Billing\PlanChangeGuard;
use Tests\Support\CloudBilling;

function testCopySource(Server $server, string $name = 'shop', DatabaseType $type = DatabaseType::Postgresql): ManagedDatabase
{
    return ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => $type, 'name' => $name, 'db_user' => $name, 'db_password' => 'S0urcePassw0rd', 'port' => $type === DatabaseType::Mysql ? 3306 : 5432, 'status' => ManagedDatabase::READY, 'is_external' => false]);
}

function testCopyOf(ManagedDatabase $source, string $name = 'shop_test', array $hides = []): ManagedDatabase
{
    return ManagedDatabase::factory()->for($source->server)->for($source->team)->create(['type' => $source->type, 'name' => $name, 'db_user' => $name, 'db_password' => 'C0pyPassw0rd', 'port' => $source->port, 'status' => ManagedDatabase::READY, 'is_external' => false, 'branch' => ['of' => (string) $source->id, 'of_name' => $source->name, 'from' => 'newest', 'hides' => $hides, 'made_at' => now()->toIso8601String(), 'refreshed_at' => null]]);
}

test('test copies come with Pro and Business, and a team that leaves them keeps its copies as they are', function () {
    CloudBilling::enable();
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    $source = testCopySource(Server::factory()->for($team)->active()->create());
    $note = "Your test copies stay as they are, and you can't refresh them or make another.";

    expect(Plan::Pro->includes(PlanFeature::TestCopies))->toBeTrue()->and(Plan::Business->includes(PlanFeature::TestCopies))->toBeTrue()->and(Plan::Starter->includes(PlanFeature::TestCopies))->toBeFalse()
        ->and(PlanFeature::TestCopies->note())->toBe('Test copies are part of Pro and Business.')
        ->and(app(PlanChangeGuard::class)->notes($team, Plan::Starter))->not->toContain($note);

    testCopyOf($source);
    expect(app(PlanChangeGuard::class)->notes($team, Plan::Starter))->toContain($note)
        ->and(app(PlanChangeGuard::class)->notes($team, Plan::Business))->not->toContain($note);
});

test('a test copy knows its source, and a source lists only its own copies', function () {
    $server = Server::factory()->active()->create();
    $source = testCopySource($server);
    $other = testCopySource($server, 'blog');
    $copy = testCopyOf($source);
    testCopyOf($other, 'blog_test');

    expect($copy->isTestCopy())->toBeTrue()->and($source->isTestCopy())->toBeFalse()
        ->and($copy->testCopySource()?->is($source))->toBeTrue()
        ->and($source->testCopies()->pluck('name')->all())->toBe(['shop_test']);

    $source->delete();
    expect($copy->fresh()->testCopySource())->toBeNull()->and($copy->fresh()->isTestCopy())->toBeTrue();
});
