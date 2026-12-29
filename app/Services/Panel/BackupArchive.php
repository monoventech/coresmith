<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use Closure;
use PharData;
use PharFileInfo;
use RecursiveIteratorIterator;
use RuntimeException;

final class BackupArchive
{
    public const SCRATCH = '.scratch-';

    private const CHUNK = 1048576;

    public static function pack(string $directory, string $archive): void
    {
        $tar = self::scratch($archive);

        try {
            $builder = new PharData($tar);
            $builder->buildFromDirectory($directory);
            unset($builder);
            self::gzip($tar, $archive);
        } finally {
            @unlink($tar);
        }

        chmod($archive, 0600);
    }

    /**
     * @return list<string>
     */
    public static function entries(string $archive): array
    {
        return self::reading($archive, fn(PharData $phar): array => array_map(fn(PharFileInfo $file): string => $file->getFilename(), iterator_to_array(new RecursiveIteratorIterator($phar), false)));
    }

    public static function extract(string $archive, string $entry, string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException("Coresmith couldn't make {$directory} to unpack the backup into.");
        }

        self::reading($archive, fn(PharData $phar): bool => $phar->extractTo($directory, $entry, true));
    }

    /**
     * @template T
     *
     * @param  Closure(PharData): T  $use
     * @return T
     */
    private static function reading(string $archive, Closure $use): mixed
    {
        $tar = self::scratch($archive);

        try {
            self::gunzip($archive, $tar);

            return $use(new PharData($tar));
        } finally {
            @unlink($tar);
        }
    }

    private static function gzip(string $source, string $target): void
    {
        $from = fopen($source, 'rb');
        $to = gzopen($target, 'wb6');

        if ($from === false || $to === false) {
            is_resource($from) && fclose($from);
            is_resource($to) && gzclose($to);

            throw new RuntimeException("Coresmith couldn't open {$source} to compress it.");
        }

        try {
            while (!feof($from)) {
                $chunk = fread($from, self::CHUNK);

                if ($chunk === false || ($chunk !== '' && gzwrite($to, $chunk) === false)) {
                    throw new RuntimeException("Coresmith couldn't compress {$source}.");
                }
            }
        } finally {
            fclose($from);
            gzclose($to);
        }
    }

    private static function gunzip(string $source, string $target): void
    {
        $from = gzopen($source, 'rb');
        $to = fopen($target, 'wb');

        if ($from === false || $to === false) {
            is_resource($from) && gzclose($from);
            is_resource($to) && fclose($to);

            throw new RuntimeException("Coresmith couldn't open {$source} to read it.");
        }

        try {
            while (!gzeof($from)) {
                $chunk = gzread($from, self::CHUNK);

                if ($chunk === false || ($chunk !== '' && fwrite($to, $chunk) === false)) {
                    throw new RuntimeException("Coresmith couldn't read {$source}.");
                }
            }
        } finally {
            gzclose($from);
            fclose($to);
        }
    }

    private static function scratch(string $archive): string
    {
        return dirname($archive) . '/' . self::SCRATCH . bin2hex(random_bytes(6)) . '.tar';
    }
}
