<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Services;

use App\Enums\ServiceKind;
use App\Models\Service;
use App\Services\Deployment\EnvironmentFile;

final readonly class Agent
{
    public const PACKAGES = ['git', 'tmux', 'curl', 'unzip'];

    public const FOLDER = 'code';

    private function __construct(
        public ServiceKind $kind,
        public string $name,
        public string $installer,
        public string $program,
        private string $run,
        private string $signIn,
        public string $help,
        public ?string $tokenVariable = null,
    ) {}

    public static function of(ServiceKind $kind): ?self
    {
        return match ($kind) {
            ServiceKind::Command => null,
            ServiceKind::Amp => new self(
                kind: $kind,
                name: 'Amp',
                installer: 'https://ampcode.com/install.sh',
                program: 'amp',
                run: 'amp --no-tui --runner-id %s --discover-dirs --remote-control-terminal --remote-control-portals',
                signIn: 'amp login',
                help: 'Open the link Amp prints, sign in and check the code matches. Amp says so here when it worked.',
                tokenVariable: 'AMP_API_KEY',
            ),
            ServiceKind::ClaudeCode => new self(
                kind: $kind,
                name: 'Claude Code',
                installer: 'https://claude.ai/install.sh',
                program: 'claude',
                run: 'claude remote-control --name %s',
                signIn: 'claude auth login && claude remote-control --name %s',
                help: 'Open the link Claude Code prints, sign in, and paste the code here. Then answer yes to both questions. Once it says it is connected, press Ctrl+C.',
            ),
        };
    }

    public static function signedIn(ServiceKind $kind, string $variables): bool
    {
        $agent = self::of($kind);

        return $agent === null || ($agent->tokenVariable !== null && trim(app(EnvironmentFile::class)->parse($variables)[$agent->tokenVariable] ?? '') !== '');
    }

    public function command(string $slug): string
    {
        return sprintf($this->run, $slug);
    }

    public function signIn(Service $service): string
    {
        return str_contains($this->signIn, '%s') ? sprintf($this->signIn, $service->slug) : $this->signIn;
    }
}
