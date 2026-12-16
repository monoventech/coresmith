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
        Schema::create('database_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('database_id')->constrained()->cascadeOnDelete();
            $table->timestamp('at');
            $table->unsignedBigInteger('bytes')->nullable();
            $table->unsignedInteger('connections')->nullable();
            $table->unsignedBigInteger('keys')->nullable();
            $table->double('per_second')->nullable();
            $table->unsignedBigInteger('hits')->nullable();
            $table->unsignedBigInteger('misses')->nullable();
            $table->index(['database_id', 'at']);
            $table->index('at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('database_readings');
    }
};
