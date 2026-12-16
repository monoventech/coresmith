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
        Schema::table('databases', function (Blueprint $table): void {
            $table->ulid('application_id')->nullable()->unique();
            $table->json('files')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('databases', function (Blueprint $table): void {
            $table->dropUnique(['application_id']);
        });

        Schema::table('databases', function (Blueprint $table): void {
            $table->dropColumn(['application_id', 'files']);
        });
    }
};
