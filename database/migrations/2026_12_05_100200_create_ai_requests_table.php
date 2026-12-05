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
        Schema::create('ai_requests', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('team_id')->constrained();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('task');
            $table->string('subject_type');
            $table->ulid('subject_id');
            $table->json('input')->nullable();
            $table->string('input_hash', 64);
            $table->string('status');
            $table->json('answer')->nullable();
            $table->json('attempts')->nullable();
            $table->string('model_label')->nullable();
            $table->string('rating', 8)->nullable();
            $table->string('error')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'created_at']);
            $table->index(['subject_type', 'subject_id', 'task', 'created_at']);
            $table->index(['input_hash', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_requests');
    }
};
