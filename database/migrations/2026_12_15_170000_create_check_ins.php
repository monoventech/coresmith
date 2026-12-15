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
        Schema::create('check_ins', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('team_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 60);
            $table->text('token');
            $table->string('token_hash', 64)->unique();
            $table->unsignedInteger('quiet_after_minutes');
            $table->boolean('only_creator')->default(false);
            $table->boolean('paused')->default(false);
            $table->timestamp('last_at')->nullable();
            $table->timestamp('quiet_since')->nullable();
            $table->timestamps();
            $table->index(['paused', 'last_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('check_ins');
    }
};
