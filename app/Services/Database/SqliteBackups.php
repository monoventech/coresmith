<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Models\SqliteDatabase;
use App\Services\Deployment\ReleasePaths;
use App\Services\SafeName;
use App\Services\SSH\SSHConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class SqliteBackups
{
    public const NO_FILES = 'coresmith-backup-no-sqlite-files';

    public const NO_FILES_STATUS = 77;

    public const FIND_SECONDS = 300;

    public const APP_SECONDS = 60;

    public const COPY_SECONDS = 30;

    private const FOUND = '@@sqlite';

    private const NAME = '/^[a-z0-9][a-z0-9-]{0,62}\.sqlite$/D';

    private const FIND = <<<'BASH'
    cd "$1" 2>/dev/null || exit 0
    {
      if [ -n "$2" ] && [ -f "database/$2" ] && [ ! -L "database/$2" ]; then printf '%s\0' "database/$2"; fi
      for folder in database storage; do
        if [ -d "$folder" ] && [ ! -L "$folder" ]; then
          find "$folder" \( -path storage/framework -o -path storage/logs \) -prune -o -type f -size +0 \( -name '*.sqlite' -o -name '*.sqlite3' -o -name '*.db' -o -name '*.db3' \) -print0
        fi
      done
    } | LC_ALL=C sort -zu | while IFS= read -r -d '' file; do
      case "$file" in *[[:cntrl:]]*) continue ;; esac
      if [ "$3" = rails ]; then case "$file" in storage/*_cache.sqlite3|storage/*_cable.sqlite3) continue ;; esac; fi
      if [ "$(head -c 15 "$file" 2>/dev/null | tr -d '\0')" = 'SQLite format 3' ]; then printf '{found}\t%s\t%s\t%s\n' "$4" "$(wc -c <"$file" | tr -d ' ')" "$file"; fi
    done
    BASH;

    private const COPY = <<<'BASH'
    cd "$1" || exit 1
    umask 077
    copy="$2/copy"
    while IFS= read -r file; do
      rm -f "$copy" "$copy-journal" "$copy-wal" "$copy-shm"
      if [ ! -f "$file" ]; then echo "$file is gone." >&2; exit 1; fi
      if ! timeout {seconds} sqlite3 -cmd '.timeout 15000' "./$file" ".backup '$copy'" </dev/null >&2; then
        rm -f "$copy" "$copy-journal" "$copy-wal" "$copy-shm"
        mode=$(sqlite3 -cmd '.timeout 15000' "./$file" 'PRAGMA journal_mode' </dev/null)
        sqlite3 -cmd '.timeout 15000' "./$file" "VACUUM INTO '$copy'" </dev/null >&2 || { echo "Could not copy $file." >&2; exit 1; }
        if [ "$mode" = wal ]; then sqlite3 "$copy" 'PRAGMA journal_mode=WAL' </dev/null >/dev/null; fi
      fi
      mkdir -p "$2/files/$(dirname "$file")" && mv "$copy" "$2/files/$file" || exit 1
    done
    BASH;

    private const PUT_BACK = <<<'BASH'
    cd "$2" || exit 1
    umask 077
    files=() made=()
    stop() { rm -f "${made[@]}"; echo "$1" >&2; exit 1; }
    while IFS= read -r -d '' file; do files+=("${file#./}"); done < <(find . -type f -print0 | LC_ALL=C sort -z)
    if [ "${#files[@]}" -eq 0 ]; then stop 'The backup has no SQLite files in it.'; fi
    for file in "${files[@]}"; do
      case "/$file/" in */../*) stop "The backup has a file Coresmith can't place: $file." ;; /database/*|/storage/*) ;; *) stop "The backup has a file Coresmith can't place: $file." ;; esac
      if [ "$(head -c 15 "$file" | tr -d '\0')" != 'SQLite format 3' ]; then stop "$file in the backup isn't a SQLite database."; fi
      made+=("$1/$file.restoring")
      mkdir -p "$1/$(dirname "$file")" && cp "$file" "$1/$file.restoring" || stop "Could not copy $file into the app's folder."
    done
    for file in "${files[@]}"; do
      rm -f "$1/$file-wal" "$1/$file-shm" "$1/$file-journal" && mv -f "$1/$file.restoring" "$1/$file" || stop "Could not replace $file."
    done
    BASH;

    /**
     * @param  iterable<Application>  $applications
     * @return array<string, list<array{path: string, bytes: int}>>
     */
    public function find(SSHConnection $connection, iterable $applications): array
    {
        $scans = [];

        foreach ($applications as $application) {
            $scans[] = 'timeout ' . self::APP_SECONDS . ' ' . $this->as($application, $this->finder($application)) . ' 2>/dev/null || true';
        }

        return $scans === [] ? [] : $this->parse($connection->execute(implode('; ', ['cd /', $this->script(), ...$scans]), sudo: true, timeout: self::FIND_SECONDS)->output);
    }

    /**
     * @param  list<array{path: string, bytes: int}>  $files
     */
    public function keep(Application $application, array $files): ?SqliteDatabase
    {
        $database = SqliteDatabase::query()->where('application_id', $application->getKey())->first();

        if ($files === []) {
            return $database;
        }

        $database ??= new SqliteDatabase(['application_id' => $application->getKey()]);

        $database->forceFill([
            'name' => $database->server_id === $application->server_id ? $database->name : $this->freeName($application, $database),
            'server_id' => $application->server_id,
            'team_id' => $application->team_id,
            'files' => $files,
        ]);

        try {
            DB::transaction(fn(): bool => $database->save());
        } catch (UniqueConstraintViolationException) {
            return SqliteDatabase::query()->where('application_id', $application->getKey())->first();
        }

        return $database;
    }

    /**
     * @param  callable(string): string  $room
     * @return list<string>
     */
    public function before(Application $application, callable $room, string $full): array
    {
        return [
            'cd /',
            $this->script(),
            'found=$(' . $this->as($application, $this->finder($application)) . ') || { echo "Could not read the app\'s folder."; exit 1; }',
            'if [ -z "$found" ]; then echo ' . self::NO_FILES . '; exit ' . self::NO_FILES_STATUS . '; fi',
            'need=$(printf "%s\n" "$found" | awk -F"\t" \'{ n += $3 } END { printf "%.0f", n * 2 }\')',
            'for free in "$room" "$(' . $room($this->base($application)) . ')"; do if [ -n "$free" ] && [ "$need" -ge "$free" ]; then ' . $full . '; fi; done',
            $this->workIn($application),
        ];
    }

    public function dump(Application $application): string
    {
        $script = strtr(self::COPY, ['{seconds}' => (string) self::COPY_SECONDS]);

        return '{ printf "%s\n" "$found" | cut -f4- | ' . $this->as($application, 'bash -c ' . escapeshellarg($script) . ' _ ' . escapeshellarg($this->shared($application)) . ' "$work"')
            . ' && ' . $this->as($application, 'tar -C "$work/files" -cf - .') . '; }';
    }

    public function told(): string
    {
        return 'printf "%s\n" "$found"';
    }

    /**
     * @return list<array{path: string, bytes: int}>
     */
    public function files(Application $application, string $output): array
    {
        return $this->parse($output)[strtolower((string) $application->getKey())] ?? [];
    }

    public function putBack(Application $application, string $source): string
    {
        return implode('; ', [
            'set -o pipefail',
            'cd /',
            $this->workIn($application),
            'gunzip -c ' . escapeshellarg($source) . ' | ' . $this->as($application, 'tar -xf - --no-same-owner -C "$work"') . ' || exit 1',
            $this->as($application, 'bash -c ' . escapeshellarg(self::PUT_BACK) . ' _ ' . escapeshellarg($this->shared($application)) . ' "$work"'),
        ]);
    }

    public function remove(SSHConnection $connection, SqliteDatabase $database): void
    {
        if (preg_match(self::NAME, (string) $database->name) !== 1) {
            throw new RuntimeException("Coresmith won't remove the backups of [{$database->name}]: that isn't a name it gives.");
        }

        $connection->execute('rm -rf ' . escapeshellarg(DatabaseManager::BACKUP_ROOT . '/' . $database->name), sudo: true)->throw();
    }

    private function workIn(Application $application): string
    {
        $work = escapeshellarg($this->base($application) . '/.sqlite-copy');
        $user = SafeName::assertSystemUser($application->system_user);

        return "rm -rf {$work}.*; work=\$(mktemp -d {$work}.XXXXXX) && trap 'rm -rf \"\$work\"' EXIT && chown {$user}: \"\$work\" || exit 1";
    }

    private function script(): string
    {
        return 'finder=' . escapeshellarg(strtr(self::FIND, ['{found}' => self::FOUND]));
    }

    private function finder(Application $application): string
    {
        $rails = $application->type === ApplicationType::Ruby && strtolower((string) $application->framework) === 'rails';

        return 'bash -c "$finder" _ ' . implode(' ', array_map(escapeshellarg(...), [
            $this->shared($application),
            (string) DjangoSqlite::kept($application),
            $rails ? 'rails' : '',
            strtolower((string) $application->getKey()),
        ]));
    }

    private function as(Application $application, string $command): string
    {
        return 'runuser -u ' . SafeName::assertSystemUser($application->system_user) . ' -- ' . $command;
    }

    private function shared(Application $application): string
    {
        return (new ReleasePaths($application))->shared();
    }

    private function base(Application $application): string
    {
        return (new ReleasePaths($application))->base();
    }

    /**
     * @return array<string, list<array{path: string, bytes: int}>>
     */
    private function parse(string $output): array
    {
        $found = [];

        foreach (preg_split('/\r\n|\n|\r/', $output) ?: [] as $line) {
            if (preg_match('/^' . self::FOUND . '\t([0-9a-z]{26})\t(\d+)\t(\S.*)$/D', $line, $match) === 1) {
                $found[$match[1]][] = ['path' => $match[3], 'bytes' => (int) $match[2]];
            }
        }

        return $found;
    }

    private function freeName(Application $application, SqliteDatabase $database): string
    {
        $slug = SafeName::assertSlug($application->slug);
        $name = $database->name ?? "{$slug}.sqlite";

        for ($number = 1; SqliteDatabase::withTrashed()->where('server_id', $application->server_id)->where('name', $name)->whereKeyNot($database->getKey())->exists(); $number++) {
            $name = $number === 1 ? "{$slug}.sqlite" : "{$slug}-{$number}.sqlite";
        }

        return $name;
    }
}
