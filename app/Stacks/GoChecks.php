<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

use App\Services\Detection\Blocker;
use App\Services\Runtime\RepositoryFacts;

final readonly class GoChecks
{
    public function __construct(private GoDetection $detection) {}

    /**
     * @return list<Blocker>
     */
    public function checks(?string $mainPackage, string $framework, RepositoryFacts $facts): array
    {
        $module = GoModule::from($facts);

        if ($module === null && $facts->exists('encore.app.json')) {
            return [new Blocker('repository', "This is an Encore app, and each of its services is a Go module in its own folder, so there is no go.mod {$facts->at()}.", "Set Folder to one service's folder, the one with its encore.service.json and go.mod.")];
        }

        if ($module === null) {
            return [new Blocker('repository', "There is no go.mod {$facts->at()}, so Coresmith can't build the app as a Go module.", 'Run go mod init with the module path, then commit go.mod and go.sum.')];
        }

        $source = GoSource::from($facts);
        $mains = $source->mains();

        if ($module->requires('encore.dev') !== null) {
            return [new Blocker('framework', "This is an Encore v1 app, which builds only with Encore's own compiler, and Coresmith builds Go apps with go build.", 'Move it to Encore v2, whose services build with go build, or deploy it with Encore.')];
        }

        $encore = $module->requires('sdk.encore.dev/v2') === null ? null : $this->encore($source, $facts);

        if ($encore !== null) {
            return [$encore];
        }

        if ($mains === [] && $module->requires('github.com/revel/revel') !== null) {
            return [new Blocker('framework', "This is a Revel app. Revel writes the app's main package during revel build, and Coresmith builds Go apps with go build.", 'Add a main package that starts the app, then deploy.')];
        }

        $web = $mainPackage ?? $this->detection->web($source, $mains, $facts)[0];

        return array_values(array_filter([
            $web === null ? null : $this->hardcoded($source, $web, $framework),
            $framework === 'beego' ? $this->configPort($facts, 'conf/app.conf', '/^\s*httpport\s*=\s*(\d+)\s*$/mi', 'httpport = %s', 'Change it to httpport = ${PORT||%s}, which Beego reads from the environment.') : null,
            $framework === 'go-zero' ? $this->goZeroPort($facts) : null,
        ]));
    }

    private function encore(GoSource $source, RepositoryFacts $facts): ?Blocker
    {
        $import = $source->encoreImport();

        if ($import !== null) {
            [$file, $number, $package] = $import;

            return new Blocker('framework', "{$file} line {$number} imports {$package}, which needs the runtime config Encore gives its services, and Coresmith doesn't write one.", 'Deploy this service with Encore. Coresmith deploys Encore services that import only sdk.encore.dev/v2.');
        }

        $resources = $source->encoreResources();

        foreach (['postgres' => 'Postgres', 'redis' => 'Redis'] as $kind => $label) {
            if (count($resources[$kind]) > 1) {
                return new Blocker('framework', "This service declares two {$label} databases, {$resources[$kind][0]} and {$resources[$kind][1]}, and Coresmith gives an Encore service one.", 'Keep one in this service and move the other into a service of its own.');
            }
        }

        foreach ($resources['cron'] as $job) {
            if (GoSource::encoreSchedule($job['every'], $job['schedule']) !== null) {
                continue;
            }

            $minutes = GoSource::encoreMinutes($job['every']);

            return match (true) {
                $job['schedule'] !== null => new Blocker('framework', "The cron job {$job['id']} has the schedule {$job['schedule']}, which isn't a five-field cron expression.", 'Write it as five fields, such as "0 4 * * *".'),
                $minutes !== null => new Blocker('framework', "The cron job {$job['id']} runs every {$minutes} minutes, which Coresmith can't write as one cron schedule.", 'Give it a Schedule, such as "0 */2 * * *", or an Every that divides an hour or a day evenly.'),
                default => new Blocker('framework', "Coresmith couldn't read how often the cron job {$job['id']} runs.", 'Write its Every as a number times cron.Minute or cron.Hour, or give it a Schedule.'),
            };
        }

        if (!$facts->exists('go.sum')) {
            return new Blocker('repository', "There is no go.sum {$facts->at()}, and an Encore service needs its SDK pinned there to build with go build.", "In the service's folder, run go get sdk.encore.dev/v2@latest and go mod tidy, then commit go.mod and go.sum.");
        }

        return null;
    }

    private function hardcoded(GoSource $source, string $web, string $framework): ?Blocker
    {
        $lines = $source->hardcoded($web);

        if ($lines === [] || $framework === 'buffalo' || $source->readsPort() || $source->variables() !== [] || $source->flag($web) !== null || $source->mentionsAddress()) {
            return null;
        }

        [$file, $number, $text] = $lines[0];
        preg_match('/"(?:[A-Za-z0-9.\-]*|\[[0-9A-Fa-f:]*\])?:(\d{2,5})"/', $text, $port);

        return new Blocker('repository', "{$file} line {$number} listens on port {$port[1]}, and Coresmith gives each app its own port in the PORT environment variable.", "Listen on \":\"+os.Getenv(\"PORT\") there instead of port {$port[1]}.");
    }

    private function configPort(RepositoryFacts $facts, string $file, string $pattern, string $setting, string $fix): ?Blocker
    {
        if (preg_match($pattern, (string) $facts->file($file), $matches) !== 1) {
            return null;
        }

        return new Blocker('repository', "{$file} sets " . sprintf($setting, $matches[1]) . ', and Coresmith gives each app its own port in the PORT environment variable.', sprintf($fix, $matches[1]));
    }

    private function goZeroPort(RepositoryFacts $facts): ?Blocker
    {
        foreach ([...$facts->matching('etc/*.yaml'), ...$facts->matching('etc/*.yml')] as $file => $content) {
            if (preg_match('/^Port:\s*(\d+)\s*$/m', $content, $matches) === 1) {
                return new Blocker('repository', "{$file} sets Port: {$matches[1]}, and Coresmith gives each app its own port in the PORT environment variable.", 'Set Port: ${PORT}, and load the file with conf.MustLoad(*configFile, &c, conf.UseEnv()) so go-zero reads it from the environment.');
            }
        }

        return null;
    }
}
