<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Models\SourceProvider;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('source_providers', function (Blueprint $table): void {
            $table->foreignUlid('connected_by')->nullable()->constrained('users')->nullOnDelete();
        });

        $this->backfill();
    }

    public function backfill(): void
    {
        $connections = DB::table('source_providers')
            ->whereIn('type', ['gitlab', 'bitbucket'])
            ->whereNull('user_id')
            ->whereNull('connected_by')
            ->whereNull('deleted_at')
            ->get(['id', 'team_id']);

        foreach ($connections as $connection) {
            $by = DB::table('activity_log')
                ->where('description', 'source_provider_connected')
                ->where('subject_type', (new SourceProvider)->getMorphClass())
                ->where('subject_id', $connection->id)
                ->where('causer_type', (new User)->getMorphClass())
                ->orderByDesc('id')
                ->value('causer_id');

            if ($by === null) {
                continue;
            }

            $member = DB::table('team_user')->where('team_id', $connection->team_id)->where('user_id', $by)->exists();

            DB::table('source_providers')->where('id', $connection->id)->update($member
                ? ['connected_by' => $by]
                : ['access_token' => null, 'refresh_token' => null, 'token_expires_at' => null, 'deleted_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::table('source_providers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('connected_by');
        });
    }
};
