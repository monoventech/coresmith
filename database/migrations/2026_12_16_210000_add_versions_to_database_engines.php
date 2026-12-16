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
        Schema::table('database_engines', function (Blueprint $table): void {
            $table->string('version', 20)->nullable();
            $table->json('upgrade')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('database_engines', function (Blueprint $table): void {
            $table->dropColumn(['version', 'upgrade']);
        });
    }
};
