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
        Schema::create('database_engines', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('server_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->unsignedInteger('memory_mb')->nullable();
            $table->unsignedInteger('max_connections')->nullable();
            $table->boolean('suggested')->default(true);
            $table->json('wanted')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();
            $table->unique(['server_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('database_engines');
    }
};
