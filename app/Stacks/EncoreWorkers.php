<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

use App\Models\Application;
use App\Services\Detection\Blocker;
use App\Services\Runtime\RepositoryFacts;

final class EncoreWorkers
{
    public const MAX_STOP = 60;

    private const ARG = '~^[A-Za-z0-9_./:=@+,-]+\z~';

    private const DURATION = '/^(?:\d{1,6}(?:\.\d{1,6})?(?:ns|us|µs|ms|s|m|h))+\z/u';

    private const UNITS = ['ns' => 1e-9, 'us' => 1e-6, 'µs' => 1e-6, 'ms' => 1e-3, 's' => 1, 'm' => 60, 'h' => 3600];

    private const RESERVED = ['web', 'php', 'fpm', 'queue', 'sidekiq', 'jobs', 'celery', 'beat', 'ssr', 'reverb', 'horizon'];

    public static function process(string $name): string
    {
        return str_replace('-', '', $name);
    }

    public static function named(Application $application, string $process): ?string
    {
        $entry = collect((array) $application->processes)->first(fn(mixed $entry): bool => is_array($entry) && ($entry['name'] ?? null) === $process && is_string($entry['encore_worker'] ?? null));

        return is_array($entry) ? $entry['encore_worker'] : null;
    }

    /**
     * @param  array<string, string>  $binaries
     * @return list<array{name: string, binary: string, args: list<string>, stop: ?int}>
     */
    public static function tooling(RepositoryFacts $facts, array $binaries): array
    {
        $workers = [];

        foreach (self::declared($facts) as $name => $worker) {
            $package = is_array($worker) ? self::package($worker['package'] ?? null) : null;

            if (is_string($name) && $package !== null && isset($binaries[$package])) {
                $seconds = self::seconds($worker['shutdown_timeout'] ?? null);
                $workers[] = ['name' => $name, 'binary' => $binaries[$package], 'args' => array_values(array_filter((array) ($worker['args'] ?? []), 'is_string')), 'stop' => $seconds === null || $seconds > self::MAX_STOP ? null : $seconds];
            }
        }

        return $workers;
    }

