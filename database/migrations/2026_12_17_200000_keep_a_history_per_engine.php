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
        Schema::table('database_histories', function (Blueprint $table) {
            $table->string('type', 16)->default('postgresql')->after('server_id');
        });

        Schema::table('database_histories', function (Blueprint $table) {
            $table->unique(['server_id', 'type']);
        });

        Schema::table('database_histories', function (Blueprint $table) {
            $table->dropUnique(['server_id']);
        });

        Schema::table('database_history_copies', function (Blueprint $table) {
            $table->unsignedBigInteger('log_bytes')->default(0)->after('data_bytes');
        });
    }

    public function down(): void
    {
        Schema::table('database_history_copies', function (Blueprint $table) {
            $table->dropColumn('log_bytes');
        });

        Schema::table('database_histories', function (Blueprint $table) {
            $table->unique('server_id');
        });

        Schema::table('database_histories', function (Blueprint $table) {
            $table->dropUnique(['server_id', 'type']);
        });

        Schema::table('database_histories', function (Blueprint $table) {
            $table->dropColumn('type');
        });
    }
};
