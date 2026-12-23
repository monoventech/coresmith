<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Jobs\ListDatabaseBackups;
use App\Models\ManagedDatabase;
use App\Services\Panel\Formats;
use App\Services\Panel\Paging;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

final readonly class BackupRows
{
    public const PER_PAGE = 10;

    public function __construct(private DatabaseBackups $backups) {}

    /**
     * @return array{rows: list<array{stamp: string, when: string, size: string, on_server: bool, in_s3: bool, note: string|null}>, pages: array<string, mixed>, server_error: string|null, s3_error: string|null}|null
     */
    public function listed(Request $request, ManagedDatabase $database): ?array
    {
        if (!$database->takesBackups()) {
            return null;
        }

        $listing = $this->backups->cached($database);

        if ($listing === null) {
            ListDatabaseBackups::dispatch($database);

            return null;
        }

        return $this->present($request, $database, $listing);
    }

    /**
     * @return array{rows: list<array{stamp: string, when: string, size: string, on_server: bool, in_s3: bool, note: string|null}>, pages: array<string, mixed>, server_error: string|null, s3_error: string|null}
     */
    private function present(Request $request, ManagedDatabase $database, BackupListing $listing): array
    {
        $restore = (array) $database->restore;
        $import = is_string($restore['import'] ?? null) ? $restore['import'] : null;
        $rows = array_map(fn(Backup $backup): array => [
            'stamp' => $backup->stamp,
            'when' => $backup->at->format('M j, H:i'),
            'size' => Formats::bytes($backup->size),
            'on_server' => $backup->onServer(),
            'in_s3' => $backup->inS3(),
            'note' => match ($backup->stamp) {
                $restore['safety'] ?? null => $import === null ? 'before the restore' : 'before the import',
                $import === null ? null : ($restore['stamp'] ?? null) => "data from {$import}",
                default => null,
            },
        ], $listing->backups);
        $last = max(1, (int) ceil(count($rows) / self::PER_PAGE));
        $current = min(Paging::page($request->query('backups_page')), $last);
        $page = new LengthAwarePaginator(array_slice($rows, ($current - 1) * self::PER_PAGE, self::PER_PAGE), count($rows), self::PER_PAGE, $current, ['path' => $request->url(), 'pageName' => 'backups_page']);

        return [
            'rows' => array_values($page->items()),
            'pages' => Paging::present($page->withQueryString()),
            'server_error' => $listing->serverError,
            's3_error' => $listing->s3Error,
        ];
    }
}
