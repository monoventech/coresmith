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
        Schema::table('application_database', function (Blueprint $table) {
            $table->ulid('switching_to')->nullable();
            $table->timestamp('switching_at')->nullable();
            $table->string('switch_error', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('application_database', function (Blueprint $table) {
            $table->dropColumn(['switching_to', 'switching_at', 'switch_error']);
        });
    }
};
