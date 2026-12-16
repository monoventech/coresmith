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
            $table->unsignedInteger('connections')->nullable();
            $table->string('last_check', 10)->nullable();
            $table->unsignedTinyInteger('bad_checks')->default(0);
            $table->string('trouble', 10)->nullable();
            $table->timestamp('trouble_since')->nullable();
            $table->string('start_error', 500)->nullable();
            $table->boolean('restarts_itself')->default(false);
            $table->boolean('isolated')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('database_engines', function (Blueprint $table): void {
            $table->dropColumn(['connections', 'last_check', 'bad_checks', 'trouble', 'trouble_since', 'start_error', 'restarts_itself', 'isolated']);
        });
    }
};
