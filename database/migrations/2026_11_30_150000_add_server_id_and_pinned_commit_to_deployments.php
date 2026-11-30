<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deployments', function (Blueprint $table) {
            $table->ulid('server_id')->nullable();
            $table->string('pinned_commit', 40)->nullable();
            $table->index('server_id');
            $table->foreign('server_id')->references('id')->on('servers')->nullOnDelete();
        });

        DB::table('deployments')->update([
            'server_id' => DB::raw('(SELECT applications.server_id FROM applications WHERE applications.id = deployments.application_id)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('deployments', function (Blueprint $table) {
            $table->dropForeign(['server_id']);
            $table->dropIndex(['server_id']);
            $table->dropColumn(['server_id', 'pinned_commit']);
        });
    }
};
