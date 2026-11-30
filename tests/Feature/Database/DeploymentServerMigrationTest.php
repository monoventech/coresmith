<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function deploymentServerMigration(): object
{
    return require base_path('database/migrations/2026_11_30_150000_add_server_id_and_pinned_commit_to_deployments.php');
}

afterEach(function () {
    if (DB::connection() instanceof MySqlConnection) {
        $this->artisan('migrate:fresh');
    }
});

test('the migration gives every existing deploy the server its app is on, and comes off again', function () {
    $server = Server::factory()->create();
    $deployment = Deployment::factory()->for(Application::factory()->for($server->team)->for($server))->create();

    deploymentServerMigration()->down();

    expect(Schema::hasColumns('deployments', ['server_id', 'pinned_commit']))->toBeFalse();

    deploymentServerMigration()->up();

    expect(DB::table('deployments')->where('id', $deployment->id)->value('server_id'))->toBe($server->id)
        ->and(Schema::hasColumn('deployments', 'pinned_commit'))->toBeTrue()
        ->and(collect(Schema::getForeignKeys('deployments'))->pluck('columns')->all())->toContain(['server_id']);
});
