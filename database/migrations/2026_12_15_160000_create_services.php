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
        Schema::create('services', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('team_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('server_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 60);
            $table->string('slug', 18);
            $table->string('system_user', 32);
            $table->string('marker', 26);
            $table->string('kind', 16);
            $table->text('command');
            $table->string('folder')->nullable();
            $table->longText('variables')->nullable();
            $table->unsignedInteger('memory_mb');
            $table->boolean('local_network')->default(false);
            $table->string('status', 16)->default('installing');
            $table->string('step', 16)->nullable();
            $table->string('error', 500)->nullable();
            $table->boolean('wanted')->default(false);
            $table->boolean('awaits_sign_in')->default(false);
            $table->string('active_state', 20)->nullable();
            $table->string('sub_state', 20)->nullable();
            $table->unsignedInteger('restarts')->default(0);
            $table->json('restart_times')->nullable();
            $table->unsignedBigInteger('memory_bytes')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('trouble_since')->nullable();
            $table->timestamp('alerted_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['server_id', 'slug']);
        });

        Schema::table('terminal_sessions', function (Blueprint $table) {
            $table->foreignUlid('service_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('sign_in')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('terminal_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('service_id');
            $table->dropColumn('sign_in');
        });

        Schema::dropIfExists('services');
    }
};
