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
    private const ARG = '~^[A-Za-z0-9_./:=@%+,-]+\z~';

    private const DURATION = '/^(?=\d)(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?\z/';

    public static function process(string $name): string
    {
        return str_replace('-', '', $name);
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
                $workers[] = ['name' => $name, 'binary' => $binaries[$package], 'args' => array_values(array_filter((array) ($worker['args'] ?? []), 'is_string')), 'stop' => self::seconds($worker['shutdown_timeout'] ?? null)];
            }
        }

        return $workers;
    }

    /**
     * @param  list<string>  $mains
     */
    public static function problem(RepositoryFacts $facts, array $mains): ?Blocker
    {
        $processes = [];

        foreach (self::declared($facts) as $name => $worker) {
            $name = (string) $name;
            $package = is_array($worker) ? $worker['package'] ?? null : null;
            $process = self::process($name);

            $blocker = match (true) {
                !is_array($worker) => new Blocker('framework', "encore.service.json declares the worker {$name} in a way Coresmith can't read.", 'Write it like "' . $name . '": {"package": "./cmd/' . $name . '"}.'),
                preg_match(GoTooling::ENCORE_JOB, $name) !== 1 => new Blocker('framework', "encore.service.json declares the worker {$name}, a name Encore doesn't accept.", 'Use lowercase letters, digits and dashes, starting with a letter, like ' . (preg_match(GoTooling::ENCORE_JOB, $suggestion = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-')) === 1 ? $suggestion : 'reconciler') . '.'),
                $process === 'web' => new Blocker('framework', "encore.service.json declares the worker {$name}, and web is the name of the service's own process.", 'Rename the worker.'),
                strlen($process) > 32 => new Blocker('framework', "encore.service.json declares the worker {$name}, and Coresmith names a worker's process with at most 32 letters and digits.", 'Give the worker a shorter name.'),
                $package === null => new Blocker('framework', "encore.service.json declares the worker {$name} without a package, and Coresmith runs a worker from its main package.", 'Give it "package": "./cmd/' . $name . '", the folder of its main package.'),
                array_key_exists('start', $worker) => new Blocker('framework', "encore.service.json starts the worker {$name} with its own command, and Coresmith runs the binary built from its package.", 'Remove "start" from the worker.'),
                !is_string($package) || !in_array(self::package($package), $mains, true) => new Blocker('framework', 'encore.service.json runs the worker ' . $name . ' from ' . (is_string($package) ? $package : 'a package it names') . ', and there is no main package there.', 'Put the worker\'s main package in ' . (is_string($package) ? $package : 'that folder') . ', or point package at the folder that has it.'),
                array_key_exists('shutdown_timeout', $worker) && self::seconds($worker['shutdown_timeout']) === null => new Blocker('framework', "encore.service.json gives the worker {$name} a shutdown_timeout Coresmith can't read.", 'Write it as a number and a unit, like "30s" or "2m".'),
                array_filter((array) ($worker['args'] ?? []), fn(mixed $arg): bool => !is_string($arg) || preg_match(self::ARG, $arg) !== 1) !== [] => new Blocker('framework', "encore.service.json passes the worker {$name} an argument with spaces, quotes or other characters Coresmith doesn't pass on.", 'Use arguments of letters, digits and _ . / : = @ % + , -, like "--queue" and "orders".'),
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
        if (!is_string($duration) || preg_match(self::DURATION, $duration, $parts) !== 1) {
            return null;
        }

        $seconds = (int) ($parts[1] ?? 0) * 3600 + (int) ($parts[2] ?? 0) * 60 + (int) ($parts[3] ?? 0);

        return $seconds > 0 ? $seconds : null;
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
