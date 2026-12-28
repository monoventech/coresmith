<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Process;

use App\Enums\AppSize;
use App\Exceptions\UnsafeNameException;
use App\Models\Application;
use App\Services\Deployment\AppAccount;
use App\Services\Deployment\EncoreGuards;
use App\Services\Deployment\EncoreInfraConfig;
use App\Services\Deployment\ReleasePaths;
use App\Services\Deployment\StackDefaults;
use App\Services\Panel\SmartToggles;
use App\Services\Panel\SsrRoutes;
use App\Services\Php\PhpLimits;
use App\Services\Runtime\AsdfManager;
use App\Services\SafeName;
use App\Stacks\EncoreWorkers;
use App\Stacks\GoFrameworks;
use App\Stacks\GoTooling;

final class SystemdUnitBuilder
{
    public const UNIT_DIR = '/etc/systemd/system';

    public function __construct(private readonly AsdfManager $asdf) {}

    public function unitName(Application $application, string $process): string
    {
        return 'coresmith-app-' . SafeName::assertSlug($application->slug) . '-' . SafeName::assertProcess($process);
    }

    public function unitPath(Application $application, string $process): string
    {
        return self::UNIT_DIR . '/' . $this->unitName($application, $process) . '.service';
    }

    public function build(Application $application, string $process, string $command): string
    {
        $slug = $application->slug;
        $name = $application->name;
        $user = $application->system_user;
        $size = AppSize::tryFrom((string) $application->app_size) ?? AppSize::Small;
        $paths = new ReleasePaths($application);
        $workingDirectory = $paths->appDirectory($paths->current());
        $envFile = '/etc/coresmith/env/' . $slug . '.env';
        $logFile = $paths->processLog($process);
        $path = $this->pathFor($application, $workingDirectory);
        $memoryMax = $size->memoryMaxMb();
        $appRoot = ReleasePaths::ROOT . '/' . $slug;
        $installs = AsdfManager::DATA_DIR;
        $listen = $process === 'web' ? $this->environment($application->type->language()->listenEnvironment($application)) : '';
        $worker = $process === 'web' || $application->framework !== GoFrameworks::ENCORE ? null : collect(GoTooling::fromArray(((array) $application->stack)['language_tooling'] ?? null)?->encore['workers'] ?? [])->first(fn(array $worker): bool => EncoreWorkers::process($worker['name']) === $process);
        $encore = ($process === 'web' || $worker !== null) && EncoreInfraConfig::declared($application) !== null ? 'LoadCredential=encore-infra.json:' . $paths->encoreConfig() . "\n" . $this->environment(['ENCORE_INFRA_CONFIG_PATH' => '/run/credentials/%n/encore-infra.json']) : '';
        $stop = isset($worker['stop']) ? 'TimeoutStopSec=' . ($worker['stop'] + 5) . "\n" : '';
        $production = $this->environment([...app(StackDefaults::class)->process($application), ...($application->type->language()->usesFpm() ? ['PHP_INI_SCAN_DIR' => PhpLimits::scanDir($application)] : [])]);
        $command = $process === 'web' ? $command : $this->workerCommand($command);
        $umask = AppAccount::UMASK;
        $sandbox = implode('', array_map(fn(string $property): string => $property . "\n", AppSandbox::properties($application->server)));
        $routes = $process === 'web' && $application->ssr_port !== null && app(SmartToggles::class)->laravelRustSsr($application) ? 'ExecStartPre=-+/usr/sbin/nft -f ' . SsrRoutes::FILE . "\n" : '';
        $routes .= $process === 'web' && $application->framework === GoFrameworks::ENCORE ? 'ExecStartPre=+/usr/sbin/nft -f ' . EncoreGuards::FILE . "\n" : '';

        return <<<UNIT
        [Unit]
        Description=Coresmith: {$name} - {$process}
        After=network.target

        [Service]
        Type=simple
        User={$user}
        Group={$user}
        UMask={$umask}
        WorkingDirectory={$workingDirectory}
        Environment="HOME=/home/{$user}"
        Environment="PATH={$path}"
        {$listen}{$encore}{$production}EnvironmentFile={$envFile}
        BindPaths=-/home/{$user}

        {$routes}ExecStart={$command}

        Restart=always
        RestartSec=5
        {$stop}StandardOutput=append:{$logFile}
        StandardError=append:{$logFile}

        MemoryMax={$memoryMax}M

        NoNewPrivileges=true
        ProtectSystem=strict
        ProtectHome=tmpfs
        ReadWritePaths={$appRoot}
        ReadOnlyPaths={$installs}
        PrivateTmp=true
        ProtectKernelTunables=true
        ProtectKernelModules=true
        ProtectControlGroups=true
        {$sandbox}
        [Install]
        WantedBy=multi-user.target

        UNIT;
    }

    public function path(Application $application): string
    {
        $paths = new ReleasePaths($application);

        return $this->pathFor($application, $paths->appDirectory($paths->current()));
    }

    public function webCommand(Application $application): ?string
    {
        return $application->type->language()->webCommand($application);
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function environment(array $variables): string
    {
        return implode('', array_map(fn(string $name, string $value): string => "Environment=\"{$name}={$value}\"\n", array_keys($variables), $variables));
    }

    private function workerCommand(string $command): string
    {
        $pinned = '~^(?:/usr/bin/(?=php(?:\s|\z))|' . preg_quote(AsdfManager::INSTALL_DIR, '~') . '/[a-z]+/[A-Za-z0-9._-]+/bin/(?=[^/\s]+(?:\s|\z)))~';
        $command = (string) preg_replace($pinned, '', trim($command));

        if ($command === '') {
            throw UnsafeNameException::workerCommand();
        }

        return str_starts_with($command, '/') ? $command : '/usr/bin/env ' . $command;
    }

    private function pathFor(Application $application, string $workingDirectory): string
    {
        $directories = $application->type?->language()->pathDirectories($workingDirectory) ?? [];

        foreach ($application->runtimeVersions() as $runtime => $version) {
            AsdfManager::assertValid($runtime, $version);
            $directories[] = $this->asdf->versionPath($runtime, $version) . '/bin';
        }

        return implode(':', [...$directories, '/usr/local/bin', '/usr/bin', '/bin']);
    }
}
