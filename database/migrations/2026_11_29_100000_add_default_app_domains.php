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
        Schema::table('teams', function (Blueprint $table): void {
            $table->string('app_domain', 253)->nullable();
        });

        Schema::table('applications', function (Blueprint $table): void {
            $table->string('default_domain', 253)->nullable()->unique();
            $table->boolean('default_domain_off')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropUnique(['default_domain']);
            $table->dropColumn(['default_domain', 'default_domain_off']);
        });

        Schema::table('teams', function (Blueprint $table): void {
            $table->dropColumn('app_domain');
        });
    }
};
