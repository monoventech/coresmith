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

    public const PART = '.part';

    private const CHUNK = 1048576;

    public static function pack(string $directory, string $archive, string $scratch): void
    {
        $part = $archive . self::PART;

        self::privately($scratch, function () use ($directory, $archive, $scratch, $part): void {
            $tar = self::scratch($scratch);

            try {
                $builder = new PharData($tar);
                $builder->buildFromDirectory($directory);
                unset($builder);
                self::gzip($tar, $part);

                if (self::entries($part, $scratch) === []) {
                    throw new RuntimeException('The backup came out empty, so Coresmith kept nothing from it.');
                }

                if (!rename($part, $archive)) {
                    throw new RuntimeException("Coresmith couldn't put the backup at {$archive}.");
                }
            } finally {
                @unlink($tar);
                @unlink($part);
            }
        });
    }

    /**
     * @return list<string>
     */
    public static function entries(string $archive, string $scratch): array
    {
        return self::reading($archive, $scratch, fn(PharData $phar): array => array_map(fn(PharFileInfo $file): string => $file->getFilename(), iterator_to_array(new RecursiveIteratorIterator($phar), false)));
    }

    public static function extract(string $archive, string $entry, string $directory, string $scratch): void
    {
        self::privately($scratch, function () use ($archive, $entry, $directory, $scratch): void {
            if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new RuntimeException("Coresmith couldn't make {$directory} to unpack the backup into.");
            }

            self::reading($archive, $scratch, fn(PharData $phar): bool => $phar->extractTo($directory, $entry, true));
        });
    }

    /**
     * @template T
     *
     * @param  Closure(PharData): T  $use
     * @return T
     */
    private static function reading(string $archive, string $scratch, Closure $use): mixed
    {
        return self::privately($scratch, function () use ($archive, $scratch, $use): mixed {
            $tar = self::scratch($scratch);

            try {
                self::gunzip($archive, $tar);

                return $use(new PharData($tar));
            } finally {
                @unlink($tar);
            }
        });
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private static function privately(string $scratch, Closure $work): mixed
    {
        $mask = umask(0077);

        try {
            if (!is_dir($scratch) && !mkdir($scratch, 0700, true) && !is_dir($scratch)) {
                throw new RuntimeException("Coresmith couldn't make {$scratch} to work on the backup in.");
            }

            return $work();
        } finally {
            umask($mask);
        }
    }

    private static function gzip(string $source, string $target): void
    {
        $from = @fopen($source, 'rb');
        $to = @gzopen($target, 'wb6');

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
        $from = @gzopen($source, 'rb');
        $to = @fopen($target, 'wb');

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

    private static function scratch(string $directory): string
    {
        return rtrim($directory, '/') . '/' . self::SCRATCH . bin2hex(random_bytes(6)) . '.tar';
    }
}
