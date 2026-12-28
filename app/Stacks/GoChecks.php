<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

use App\Services\Deployment\CronExpression;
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
        $codeless = EncoreGateway::from($facts);

        if ($codeless->codeless() && $framework !== GoFrameworks::ENCORE) {
            return [new Blocker('framework', 'encore.gateway.json declares a gateway with no code of its own, which Coresmith runs only as an Encore app.', 'Set Framework to Encore.')];
        }

        if ($codeless->codeless()) {
            return array_values(array_filter([$codeless->problem()]));
        }

        if ($module === null && $facts->exists('encore.app.json')) {
            return [new Blocker('repository', "This is an Encore app, and each of its services is a Go module in its own folder, so there is no go.mod {$facts->at()}.", "Set Folder to one service's folder, with its encore.service.json and go.mod, or to a gateway's folder, with its encore.gateway.json.")];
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

            return new Blocker('framework', "{$file} line {$number} imports {$package}, and Coresmith gives an Encore service only Postgres, Redis, object storage, Pub/Sub, secrets, cron jobs, gateways, Request Context and calls to its other services.", "Deploy this service with Encore, or remove what uses {$package}.");
        }

        $gateway = EncoreGateway::from($facts);
        $imported = $source->encoreImportOf('gateway');

        if ($imported !== null && !$gateway->hosts()) {
            return new Blocker('framework', "{$imported[0]} line {$imported[1]} imports sdk.encore.dev/v2/gateway, and this service's encore.service.json has no gateway section.", 'Add "gateway": {} to encore.service.json so the service hosts the gateway, or remove the import.');
        }

        if ($gateway->hosts() && !$source->encoreServes()) {
            return new Blocker('framework', 'encore.service.json hosts ' . ($gateway->name() === null ? 'a gateway' : "the gateway {$gateway->name()}") . ', and no Go file here calls gateway.Serve.', "Call gateway.Serve from the service's main, or remove the gateway section.");
        }

        $problem = $gateway->problem();

        if ($problem !== null) {
            return $problem;
        }

        $frontend = $source->encoreFrontend();

        if ($frontend !== null) {
            [$file, $number, $name] = $frontend;

            return new Blocker('framework', "{$file} line {$number} looks up the frontend {$name}, and Coresmith can't run Encore frontends yet.", 'Deploy the frontend as an app of its own and give this service its address in a variable, or deploy this service with Encore.');
        }

        $resources = $source->encoreResources();

        foreach (['postgres' => 'Postgres', 'redis' => 'Redis'] as $kind => $label) {
            if (count($resources[$kind]) > 1) {
                return new Blocker('framework', "This service declares two {$label} databases, {$resources[$kind][0]} and {$resources[$kind][1]}, and Coresmith gives an Encore service one.", 'Keep one in this service and move the other into a service of its own.');
            }
        }

        foreach ($resources['cron'] as $job) {
            $blocker = $this->cronJob($job);

            if ($blocker !== null) {
                return $blocker;
            }
        }

        $blocker = $this->pubSub($source->encorePubSub());

        if ($blocker !== null) {
            return $blocker;
        }

        if (!$facts->exists('go.sum')) {
            return new Blocker('repository', "There is no go.sum {$facts->at()}, and an Encore service needs its SDK pinned there to build with go build.", "In the service's folder, run go get sdk.encore.dev/v2@latest and go mod tidy, then commit go.mod and go.sum.");
        }

        return null;
    }

    /**
     * @param  array{file: string, line: int, id: ?string, path: ?string, every: ?string, schedule: ?string}  $job
     */
    private function cronJob(array $job): ?Blocker
    {
        $id = $job['id'];

        if ($id === null) {
            return new Blocker('framework', "{$job['file']} line {$job['line']} declares a cron job, and Coresmith couldn't read its ID there.", 'Write the ID on that line, like cron.NewJob("sync", cron.JobConfig{...}).');
        }

        if (preg_match(GoTooling::ENCORE_JOB, $id) !== 1) {
            $suggestion = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($id)), '-');

            return new Blocker('framework', "The cron job {$id} has an ID Encore doesn't accept.", 'Use lowercase letters, digits and dashes, starting with a letter and ending with a letter or digit, like ' . (preg_match(GoTooling::ENCORE_JOB, $suggestion) === 1 ? $suggestion : 'send-report') . '.');
        }

        if ($job['path'] === null || preg_match(GoTooling::ENCORE_PATH, $job['path']) !== 1 || str_contains($job['path'], '..')) {
            return new Blocker('framework', "Coresmith couldn't read the path the cron job {$id} calls.", "Write its Path as a string that starts with /, like Path: \"/internal/{$id}\".");
        }

        if ($job['every'] !== null && $job['schedule'] !== null) {
            return new Blocker('framework', "The cron job {$id} has both an Every and a Schedule, and Encore allows only one.", 'Keep the one you mean and remove the other.');
        }

        if (GoSource::encoreSchedule($job['every'], $job['schedule']) !== null || GoSource::encoreEvery($job['every'], $job['schedule']) !== null) {
            return null;
        }

        $seconds = GoSource::encoreSeconds($job['every']);

        return match (true) {
            $job['schedule'] !== null => new Blocker('framework', "The cron job {$id} has the schedule {$job['schedule']}, which Coresmith can't schedule. " . CronExpression::problem($job['schedule']), 'Change its Schedule, then deploy again.'),
            $seconds !== null && $seconds % 60 !== 0 => new Blocker('framework', "The cron job {$id} runs every {$seconds} seconds, and cron runs a job at most once a minute.", 'Give it an Every of whole minutes, or a Schedule.'),
            $seconds !== null && $seconds > 0 => new Blocker('framework', "The cron job {$id} runs every " . (intdiv($seconds, 60) % 60 === 0 ? intdiv($seconds, 3600) . ' hours' : intdiv($seconds, 60) . ' minutes') . ", which doesn't divide 24 hours, and Encore needs it to.", 'Give it an Every that divides 24 hours, such as 6 * cron.Hour, or a Schedule.'),
            default => new Blocker('framework', "Coresmith couldn't read how often the cron job {$id} runs.", 'Write its Every as a number times cron.Minute or cron.Hour, or give it a Schedule.'),
        };
    }

    /**
     * @param  array{topics: list<string>, subscriptions: list<array{topic: string, name: string}>, ordered: list<array{string, int, string, bool}>, unresolved: list<array{string, int, string, string}>, unreadable: list<array{string, int, string}>, settings: list<array{string, int, string, string, string}>}  $pubsub
     */
    private function pubSub(array $pubsub): ?Blocker
    {
        if ($pubsub['unreadable'] !== []) {
            [$file, $number, $call] = $pubsub['unreadable'][0];

            return match ($call) {
                'NewSubscription' => new Blocker('framework', "{$file} line {$number} declares a subscription, and Coresmith couldn't read its topic and name there.", 'Write the topic and the name together on that line or the next, like pubsub.NewSubscription(Signups, "send-welcome", ...).'),
                'Named', 'NamedOrdered' => new Blocker('framework', "{$file} line {$number} uses a topic, and Coresmith couldn't read its name there.", 'Write the name as a string on that line, like pubsub.Named[*SignupEvent]("signups").'),
                default => new Blocker('framework', "{$file} line {$number} declares a topic, and Coresmith couldn't read its name there.", 'Write the name as a string on that line, like pubsub.NewTopic[*SignupEvent]("signups", pubsub.TopicConfig{}).'),
            };
        }

        if ($pubsub['ordered'] !== []) {
            [$file, $number, $name, $declared] = $pubsub['ordered'][0];

            return new Blocker('framework', "{$file} line {$number} " . ($declared ? 'declares' : 'uses') . " the ordered topic {$name}, and Coresmith can't keep a topic's messages in order yet.", $declared ? "Declare it with pubsub.NewTopic if the order doesn't matter, or deploy this service with Encore." : 'Reference it with pubsub.Named once its declaration uses pubsub.NewTopic, or deploy this service with Encore.');
        }

        if ($pubsub['unresolved'] !== []) {
            [$file, $number, $name, $expression] = $pubsub['unresolved'][0];

            return new Blocker('framework', "{$file} line {$number} subscribes {$name} to {$expression}, and Coresmith couldn't tell which topic that is.", 'Subscribe to a topic variable from this service, or reference the topic here with pubsub.Named, like var Signups = pubsub.Named[*SignupEvent]("signups").');
        }

        if ($pubsub['settings'] !== []) {
            [$file, $number, $kind, $name, $field] = $pubsub['settings'][0];

            return $kind === 'topic'
                ? new Blocker('framework', "{$file} line {$number} turns on exactly-once delivery for the topic {$name}, and Coresmith delivers each message at least once.", 'Remove ExactlyOnce and make the handlers that receive it safe to run twice, or deploy this service with Encore.')
                : new Blocker('framework', "{$file} line {$number} sets {$field} on the subscription {$name}, and Coresmith runs every subscription with Encore's default settings, so it would have no effect.", "Remove {$field}, or deploy this service with Encore.");
        }

        $names = [...array_map(fn(string $topic): array => ['topic', $topic, 'signups'], $pubsub['topics']), ...array_map(fn(array $subscription): array => ['subscription', $subscription['name'], 'send-welcome'], $pubsub['subscriptions'])];

        foreach ($names as [$kind, $name, $example]) {
            if (preg_match(GoTooling::ENCORE_JOB, $name) !== 1) {
                $suggestion = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');

                return new Blocker('framework', "The {$kind} {$name} has a name Encore doesn't accept.", 'Use at most 63 lowercase letters, digits and dashes, starting with a letter and ending with a letter or digit, like ' . (preg_match(GoTooling::ENCORE_JOB, $suggestion) === 1 ? $suggestion : $example) . '.');
            }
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
