<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Services\Runtime\Stack;

final class DeployScriptChecks
{
    private const AT = '(?:^|[\s;&|(`])';

    private const FLAGS_TO_END = '(?:\s+-\S+)*\s*(?:$|[;&|)])';

    private const PROBLEMS = [
        'sudo' => ['/' . self::AT . 'sudo(?:\s|$)/', null, "Deploy scripts run as the app's own user and can't use sudo. Remove it, and do anything that needs root on the server yourself."],
        'services' => ['/' . self::AT . '(?:systemctl\s|service\s+\S+\s+(?:start|stop|restart|reload)\b|supervisorctl\s|pm2\s+(?:start|restart|reload|stop|delete|resurrect)\b)/', null, "Coresmith starts and restarts the app's processes once the release is live, so this line fails or starts a second copy. Remove it, and add anything that keeps running under Processes."],
        'git' => ['/' . self::AT . 'git\s+(?:pull|fetch|checkout|switch|reset|clone|merge|rebase)\b/', null, "Coresmith checks out the deploy's commit before the script runs, and this changes it, so the release no longer matches that commit. Remove it."],
        'go_live' => ['/' . self::AT . 'ln\s.*\bcurrent\b/', null, 'Coresmith moves visitors to the new release only after its health check, and this skips that check. Remove it.'],
        'background' => ['/(?:' . self::AT . '(?:nohup|setsid|screen|tmux)(?:\s|$)|(?<![&>|])&\s*$)/', null, 'Anything the script leaves running stops when the script ends. Run work that keeps going as a process under Processes instead.'],
        'crontab' => ['/' . self::AT . 'crontab(?:\s|$)/', null, "Coresmith writes the app's crontab from Cron jobs after each deploy, so this gets replaced. Add the job under Cron jobs instead."],
        'wipes_data' => ['/(?:artisan\s+(?:migrate:(?:fresh|refresh|reset)|db:wipe)|(?:rails|rake)\s+db:(?:drop|reset)|manage\.py\s+flush)\b/', null, "This deletes the app's data on every deploy. Remove it unless the app should start empty each time."],
        'migrate_force' => ['/artisan\s+migrate(?:\s|$)/', '/\s--force\b/', 'In production, Laravel asks before it migrates, and nobody can answer during a deploy, so the deploy stops. Add `--force`.'],
    ];

    private const SUGGESTIONS = [
        'dev_packages' => ['/' . self::AT . 'composer\s+install\b/', '/\s--no-dev\b/', 'This also installs the packages composer.json lists for development. Add `--no-dev`.'],
        'updates_packages' => ['/' . self::AT . '(?:composer\s+update|npm\s+update|yarn\s+upgrade|pnpm\s+(?:update|up)|bun\s+update)\b/', null, 'This moves packages to newer versions on the server, so the release no longer matches the lock file you tested. Update on your computer, commit the lock file, and install from it here.'],
        'pipe_to_shell' => ['/(?:(?:curl|wget)\b.*\|\s*(?:sudo\s+)?(?:ba|z|da)?sh(?:\s|$)|(?:ba|z|da)?sh\s+(?:-c\s+)?["\']?\$\(\s*(?:curl|wget)\b|(?:ba|z|da)?sh\s+<\(\s*(?:curl|wget)\b)/', null, 'This runs whatever that address serves, on every deploy. Download the script once, commit it to the repository, and run that copy.'],
        'world_writable' => ['/' . self::AT . 'chmod\s+(?:-\S+\s+)*0?777(?:\s|$)/', null, 'This lets every user on the server change these files. Use 775 or 755 for folders and 644 for files.'],
        'env_file' => ['/(?:>{1,2}\s*\.env(?:\s|$)|' . self::AT . '(?:cp|mv|ln)\s.*\s\.env\s*$)/', null, 'Coresmith writes .env from Environment before the script runs. Values written here override those without showing under Environment, so set them there instead.'],
    ];

    /**
     * @return list<array{rule: string, level: string, line: int, text: string, message: string}>
     */
    public function check(string $script, ?Stack $stack = null): array
    {
        $problems = [];
        $suggestions = [];

        foreach (preg_split('/\R/', $script) ?: [] as $index => $raw) {
            $code = self::code(trim($raw));

            if ($code === '') {
                continue;
            }

            foreach (self::matching(self::PROBLEMS, $code) as $rule => $message) {
                $problems[] = self::finding($rule, 'problem', $index + 1, $raw, $message);
            }

            $lockfile = $this->lockfile($code, $stack);

            if ($lockfile !== null) {
                $suggestions[] = self::finding('lockfile', 'suggestion', $index + 1, $raw, $lockfile);
            }

            foreach (self::matching(self::SUGGESTIONS, $code) as $rule => $message) {
                $suggestions[] = self::finding($rule, 'suggestion', $index + 1, $raw, $message);
            }
        }

        return [...$problems, ...$suggestions];
    }

    /**
     * @param  array<string, array{0: string, 1: string|null, 2: string}>  $rules
     * @return array<string, string>
     */
    private static function matching(array $rules, string $code): array
    {
        $found = [];

        foreach ($rules as $rule => [$pattern, $unless, $message]) {
            if (preg_match($pattern, $code) === 1 && ($unless === null || preg_match($unless, $code) !== 1)) {
                $found[$rule] = $message;
            }
        }

        return $found;
    }

    private function lockfile(string $code, ?Stack $stack): ?string
    {
        $tooling = $stack?->tooling;

        if ($tooling === null || !$tooling->locked) {
            return null;
        }

        $berry = (int) explode('.', (string) $tooling->managerVersion)[0] >= 2;

        [$pattern, $fix] = match ($tooling->manager) {
            'npm' => ['/' . self::AT . 'npm\s+(?:install|i)' . self::FLAGS_TO_END . '/', 'npm ci'],
            'yarn' => ['/' . self::AT . 'yarn(?:\s+install)?' . self::FLAGS_TO_END . '/', $berry ? 'yarn install --immutable' : 'yarn install --frozen-lockfile'],
            'pnpm' => ['/' . self::AT . 'pnpm\s+(?:install|i)' . self::FLAGS_TO_END . '/', 'pnpm install --frozen-lockfile'],
            'bun' => ['/' . self::AT . 'bun\s+(?:install|i)' . self::FLAGS_TO_END . '/', 'bun install --frozen-lockfile'],
            default => [null, null],
        };

        if ($pattern === null || preg_match($pattern, $code) !== 1 || preg_match('/\s--(?:frozen-lockfile|immutable)\b/', $code) === 1) {
            return null;
        }

        return "This can install other versions than the lock file lists. Use `{$fix}`, which installs exactly what the lock file holds.";
    }

    private static function code(string $line): string
    {
        $quote = null;
        $length = strlen($line);

        for ($at = 0; $at < $length; $at++) {
            $char = $line[$at];

            if ($quote !== null) {
                if ($char === '\\' && $quote === '"') {
                    $at++;
                } elseif ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === '\\') {
                $at++;
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '#' && ($at === 0 || ctype_space($line[$at - 1]))) {
                return rtrim(substr($line, 0, $at));
            }
        }

        return $line;
    }

    /**
     * @return array{rule: string, level: string, line: int, text: string, message: string}
     */
    private static function finding(string $rule, string $level, int $line, string $raw, string $message): array
    {
        return ['rule' => $rule, 'level' => $level, 'line' => $line, 'text' => trim($raw), 'message' => $message];
    }
}
