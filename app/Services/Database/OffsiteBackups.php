<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\PlanFeature;
use App\Exceptions\OffsiteCleanupFailed;
use App\Exceptions\OffsiteDownloadFailed;
use App\Exceptions\OffsiteListFailed;
use App\Exceptions\OffsiteUploadFailed;
use App\Models\BackupDestination;
use App\Models\ManagedDatabase;
use App\Services\Billing\TeamBilling;
use App\Services\Deployment\LogSanitizer;
use App\Services\Network\OutboundAddress;
use App\Services\SSH\SSHConnection;
use Aws\S3\S3Client;
use Generator;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class OffsiteBackups
{
    public const URL_MINUTES = 60;

    public const UPLOAD_SECONDS = 1140;

    public const SINGLE_UPLOAD_LIMIT = 5 * 1024 ** 3;

    public const LIST_PAGES = 5;

    public const LIST_SECONDS = 10;

    public const DELETES_AT_ONCE = 20;

    /** @var array<string, S3Client> */
    private array $clients = [];

    public function __construct(private readonly LogSanitizer $sanitizer, private readonly OutboundAddress $outbound) {}

    public function objectKey(BackupDestination $destination, ManagedDatabase $database, string $dumpPath): string
    {
        return $this->folder($destination, $database) . '/' . self::safe(basename($dumpPath));
    }

    private function folder(BackupDestination $destination, ManagedDatabase $database): string
    {
        $prefix = trim((string) $destination->prefix, '/');
        $prefix = $prefix === '' ? '' : $prefix . '/';
        $used = $database->last_offsite_key === null ? '' : dirname($database->last_offsite_key);

        if (str_starts_with($used, $prefix) && substr_count(substr($used, strlen($prefix)), '/') === 2) {
            return $used;
        }

        $names = array_map(self::safe(...), [(string) $database->team?->slug, (string) $database->server?->name, (string) $database->name]);

        return $prefix . implode('/', array_filter($names, fn(string $part): bool => $part !== ''));
    }

    private static function safe(string $name): string
    {
        return (string) preg_replace('/[^A-Za-z0-9._-]/', '-', $name);
    }

    public function covers(ManagedDatabase $database): bool
    {
        $team = $database->team;

        return $database->takesBackups()
            && $team?->backupDestination !== null
            && app(TeamBilling::class)->status($team)->allows(PlanFeature::OffsiteBackups);
    }

    public function everyHour(ManagedDatabase $database): bool
    {
        $team = $database->team;

        return $this->covers($database) && $team?->backupDestination?->runsHourly(app(TeamBilling::class)->status($team)) === true;
    }

    public function presignedPut(BackupDestination $destination, string $key, int $minutes = self::URL_MINUTES): string
    {
        return $this->presigned($destination, 'PutObject', ['Key' => $key], $minutes);
    }

    public function presignedGet(BackupDestination $destination, string $key, int $minutes = self::URL_MINUTES): string
    {
        return $this->presigned($destination, 'GetObject', ['Key' => $key], $minutes);
    }

    public function presignedDownload(BackupDestination $destination, string $key, string $file): string
    {
        return $this->presigned($destination, 'GetObject', ['Key' => $key, 'ResponseContentDisposition' => 'attachment; filename="' . self::safe($file) . '"']);
    }

    /**
     * @return list<array{key: string, size: int, stamp: string}>
     */
    public function listed(BackupDestination $destination, ManagedDatabase $database): array
    {
        $folder = $this->folder($destination, $database) . '/';

        return $this->objects($destination, $folder, '/^' . preg_quote($folder . $database->name, '/') . '-(\d{14})\.' . preg_quote($database->backupExtension(), '/') . '$/');
    }

    /**
     * @return list<array{key: string, size: int, stamp: string}>
     */
    public function objects(BackupDestination $destination, string $folder, string $pattern): array
    {
        $objects = [];

        foreach ($this->everything($destination, $folder) as $object) {
            if (preg_match($pattern, $object['key'], $match) === 1) {
                $objects[] = [...$object, 'stamp' => str_replace('-', '', $match[1])];
            }
        }

        return $objects;
    }

    /**
     * @return Generator<int, array{key: string, size: int}>
     */
    public function everything(BackupDestination $destination, string $folder, string $after = '', int $pages = self::LIST_PAGES): Generator
    {
        $token = null;

        for ($page = 0; $page < $pages; $page++) {
            $url = $this->presigned($destination, 'ListObjectsV2', ['Prefix' => $folder, ...($after === '' ? [] : ['StartAfter' => $after]), ...($token === null ? [] : ['ContinuationToken' => $token])]);

            try {
                $options = $this->outbound->options($url);
            } catch (RuntimeException $refused) {
                throw OffsiteListFailed::unreachable($refused->getMessage());
            }

            $response = Http::withOptions($options)->timeout(self::LIST_SECONDS)->get($url);
            $xml = @simplexml_load_string($response->body());

            if (!$response->successful() || $xml === false || $xml->getName() !== 'ListBucketResult') {
                throw OffsiteListFailed::refused($xml !== false ? (string) $xml->Message : null);
            }

            foreach ($xml->Contents as $object) {
                yield ['key' => (string) $object->Key, 'size' => (int) $object->Size];
            }

            $token = (string) $xml->NextContinuationToken;

            if ((string) $xml->IsTruncated !== 'true' || $token === '') {
                break;
            }
        }
    }

    public function delete(BackupDestination $destination, string $key): void
    {
        $url = $this->presigned($destination, 'DeleteObject', ['Key' => $key]);

        try {
            $options = $this->outbound->options($url);
        } catch (RuntimeException) {
            throw OffsiteCleanupFailed::unreachable();
        }

        $response = Http::withOptions($options)->timeout(self::LIST_SECONDS)->delete($url);

        if (!$response->successful() && $response->status() !== 404) {
            $xml = @simplexml_load_string($response->body());

            throw OffsiteCleanupFailed::refused($xml === false ? null : (string) $xml->Message);
        }
    }

    /**
     * @param  list<string>  $keys
     */
    public function deleteAll(BackupDestination $destination, array $keys): void
    {
        foreach (array_chunk($keys, self::DELETES_AT_ONCE) as $chunk) {
            $urls = array_map(fn(string $key): string => $this->presigned($destination, 'DeleteObject', ['Key' => $key]), $chunk);

            try {
                $options = $this->outbound->options($urls[0]);
            } catch (RuntimeException) {
                throw OffsiteCleanupFailed::unreachable();
            }

            foreach (Http::pool(fn(Pool $pool): array => array_map(fn(string $url) => $pool->withOptions($options)->timeout(self::LIST_SECONDS)->delete($url), $urls)) as $response) {
                if (!$response instanceof Response) {
                    throw OffsiteCleanupFailed::unreachable();
                }

                if (!$response->successful() && $response->status() !== 404) {
                    $xml = @simplexml_load_string($response->body());

                    throw OffsiteCleanupFailed::refused($xml === false ? null : (string) $xml->Message);
                }
            }
        }
    }

    public function fetch(SSHConnection $connection, BackupDestination $destination, string $key, string $to, int $size): void
    {
        try {
            $url = $this->presignedGet($destination, $key);
        } catch (Throwable) {
            throw OffsiteDownloadFailed::noAddress();
        }

        $config = trim($connection->execute('mktemp', sudo: true)->throw()->output);
        $target = escapeshellarg($to);

        try {
            $connection->uploadContent('url = "' . $url . '"' . "\n", $config);

            $result = $connection->execute(
                'umask 077; curl --fail --silent --show-error --max-time ' . self::UPLOAD_SECONDS . ' --config ' . escapeshellarg($config) . ' -o ' . $target,
                sudo: true,
                timeout: self::UPLOAD_SECONDS + 60,
            );

            if ($result->failed()) {
                $connection->execute('rm -f ' . $target, sudo: true);

                throw OffsiteDownloadFailed::rejected($this->sanitizer->sanitize($result->output));
            }

            $received = (int) trim($connection->execute('stat -c %s ' . $target, sudo: true)->output);

            if ($received !== $size) {
                $connection->execute('rm -f ' . $target, sudo: true);

                throw OffsiteDownloadFailed::short($received, $size);
            }

            $connection->execute('chmod 600 ' . $target, sudo: true)->throw();
        } finally {
            $connection->execute('rm -f ' . escapeshellarg($config), sudo: true);
        }
    }

    /**
     * @param  array<string, string>  $arguments
     */
    private function presigned(BackupDestination $destination, string $command, array $arguments, int $minutes = self::URL_MINUTES): string
    {
        $config = [
            'version' => 'latest',
            'region' => $destination->region,
            'credentials' => ['key' => (string) $destination->access_key_id, 'secret' => (string) $destination->secret_access_key],
            'use_path_style_endpoint' => $destination->path_style,
            'use_aws_shared_config_files' => false,
        ] + ($destination->endpoint ? ['endpoint' => $destination->endpoint] : []);
        $client = $this->clients[hash('xxh128', serialize($config))] ??= new S3Client($config);

        return (string) $client->createPresignedRequest(
            $client->getCommand($command, ['Bucket' => $destination->bucket, ...$arguments]),
            "+{$minutes} minutes",
        )->getUri();
    }

    public function send(SSHConnection $connection, ManagedDatabase $database, string $dumpPath, BackupDestination $destination): string
    {
        $stat = $connection->execute('stat -c %s ' . escapeshellarg($dumpPath), sudo: true);

        if ($stat->failed()) {
            throw OffsiteUploadFailed::dumpMissing(basename($dumpPath), (string) $database->server?->name);
        }

        $size = (int) trim($stat->output);

        if ($size > self::SINGLE_UPLOAD_LIMIT) {
            throw OffsiteUploadFailed::tooLarge($size);
        }

        $key = $this->objectKey($destination, $database, $dumpPath);
        $url = $this->uploadAddress($destination, $key);
        $config = trim($connection->execute('mktemp', sudo: true)->throw()->output);

        try {
            $connection->uploadContent('url = "' . $url . '"' . "\n", $config);

            $result = $connection->execute(
                'curl --fail --silent --show-error --max-time ' . self::UPLOAD_SECONDS . ' --config ' . escapeshellarg($config) . ' --upload-file ' . escapeshellarg($dumpPath),
                sudo: true,
                timeout: self::UPLOAD_SECONDS + 60,
            );

            if ($result->failed()) {
                throw OffsiteUploadFailed::rejected($this->sanitizer->sanitize($result->output));
            }
        } finally {
            $connection->execute('rm -f ' . escapeshellarg($config), sudo: true);
        }

        return $key;
    }

    private function uploadAddress(BackupDestination $destination, string $key): string
    {
        try {
            return $this->presignedPut($destination, $key);
        } catch (Throwable) {
            throw OffsiteUploadFailed::noAddress();
        }
    }
}
