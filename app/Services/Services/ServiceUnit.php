<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Services;

use App\Models\Service;
use App\Services\Deployment\EnvironmentFile;
use App\Services\Process\AppSandbox;
use App\Services\Process\SystemdUnitBuilder;
use App\Services\Runtime\AsdfManager;
use App\Services\SafeName;

final class ServiceUnit
{
    public const DIRECTORY = '/etc/coresmith-services';

    public const TASKS = 4096;

    private const PROTECT_PROC_SINCE = 247;

    private const KEEPS_AFTER_OOM_SINCE = 243;

    private const EXEC_SINCE = 240;

    public function __construct(private readonly EnvironmentFile $variables) {}

    public function path(Service $service): string
    {
        return SystemdUnitBuilder::UNIT_DIR . '/' . $service->unit() . '.service';
    }

    public function script(Service $service): string
    {
        return $this->file($service, '.sh');
    }

    public function shellScript(Service $service): string
    {
        return $this->file($service, '.shell.sh');
    }

    public function environmentFile(Service $service): string
    {
        return $this->file($service, '.env');
    }

    public function marker(Service $service): string
    {
        return $this->file($service, '.id');
    }

    public function build(Service $service): string
    {
        $systemd = $service->server->systemdVersion() ?? 0;
        $description = rtrim(str_replace('%', '%%', (string) preg_replace('/[^\P{C}]+/u', ' ', (string) $service->name)), '\\ ');
        $properties = implode("\n", [
            ...$this->limits($service),
            ...$this->environment($service),
            ...($systemd >= self::KEEPS_AFTER_OOM_SINCE ? ['OOMPolicy=continue'] : []),
        ]);
        $script = $this->script($service);

        return <<<UNIT
        [Unit]
        Description=Coresmith service: {$description}
        Wants=network-online.target
        After=network-online.target
        StartLimitIntervalSec=0

        [Service]
        Type=simple
        ExecStart=/bin/bash {$script}
        Restart=always
        RestartSec=5
        TimeoutStopSec=20
        {$properties}

        [Install]
        WantedBy=multi-user.target

        UNIT;
    }

    public function runScript(Service $service): string
    {
        return $this->prelude($service) . rtrim(str_replace(["\r\n", "\r"], "\n", (string) $service->command)) . "\n";
    }

    public function shell(Service $service): string
    {
        $signIn = Agent::of($service->kind)?->signIn($service);
        $first = $signIn === null ? '' : "if [ \"\${1:-}\" = sign-in ]; then\n    trap : INT\n    {$signIn}\n    trap - INT\nfi\n";

        return $this->prelude($service) . $first . "exec /bin/bash -i\n";
    }

    public function variables(Service $service): string
    {
        return $this->variables->render($this->variables->parse((string) $service->variables));
    }

    public function shellUnit(Service $service, string $session): string
    {
        return $service->unit() . '_shell_' . $session;
    }

    public function shellCommand(Service $service, string $session, bool $signIn): string
    {
        return $this->transient($service, ['--pty', '--unit=' . $this->shellUnit($service, SafeName::assertSlug(strtolower($session))), '--setenv=TERM=xterm-256color'])
            . ' /bin/bash ' . escapeshellarg($this->shellScript($service)) . ($signIn ? ' sign-in' : '');
    }

    public function task(Service $service, string $script, int $seconds): string
    {
        return $this->transient($service, ['--wait', '--pipe', "--property=RuntimeMaxSec={$seconds}"]) . ' /bin/bash -c ' . escapeshellarg($script);
    }

    /**
     * @return list<string>
     */
    public function limits(Service $service): array
    {
        $server = $service->server;
        $systemd = $server->systemdVersion() ?? 0;

        return array_values(array_unique([
            "User={$service->system_user}",
            "Group={$service->system_user}",
            "MemoryMax={$service->memory_mb}M",
            'TasksMax=' . self::TASKS,
            'CPUWeight=50',
            'NoNewPrivileges=true',
            'ProtectSystem=strict',
            'ProtectHome=tmpfs',
            "BindPaths={$service->home()}",
            'PrivateTmp=true',
            'ProtectKernelTunables=true',
            'ProtectKernelModules=true',
            'ProtectControlGroups=true',
            ...($systemd >= self::PROTECT_PROC_SINCE ? ['ProtectProc=invisible'] : []),
            ...AppSandbox::properties($server),
            ...($service->local_network ? [] : (LocalNetwork::of($server)?->block() ?? [])),
        ]));
    }

    /**
     * @param  list<string>  $options
     */
    private function transient(Service $service, array $options): string
    {
        $type = ($service->server->systemdVersion() ?? 0) >= self::EXEC_SINCE ? 'exec' : 'simple';
        $properties = array_map(fn(string $property): string => '--property=' . $property, [...$this->limits($service), ...$this->environment($service)]);

        return 'systemd-run --quiet --collect ' . implode(' ', array_map(escapeshellarg(...), ["--service-type={$type}", ...$options, ...$properties])) . ' --';
    }

    /**
     * @return list<string>
     */
    private function environment(Service $service): array
    {
        return [
            "Environment=HOME={$service->home()}",
            'Environment=SHELL=/bin/bash',
            'Environment=LANG=C.UTF-8',
            'EnvironmentFile=-' . $this->environmentFile($service),
        ];
    }

    private function prelude(Service $service): string
    {
        $installs = AsdfManager::INSTALL_DIR;
        $folder = trim((string) $service->folder, '/');
        $start = $folder === '' ? 'cd "$HOME" || exit 1' : 'mkdir -p "$HOME/' . $folder . '" && cd "$HOME/' . $folder . '" || exit 1';

        return <<<BASH
        for installs in {$installs}/*/; do
            newest="\$(ls -1 "\$installs" 2>/dev/null | grep '^[0-9]' | sort -V | tail -n 1)"
            if [ -n "\$newest" ] && [ -d "\$installs\$newest/bin" ]; then PATH="\$installs\$newest/bin:\$PATH"; fi
        done
        export PATH="\$HOME/.local/bin:\$HOME/bin:\$PATH"
        {$start}

        BASH;
    }

    private function file(Service $service, string $suffix): string
    {
        return self::DIRECTORY . '/' . SafeName::assertSlug($service->slug) . $suffix;
    }
}
