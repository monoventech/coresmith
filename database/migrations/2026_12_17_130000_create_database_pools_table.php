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
        Schema::create('database_pools', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('database_id')->unique()->constrained('databases')->cascadeOnDelete();
            $table->string('mode', 12);
            $table->unsignedSmallInteger('size');
            $table->string('state', 12);
            $table->boolean('changing')->default(false);
            $table->string('error', 500)->nullable();
            $table->timestamp('switched_at')->nullable();
            $table->timestamp('down_since')->nullable();
            $table->boolean('told')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('database_pools');
    }
};
