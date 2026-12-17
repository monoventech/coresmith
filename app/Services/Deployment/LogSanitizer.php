<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Models\Application;
use App\Services\Packages\PackageCredentials;
use App\Services\Packages\StepSecretsBuilder;

final class LogSanitizer
{
    public const MIN_REDACTABLE_LENGTH = 8;

    public const SECRET_NAME = '/(PASS|SECRET|TOKEN|KEY|DSN|PRIVATE|CREDENTIAL|AUTH|SALT|CERT)/i';

    public const CREDENTIAL_SHAPE = '/^(?=\S*\d)(?=\S*[A-Za-z])\S{24,}\z/';

    private const SQL_PASSWORD = <<<'REGEX'
        /((?:IDENTIFIED\s+BY|PASSWORD)\s+)('\\''[^'\\]*'\\''|'(?:[^'\\]|\\.|'')*')/i
        REGEX;

    private const TERMINAL_CODES = '/\e(?:\[[0-?]*[ -\/]*[@-~]|\][^\a\e]*(?:\a|\e\\\\)|[@-Z\\\\-_])/';

    private const PATTERNS = [
        '/([A-Za-z0-9_.]*(?:password|secret|token|credential|api_?key|access_key|private_key|auth)\s*=\s*)[^\s&"\']+/i' => '${1}[REDACTED]',
        '/Bearer\s+[A-Za-z0-9\-._~+\/]+=*/i' => 'Bearer [REDACTED]',
        '/(?:sk|pk|rk)_(?:live|test)_[A-Za-z0-9]{10,}/' => '[REDACTED_STRIPE_KEY]',
        '/AKIA[A-Z0-9]{16}/' => '[REDACTED_AWS_KEY]',
        '/gh[pousr]_[A-Za-z0-9][A-Za-z0-9_.\-]{19,}/' => '[REDACTED_GITHUB_TOKEN]',
        '/github_pat_[A-Za-z0-9_]{22,}/' => '[REDACTED_GITHUB_TOKEN]',
        '/dop_v1_[a-f0-9]{64}/' => '[REDACTED_DIGITALOCEAN_TOKEN]',
        '/(X-Amz-Signature=)[0-9a-f]+/i' => '${1}[REDACTED]',
        '/whsec_[A-Za-z0-9]{10,}/' => '[REDACTED_STRIPE_WEBHOOK_SECRET]',
        '/-----BEGIN [A-Z ]*PRIVATE KEY-----(?:[\s\S]{0,16384}?-----END [A-Z ]*PRIVATE KEY-----|[\s\S]{0,16384})/' => '[REDACTED_PRIVATE_KEY]',
    ];

    public function sanitize(string $output, ?Application $application = null): string
    {
        $output = (string) preg_replace(self::TERMINAL_CODES, '', $output);
        $output = $this->redactEnvironmentValues($output, $application);
        $output = $this->redactPackageSecrets($output, $application);
        $output = $this->redactCredentialsInUrls($output);
        $output = $this->redactSqlPasswords($output);

        foreach (self::PATTERNS as $pattern => $replacement) {
            $output = (string) preg_replace($pattern, $replacement, $output);
        }

        return $output;
    }

    private function redactEnvironmentValues(string $output, ?Application $application): string
    {
        if ($application === null) {
            return $output;
        }

        $secrets = array_filter(self::known($application), fn(string $key, string|int $value): bool => $this->secret($key, (string) $value), ARRAY_FILTER_USE_BOTH);

        uksort($secrets, static fn(string|int $a, string|int $b): int => strlen((string) $b) <=> strlen((string) $a));

        foreach ($secrets as $value => $key) {
            $output = str_replace((string) $value, "[REDACTED:{$key}]", $output);
        }

        return $output;
    }

    private function redactPackageSecrets(string $output, ?Application $application): string
    {
        if ($application?->team_id === null) {
            return $output;
        }

        $pairs = [];

        foreach (app(PackageCredentials::class)->forApplication($application) as $credential) {
            foreach (StepSecretsBuilder::forms((string) $credential->secret) as $form) {
                if (strlen($form) >= self::MIN_REDACTABLE_LENGTH) {
                    $pairs[] = [$form, PackageCredentials::label($credential)];
                }
            }
        }

        usort($pairs, static fn(array $a, array $b): int => strlen($b[0]) <=> strlen($a[0]));

        foreach ($pairs as [$secret, $label]) {
            $output = str_replace($secret, "[REDACTED:{$label}]", $output);
        }

        return $output;
    }

    private function redactCredentialsInUrls(string $output): string
    {
        return (string) preg_replace(
            '/([a-z][a-z0-9+.-]{0,31}:\/\/)[^\s@\/]+@/i',
            '$1[REDACTED]@',
            $output,
        );
    }

    private function redactSqlPasswords(string $output): string
    {
        return (string) preg_replace_callback(
            self::SQL_PASSWORD,
            fn(array $match): string => $match[1] . (str_starts_with($match[2], "'\\''") ? "'\\''[REDACTED]'\\''" : "'[REDACTED]'"),
            $output,
        );
    }

    private function secret(string $key, string $value): bool
    {
        if (strlen($value) < self::MIN_REDACTABLE_LENGTH) {
            return false;
        }

        return preg_match(self::SECRET_NAME, $key) === 1 || preg_match(self::CREDENTIAL_SHAPE, $value) === 1;
    }

    /**
     * @return array<array-key, string>
     */
    public static function known(Application $application): array
    {
        $names = [];

        foreach ([(string) $application->running_env, (string) $application->env_variables] as $variables) {
            foreach (app(EnvironmentFile::class)->parse($variables) as $name => $value) {
                $value === '' || $names[$value] = (string) $name;
            }
        }

        return $names;
    }
}
