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
        Schema::create('database_histories', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('server_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('state', 16);
            $table->string('line', 26)->nullable();
            $table->string('bucket', 64)->nullable();
            $table->string('folder', 500)->nullable();
            $table->unsignedInteger('segment_bytes')->nullable();
            $table->unsignedSmallInteger('major')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('trouble_since')->nullable();
            $table->timestamp('told_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('cleared_at')->nullable();
            $table->timestamps();
        });

        Schema::create('database_history_copies', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('database_history_id')->constrained()->cascadeOnDelete();
            $table->string('line', 26);
            $table->string('bucket', 64);
            $table->string('folder', 500);
            $table->string('state', 16);
            $table->string('starts_at', 24)->nullable();
            $table->unsignedSmallInteger('major')->nullable();
            $table->json('sizes')->nullable();
            $table->unsignedBigInteger('bytes')->default(0);
            $table->unsignedBigInteger('data_bytes')->default(0);
            $table->timestamp('taken_at')->nullable();
            $table->timestamp('covers_until')->nullable();
            $table->timestamps();
            $table->index(['database_history_id', 'line', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('database_history_copies');
        Schema::dropIfExists('database_histories');
    }
};
