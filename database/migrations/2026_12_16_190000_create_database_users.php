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
        Schema::create('database_users', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('database_id')->constrained('databases')->cascadeOnDelete();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 32);
            $table->string('access', 10);
            $table->text('password');
            $table->timestamps();
            $table->unique(['database_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('database_users');
    }
};
