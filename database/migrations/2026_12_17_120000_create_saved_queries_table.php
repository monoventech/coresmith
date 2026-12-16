<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_queries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('database_id')->constrained('databases')->cascadeOnDelete();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $name = $table->string('name', 80);
            in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && $name->collation('utf8mb4_bin');
            $table->mediumText('sql');
            $table->timestamps();
            $table->unique(['database_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_queries');
    }
};
