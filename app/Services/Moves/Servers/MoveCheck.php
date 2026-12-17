<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Moves\Servers;

use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\SqliteDatabase;
use App\Services\Database\ExpectedDatabases;
use App\Services\Deployment\ReleasePaths;
use App\Services\Deployment\SharedStorage;
use App\Services\SSH\SSHConnectionManager;
use Throwable;

final readonly class MoveCheck
{
    public const SECONDS = 15;

    private const IGNORED = ['.gitignore', '.gitkeep', SharedStorage::COPIED];

    public function __construct(private SSHConnectionManager $connections, private ExpectedDatabases $expected) {}

    public function read(Application $application): MoveCheckResult
    {
        $services = array_values(array_unique(array_map(fn(array $expected): string => $expected['type']->value, $this->expected->onServer($application))));
        $databases = $application->databases()->where('server_id', $application->server_id)->orderBy('name')->get()->map(fn(ManagedDatabase $database): array => [
            'id' => (string) $database->getKey(),
            'name' => (string) $database->name,
            'type' => (string) $database->type?->value,
            'shared' => $database->onSharedRedis(),
        ])->values()->all();
        $server = $application->server;

        if ($server?->unreachable_since !== null) {
            return new MoveCheckResult(false, "{$server->name} isn't answering, so " . $this->leftBehind($application), services: $services, databases: $databases, away: true);
        }

        if ($application->current_release === null || $server === null) {
            return new MoveCheckResult(true, services: $services, databases: $databases);
        }

        try {
            $output = $this->connections->for($server)->execute(self::script($application), sudo: true, timeout: self::SECONDS)->throw()->output;
        } catch (Throwable) {
            return new MoveCheckResult(false, "Coresmith couldn't count the files {$application->name} keeps on {$server->name}, so it copies all of them.", services: $services, databases: $databases);
        } finally {
            $this->connections->disconnect($server);
        }

        return self::parse($output, $services, $databases);
    }

    private function leftBehind(Application $application): string
    {
        $sqlite = SqliteDatabase::query()->where('application_id', $application->getKey())->first();

        return match (true) {
            $sqlite?->last_offsite_at !== null => "{$application->name}'s SQLite data and any other files stay behind. After the move, restore the newest backup in S3 on {$sqlite->name}'s page.",
            (array) $sqlite?->files !== [] => "{$application->name}'s SQLite data and any other files stay behind. None of it is in S3, so it starts with an empty database.",
            default => "any files {$application->name} kept there stay behind.",
        };
    }

    public static function script(Application $application): string
    {
        $prunes = implode(' -o ', array_map(fn(string $folder): string => '-path ' . escapeshellarg('./' . $folder), SharedStorage::DISPOSABLE));
        $ignored = implode(' ', array_map(fn(string $name): string => '! -name ' . escapeshellarg($name), self::IGNORED));
        $count = 'awk \'{ n++; b += $1; if ($0 ~ /\.sqlite3?$/) print "sqlite " substr($0, index($0, $2) + 2) } END { print "files " n + 0 " " b + 0 }\'';

        return 'cd ' . escapeshellarg((new ReleasePaths($application))->shared()) . " 2>/dev/null || { echo 'files 0 0'; exit 0; }; find . \\( {$prunes} \\) -prune -o -type f {$ignored} -printf '%s %p\\n' | {$count}";
    }

    /**
     * @param  list<string>  $services
     * @param  list<array{id: string, name: string, type: string, shared: bool}>  $databases
     */
    public static function parse(string $output, array $services = [], array $databases = []): MoveCheckResult
    {
        $files = 0;
        $bytes = 0;
        $sqlite = [];

        foreach (preg_split('/\r\n|\n|\r/', $output) ?: [] as $line) {
            if (preg_match('/^files (\d+) (\d+)$/', trim($line), $matches) === 1) {
                $files = (int) $matches[1];
                $bytes = (int) $matches[2];
            } elseif (str_starts_with($line, 'sqlite ')) {
                $sqlite[] = substr($line, 7);
            }
        }

        return new MoveCheckResult(true, files: $files, bytes: $bytes, sqlite: $sqlite, services: $services, databases: $databases);
    }
}
