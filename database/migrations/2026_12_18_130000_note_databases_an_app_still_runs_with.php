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
        Schema::table('application_database', fn(Blueprint $table) => $table->timestamp('left_at')->nullable());
        Schema::table('server_links', fn(Blueprint $table) => $table->json('ports')->nullable());
    }

    public function down(): void
    {
        Schema::table('application_database', fn(Blueprint $table) => $table->dropColumn('left_at'));
        Schema::table('server_links', fn(Blueprint $table) => $table->dropColumn('ports'));
    }
};
