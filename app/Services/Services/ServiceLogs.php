<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Services;

use App\Models\Service;
use App\Services\Deployment\EnvironmentFile;
use App\Services\Deployment\LogSanitizer;
use App\Services\Logs\AppLogs;
use App\Services\Logs\LogEntryParser;
use App\Services\Logs\LogQuery;
use App\Services\SSH\SSHConnection;

final class ServiceLogs
{
    public const SOURCES = ['output' => 'Output', 'events' => 'Starts and stops'];

    public function __construct(private readonly LogEntryParser $parser, private readonly EnvironmentFile $variables) {}

    /**
     * @return array{entries: list<array<string, mixed>>, stats: null, capped: bool, cut: list<array{source: string, level: string}>}
     */
    public function read(SSHConnection $connection, Service $service, LogQuery $query): array
    {
        $since = $query->since(now()->getTimestamp());
        $until = $query->until();
        $range = ($since === null ? '' : ' --since=@' . $since) . ($until === null ? '' : ' --until=@' . $until);
        $search = $query->search === '' ? '' : ' | grep -F -i -e ' . escapeshellarg($query->search);
        $kept = AppLogs::newest(AppLogs::ordered($this->entries($connection, $service, AppLogs::JOURNAL_ENTRIES, $range, $search)));

        return ['entries' => $kept['entries'], 'stats' => null, 'capped' => $kept['cut'] !== [], 'cut' => $kept['cut']];
    }

    /**
     * @return list<string>
     */
    public function last(SSHConnection $connection, Service $service, int $lines): array
    {
        return array_map(fn(array $entry): string => (string) $entry['text'], $this->entries($connection, $service, $lines));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entries(SSHConnection $connection, Service $service, int $lines, string $range = '', string $search = ''): array
    {
        $boundary = bin2hex(random_bytes(8));
        $output = $connection->execute(
            "echo '=={$boundary}== service'; journalctl -o json --no-pager -n {$lines} -u " . escapeshellarg($service->unit()) . $range . ' 2>/dev/null' . $search . '; true',
            sudo: true,
            timeout: AppLogs::READ_SECONDS + 5,
        )->output;
        $secrets = $this->secrets($service);
        $entries = [];

        foreach ($this->parser->entries($this->parser->sections($output, $boundary), null) as $entry) {
            $text = $entry['source'] === 'events' ? self::event((string) $entry['text']) : strtr((string) $entry['text'], $secrets);

            if ($text !== null) {
                $entries[] = [...$entry, 'text' => $text];
            }
        }

        return $entries;
    }

    private static function event(string $text): ?string
    {
        return match (true) {
            str_starts_with($text, 'Started ') => 'Started.',
            str_starts_with($text, 'Stopped ') => 'Stopped.',
            str_starts_with($text, 'Scheduled restart job') => 'Starting it again.',
            str_contains($text, 'killed by the OOM killer') => 'A process went over the memory limit and was stopped.',
            preg_match('/^Main process exited, code=exited, status=(\d+)/', $text, $exit) === 1 => "It exited with code {$exit[1]}.",
            preg_match('/^Main process exited, code=(?:killed|dumped)/', $text) === 1 => 'It was stopped by the server or crashed.',
            preg_match('/^(?:Stopping |Starting |Failed with result|Deactivated successfully|Consumed )/', $text) === 1 => null,
            default => $text,
        };
    }

    /**
     * @return array<string, string>
     */
    private function secrets(Service $service): array
    {
        $hidden = [];

        foreach ($this->variables->parse((string) $service->variables) as $key => $value) {
            if (strlen($value) >= LogSanitizer::MIN_REDACTABLE_LENGTH && (preg_match(LogSanitizer::SECRET_NAME, $key) === 1 || preg_match(LogSanitizer::CREDENTIAL_SHAPE, $value) === 1)) {
                $hidden[$value] = "[REDACTED:{$key}]";
            }
        }

        return $hidden;
    }
}
