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
        Schema::create('database_replicas', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('server_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignUlid('replica_server_id')->index()->constrained('servers')->cascadeOnDelete();
            $table->string('type', 20);
            $table->string('state', 12);
            $table->text('password')->nullable();
            $table->unsignedSmallInteger('major')->nullable();
            $table->string('error', 500)->nullable();
            $table->unsignedBigInteger('bytes')->nullable();
            $table->unsignedBigInteger('copied')->nullable();
            $table->unsignedBigInteger('behind')->nullable();
            $table->timestamp('current_until')->nullable();
            $table->timestamp('copied_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('trouble_since')->nullable();
            $table->timestamp('told_at')->nullable();
            $table->json('switch')->nullable();
            $table->timestamp('switched_at')->nullable();
            $table->timestamps();
            $table->unique(['type', 'server_id']);
            $table->unique(['type', 'replica_server_id']);
        });

        Schema::table('applications', function (Blueprint $table): void {
            $table->timestamp('settings_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn('settings_at');
        });

        Schema::dropIfExists('database_replicas');
    }
};