    /**
     * @param  list<string>  $mains
     */
    public static function problem(RepositoryFacts $facts, array $mains): ?Blocker
    {
        $declared = self::declared($facts);

        if ($declared !== [] && array_is_list($declared)) {
            return new Blocker('framework', 'encore.service.json lists its workers in an array, and Encore takes them as an object keyed by name.', 'Write them like "workers": {"reconciler": {"package": "./cmd/reconciler"}}.');
        }

        $processes = [];

        foreach ($declared as $name => $worker) {
            $name = (string) $name;
            $package = is_array($worker) ? $worker['package'] ?? null : null;
            $folder = self::package($package);
            $process = self::process($name);
            $timeout = is_array($worker) ? $worker['shutdown_timeout'] ?? null : null;
            $seconds = self::seconds($timeout);

            $blocker = match (true) {
                !is_array($worker) => new Blocker('framework', "encore.service.json declares the worker {$name} in a way Coresmith can't read.", 'Write it like "' . $name . '": {"package": "./cmd/' . $name . '"}.'),
                preg_match(GoTooling::ENCORE_JOB, $name) !== 1 => new Blocker('framework', "encore.service.json declares the worker {$name}, a name Encore doesn't accept.", 'Use lowercase letters, digits and dashes, starting with a letter, like ' . (preg_match(GoTooling::ENCORE_JOB, $suggestion = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-')) === 1 ? $suggestion : 'reconciler') . '.'),
                in_array($process, self::RESERVED, true) => new Blocker('framework', "encore.service.json declares the worker {$name}, and Coresmith uses {$process} for a process of its own.", 'Rename the worker.'),
                strlen($process) > 32 => new Blocker('framework', "encore.service.json declares the worker {$name}, and Coresmith names a worker's process with at most 32 letters and digits.", 'Give the worker a shorter name.'),
                $package === null => new Blocker('framework', "encore.service.json declares the worker {$name} without a package, and Coresmith runs a worker from its main package.", 'Give it "package": "./cmd/' . $name . '", the folder of its main package.'),
                array_key_exists('start', $worker) => new Blocker('framework', "encore.service.json starts the worker {$name} with its own command, and Coresmith runs the binary built from its package.", 'Remove "start" from the worker.'),
                $folder === '.' => new Blocker('framework', "encore.service.json runs the worker {$name} from the service's own main package.", "Give the worker a main package of its own, like ./cmd/{$name}."),
                is_string($package) && $folder !== null && !str_contains($folder, '..') && !in_array($folder, $mains, true) && GoSource::skippedFolder($folder) => new Blocker('framework', "encore.service.json runs the worker {$name} from {$package}, a folder Coresmith leaves out of the build.", "Move the worker's main package to a folder like ./cmd/{$name}."),
                !is_string($package) || $folder === null || !in_array($folder, $mains, true) => new Blocker('framework', 'encore.service.json runs the worker ' . $name . ' from ' . (is_string($package) ? $package : 'a package it names') . ', and there is no main package there.', 'Put the worker\'s main package in ' . (is_string($package) ? $package : 'that folder') . ', or point package at the folder that has it.'),
                $timeout !== null && $seconds === null => new Blocker('framework', "encore.service.json gives the worker {$name} a shutdown_timeout Coresmith can't read.", 'Write it as a number and a unit, like "30s" or "1m".'),
                $seconds !== null && $seconds > self::MAX_STOP => new Blocker('framework', "encore.service.json gives the worker {$name} {$timeout} to stop, and Coresmith gives a worker at most a minute.", 'Set shutdown_timeout to "60s" or less.'),
                array_filter((array) ($worker['args'] ?? []), fn(mixed $arg): bool => !is_string($arg) || preg_match(self::ARG, $arg) !== 1) !== [] => new Blocker('framework', "encore.service.json passes the worker {$name} an argument with spaces, quotes or other characters Coresmith doesn't pass on.", 'Use arguments of letters, digits and _ . / : = @ + , -, like "--queue" and "orders".'),
                isset($processes[$process]) => new Blocker('framework', "encore.service.json declares the workers {$processes[$process]} and {$name}, and Coresmith would run both as the process {$process}.", 'Rename one of them.'),
                default => null,
            };

            if ($blocker !== null) {
                return $blocker;
            }

            $processes[$process] = $name;
        }

        return null;
    }

    public static function clash(Application $application, RepositoryFacts $facts): ?Blocker
    {
        foreach (array_keys(self::declared($facts)) as $name) {
            $process = self::process((string) $name);
            $own = collect((array) $application->processes)->first(fn(mixed $entry): bool => is_array($entry) && ($entry['name'] ?? null) === $process && !isset($entry['encore_worker']));

            if ($own !== null) {
                return new Blocker('framework', "encore.service.json declares the worker {$name}, and the app already has a process named {$process}.", 'Rename the worker, or remove the process from the app.');
            }
        }

        return null;
    }

    public static function seconds(mixed $duration): ?int
    {
        if ($duration === '0') {
            return 1;
        }

        if (!is_string($duration) || preg_match(self::DURATION, $duration) !== 1 || preg_match_all('/(\d+(?:\.\d+)?)(ns|us|µs|ms|s|m|h)/u', $duration, $parts, PREG_SET_ORDER) === false) {
            return null;
        }

        $seconds = array_sum(array_map(fn(array $part): float => (float) $part[1] * self::UNITS[$part[2]], $parts));

        return max(1, (int) ceil($seconds));
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function declared(RepositoryFacts $facts): array
    {
        $workers = $facts->json('encore.service.json')['workers'] ?? [];

        return is_array($workers) ? $workers : [];
    }

    private static function package(mixed $package): ?string
    {
        if (!is_string($package)) {
            return null;
        }

        $package = trim((string) preg_replace('~^(?:\./)+~', '', $package), '/');

        return $package === '' ? '.' : $package;
    }
}
