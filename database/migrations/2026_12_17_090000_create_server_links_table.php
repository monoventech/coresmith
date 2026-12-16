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
        Schema::table('servers', function (Blueprint $table) {
            $table->string('link_address', 15)->nullable();
            $table->string('link_key', 64)->nullable();
            $table->unique(['team_id', 'link_address']);
        });

        Schema::create('server_links', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('database_server_id')->constrained('servers')->cascadeOnDelete();
            $table->foreignUlid('app_server_id')->constrained('servers')->cascadeOnDelete();
            $table->string('state', 16)->default('linking');
            $table->text('error')->nullable();
            $table->timestamp('linked_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
            $table->unique(['database_server_id', 'app_server_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_links');

        Schema::table('servers', function (Blueprint $table) {
            $table->dropUnique(['team_id', 'link_address']);
            $table->dropColumn(['link_address', 'link_key']);
        });
    }
};
