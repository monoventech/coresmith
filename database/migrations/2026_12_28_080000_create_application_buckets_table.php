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
        Schema::create('application_buckets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('application_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('endpoint')->nullable();
            $table->string('region', 32);
            $table->string('bucket', 63);
            $table->string('prefix', 200)->nullable();
            $table->text('access_key_id');
            $table->text('secret_access_key');
            $table->string('public_base_url')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_buckets');
    }
};
