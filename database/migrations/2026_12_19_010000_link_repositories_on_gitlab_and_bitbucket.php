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
        Schema::table('applications', function (Blueprint $table): void {
            $table->string('repository_key_id')->nullable();
            $table->string('repository_link_error', 500)->nullable();
        });

        Schema::table('webhook_endpoints', function (Blueprint $table): void {
            $table->string('hook_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('webhook_endpoints', function (Blueprint $table): void {
            $table->dropColumn('hook_id');
        });

        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn(['repository_key_id', 'repository_link_error']);
        });
    }
};
