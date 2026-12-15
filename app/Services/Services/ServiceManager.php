<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Services;

use App\Exceptions\ServiceSetupFailed;
use App\Models\Server;
use App\Models\Service;
use App\Services\Server\PackageManagerFactory;
use App\Services\SSH\SSHConnection;
use Closure;
use Illuminate\Support\Str;

final class ServiceManager
{
    public const ACCOUNT = 'account';

    public const PACKAGES = 'packages';

    public const AGENT = 'agent';

    public const STARTING = 'starting';

    public const PACKAGE_SECONDS = 600;

    public const INSTALLER_SECONDS = 480;

    private const TAKEN = 'coresmith-taken';

    private const OWNED = 'coresmith-owned';

    private const LEFT = 'coresmith-left';

    public function __construct(private readonly ServiceUnit $units) {}

    /**
     * @param  Closure(string): void  $step
     */
    public function install(SSHConnection $connection, Service $service, Closure $step): void
    {
        $agent = Agent::of($service->kind);

        $step(self::ACCOUNT);
        $this->claimAccount($connection, $service);

        if ($agent !== null) {
            $step(self::PACKAGES);
            $this->installPackages($connection, $service->server);
        }

        $this->write($connection, $service);

        if ($agent !== null) {
            $step(self::AGENT);
            $this->installAgent($connection, $service, $agent);
        }

        $step(self::STARTING);

        if ($service->wanted) {
            $this->start($connection, $service);
        }
    }

    public function write(SSHConnection $connection, Service $service): void
    {
        $service->setRelation('server', $this->withLocalNetwork($connection, $service->server));

        $user = $service->system_user;
        $files = [
            $this->units->script($service) => [$this->units->runScript($service), "-m 0640 -o root -g {$user}"],
            $this->units->shellScript($service) => [$this->units->shell($service), "-m 0640 -o root -g {$user}"],
            $this->units->environmentFile($service) => [$this->units->variables($service), '-m 0600 -o root -g root'],
            $this->units->path($service) => [$this->units->build($service), '-m 0644 -o root -g root'],
        ];

        $connection->execute(implode(' && ', array_map(
            fn(string $path, array $file): string => "install {$file[1]} /dev/null " . escapeshellarg($path),
            array_keys($files),
            $files,
        )), sudo: true)->throw();

        foreach ($files as $path => [$content]) {
            $connection->uploadContent($content, $path);
        }

        $connection->execute('systemctl daemon-reload', sudo: true)->throw();
    }

    public function start(SSHConnection $connection, Service $service): void
    {
        $unit = escapeshellarg($service->unit());

        $connection->execute("systemctl enable {$unit} && systemctl restart {$unit}", sudo: true)->throw();
    }

    public function stop(SSHConnection $connection, Service $service): void
    {
        $connection->execute('systemctl disable --now ' . escapeshellarg($service->unit()), sudo: true)->throw();
    }

    public function remove(SSHConnection $connection, Service $service, bool $wasSetUp): void
    {
        $found = $this->found($connection, $service);

        if ($found === self::LEFT && $wasSetUp) {
            throw new ServiceSetupFailed("{$service->server->name} has a user or a folder called {$service->system_user} that this service didn't set up. Remove them from a root terminal, then delete this service again.");
        }

        if ($found !== self::OWNED) {
            return;
        }

        $unit = $service->unit();
        $user = escapeshellarg($service->system_user);
        $files = implode(' ', array_map(escapeshellarg(...), [
            $this->units->path($service),
            $this->units->script($service),
            $this->units->shellScript($service),
            $this->units->environmentFile($service),
        ]));

        $connection->execute('systemctl disable --now ' . escapeshellarg($unit) . ' 2>/dev/null; systemctl stop ' . escapeshellarg($this->units->shellUnit($service, '*')) . ' 2>/dev/null; true', sudo: true);
        $connection->execute("rm -f {$files} && systemctl daemon-reload", sudo: true)->throw();
        $connection->execute(
            "if id -u {$user} >/dev/null 2>&1; then pkill -KILL -u {$user}; for wait in 1 2 3 4 5; do pgrep -u {$user} >/dev/null || break; sleep 1; done; userdel --remove {$user} 2>/dev/null || ! id -u {$user} >/dev/null 2>&1; fi && rm -rf "
            . escapeshellarg($service->home()) . ' && rm -f ' . escapeshellarg($this->units->marker($service)),
            sudo: true,
        )->throw();
    }

