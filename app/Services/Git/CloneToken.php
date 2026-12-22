<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Git;

use App\Models\Application;
use App\Services\SafeName;

final class CloneToken
{
    public const SUFFIX = '.git-token';

    public const VARIABLE = 'CORESMITH_GIT_TOKEN';

    public function path(Application $application): string
    {
        return $this->pathFor(SafeName::assertSlug($application->slug));
    }

    public function pathFor(string $name): string
    {
        return DeployKeyManager::KEY_DIR . '/' . SafeName::assertSlug($name) . self::SUFFIX;
    }

    public function helper(string $path): string
    {
        return '!f() { test "$1" = get && grep -qxF ' . escapeshellarg('host=github.com') . ' && cat ' . escapeshellarg($path) . '; }; f';
    }

    public function environmentHelper(): string
    {
        return '!f() { test "$1" = get && grep -qxF ' . escapeshellarg('host=github.com') . ' && printf ' . escapeshellarg('username=x-access-token\npassword=%s\n') . ' "$' . self::VARIABLE . '"; }; f';
    }

    public function content(#[\SensitiveParameter] string $token): string
    {
        return "username=x-access-token\npassword={$token}\n";
    }

    public function reserveCommand(Application $application): string
    {
        return 'install -m 600 /dev/null ' . escapeshellarg($this->path($application));
    }

    public function removeCommand(Application $application): string
    {
        return 'rm -f ' . escapeshellarg($this->path($application));
    }

    public function wrap(Application $application, string $gitArguments): string
    {
        $helper = 'credential.helper=' . $this->helper($this->path($application));

        return 'GIT_TERMINAL_PROMPT=0 git -c credential.helper= -c ' . escapeshellarg($helper) . ' ' . $gitArguments;
    }
}
