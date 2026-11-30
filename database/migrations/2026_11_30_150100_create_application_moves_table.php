<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('application_moves', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('application_id');
            $table->ulid('team_id');
            $table->ulid('from_server_id')->nullable();
            $table->ulid('to_server_id')->nullable();
            $table->ulid('user_id')->nullable();
            $table->ulid('deployment_id')->nullable();
            $table->string('state', 16);
            $table->json('snapshot');
            $table->json('notes')->nullable();
            $table->text('failure')->nullable();
            $table->timestamp('cut_over_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['state', 'application_id']);
            $table->index(['state', 'from_server_id']);
            $table->foreign('application_id')->references('id')->on('applications')->cascadeOnDelete();
            $table->foreign('team_id')->references('id')->on('teams')->cascadeOnDelete();
            $table->foreign('from_server_id')->references('id')->on('servers')->nullOnDelete();
            $table->foreign('to_server_id')->references('id')->on('servers')->nullOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('deployment_id')->references('id')->on('deployments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_moves');
    }
};
