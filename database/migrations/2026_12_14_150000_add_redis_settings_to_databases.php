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
        Schema::table('databases', function (Blueprint $table): void {
            $table->string('redis_role', 16)->nullable();
            $table->unsignedInteger('max_memory_mb')->nullable();
            $table->timestamp('redis_written_at')->nullable();
            $table->string('redis_error', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('databases', function (Blueprint $table): void {
            $table->dropColumn(['redis_role', 'max_memory_mb', 'redis_written_at', 'redis_error']);
        });
    }
};