    private function found(SSHConnection $connection, Service $service): ?string
    {
        $user = escapeshellarg($service->system_user);
        $home = escapeshellarg($service->home());
        $marker = escapeshellarg($this->units->marker($service));
        $id = escapeshellarg($service->marker);
        $output = $connection->execute("if [ \"\$(cat {$marker} 2>/dev/null)\" = {$id} ]; then echo " . self::OWNED . "; elif id -u {$user} >/dev/null 2>&1 || [ -e {$home} ]; then echo " . self::LEFT . '; fi', sudo: true)->throw()->output;

        return match (true) {
            str_contains($output, self::OWNED) => self::OWNED,
            str_contains($output, self::LEFT) => self::LEFT,
            default => null,
        };
    }

    private function claimAccount(SSHConnection $connection, Service $service): void
    {
        $user = escapeshellarg($service->system_user);
        $home = escapeshellarg($service->home());
        $marker = escapeshellarg($this->units->marker($service));
        $id = escapeshellarg($service->marker);

        $output = $connection->execute(implode(' && ', [
            'install -d -m 0755 ' . escapeshellarg(ServiceUnit::DIRECTORY),
            "if { id -u {$user} >/dev/null 2>&1 || [ -e {$home} ]; } && [ \"\$(cat {$marker} 2>/dev/null)\" != {$id} ]; then echo " . self::TAKEN . '; exit 0; fi',
            "printf %s {$id} > {$marker}",
            "{ id -u {$user} >/dev/null 2>&1 || useradd --system --create-home --home-dir {$home} --shell /usr/sbin/nologin \$(getent group {$user} >/dev/null && echo '-g {$service->system_user}' || echo --user-group) {$user}; }",
            "chmod 700 {$home}",
        ]), sudo: true)->throw()->output;

        if (str_contains($output, self::TAKEN)) {
            throw new ServiceSetupFailed("{$service->server->name} still has a user or a folder called {$service->system_user} from an earlier service. Delete this one and add it under another name.");
        }
    }

    private function installPackages(SSHConnection $connection, Server $server): void
    {
        $packages = PackageManagerFactory::for($server);
        $missing = 'for tool in ' . implode(' ', Agent::PACKAGES) . '; do command -v "$tool" >/dev/null 2>&1 || exit 1; done';

        if ($connection->execute($missing)->successful()) {
            return;
        }

        $connection->execute("{$packages->update()} && {$packages->install(Agent::PACKAGES)}", sudo: true, timeout: self::PACKAGE_SECONDS)->throw();
    }

    private function installAgent(SSHConnection $connection, Service $service, Agent $agent): void
    {
        $script = 'set -o pipefail; curl -fsSL --retry 3 ' . escapeshellarg($agent->installer) . ' | bash && PATH="$HOME/.local/bin:$HOME/bin:$PATH" command -v ' . escapeshellarg($agent->program) . ' >/dev/null';
        $result = $connection->execute($this->units->task($service, $script, self::INSTALLER_SECONDS), sudo: true, timeout: self::INSTALLER_SECONDS + 30);

        if ($result->failed()) {
            $said = Str::limit((string) collect(preg_split('/\r\n|\n|\r/', (string) preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $result->output)) ?: [])->map(trim(...))->filter()->last(), 300);

            throw new ServiceSetupFailed($said === '' ? "{$agent->name}'s installer didn't finish. Try again in a few minutes." : "{$agent->name}'s installer stopped: {$said}");
        }
    }

    private function withLocalNetwork(SSHConnection $connection, Server $server): Server
    {
        $network = LocalNetwork::parse($connection->execute(LocalNetwork::command(), sudo: true)->output);
        $fresh = $server->fresh() ?? $server;

        $fresh->forceFill(['meta' => [...(array) $fresh->meta, LocalNetwork::META => $network->toMeta()]])->save();

        return $fresh;
    }
}
