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
        Schema::create('runtime_releases', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('runtime', 16);
            $table->string('version', 32);
            $table->string('line', 16);
            $table->string('build', 16)->nullable();
            $table->timestamps();

            $table->unique(['runtime', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('runtime_releases');
    }
};
