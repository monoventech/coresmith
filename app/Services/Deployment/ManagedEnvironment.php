<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Models\Application;
use App\Services\Panel\Reverb;
use App\Services\Panel\SmartToggles;

final class ManagedEnvironment
{
    public function __construct(
        private readonly EnvironmentFile $environment,
        private readonly Reverb $reverb,
    ) {}

    /**
     * @param  array<string, mixed>|null  $stack
     * @return array<string, string>
     */
    public function values(Application $application, ?array $stack = null): array
    {
        $stack ??= (array) $application->stack;
        $set = $this->environment->parse((string) $application->env_variables);

        if (self::unusable($set['APP_URL'] ?? null, $application)) {
            unset($set['APP_URL']);
        }

        foreach ($set as $name => $value) {
            if (str_contains($name, 'ENCORE_GATEWAY_URL_') && (trim($value) === '' || preg_match('~^[a-z]+://(?:localhost|127\.0\.0\.1|0\.0\.0\.0|\[::1\]|[^/:]+\.localhost)(?::\d+)?(?:/|$)~i', trim($value)) === 1)) {
                unset($set[$name]);
            }
        }

        return array_diff_key([...self::urlValues($application), ...$this->reverbValues($application, $stack), ...$this->ssrValues($application, $stack), ...app(EncoreFrontends::class)->variables($application, $stack)], $set);
    }

    /**
     * @return array{from: string, to: string}|null
     */
    public function replaceUnusableUrl(Application $application): ?array
    {
        $to = self::urlValues($application)['APP_URL'] ?? null;
        $raw = (string) $application->env_variables;
        $from = $this->environment->parse($raw)['APP_URL'] ?? null;

        if ($to === null || $from === null || !self::unusable($from, $application)) {
            return null;
        }

        $next = $this->environment->assign($raw, 'APP_URL', $to);

        if ($next === null) {
            return null;
        }

        $application->forceFill(['env_variables' => $next])->save();

        return ['from' => $from, 'to' => $to];
    }

    private static function unusable(?string $url, Application $application): bool
    {
        if ($url === null) {
            return false;
        }

        $url = trim($url);

        if ($url === '') {
            return true;
        }

        $host = parse_url(str_contains($url, '://') ? $url : 'http://' . $url, PHP_URL_HOST);

        if (!is_string($host)) {
            return false;
        }

        $host = strtolower(trim($host, '[]'));

        if (str_starts_with($host, '*.')) {
            return true;
        }

        if (in_array($host, array_map(strtolower(...), $application->allDomains()), true)) {
            return false;
        }

        return $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.test')
            || (filter_var($host, FILTER_VALIDATE_IP) !== false && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) === false);
    }

    /**
     * @return array<string, string>
     */
    private static function urlValues(Application $application): array
    {
        $domain = $application->openableDomain();

        return in_array($application->framework, ['laravel', 'laravel-rust', 'laravel-go'], true) && $domain !== null ? ['APP_URL' => 'https://' . $domain] : [];
    }

    /**
     * @param  array<string, mixed>  $stack
     * @return array<string, string>
     */
    private function ssrValues(Application $application, array $stack): array
    {
        $toggles = app(SmartToggles::class);

        if (!$toggles->hasInertia($stack)) {
            return [];
        }

        $on = $toggles->ssrOn($application) && $application->ssr_port !== null && $toggles->ssrBuilt($stack);

        if ($toggles->bundledSsr($application)) {
            return $on ? ['INERTIA_SSR' => 'true', 'INERTIA_SSR_URL' => 'http://127.0.0.1:' . $application->ssr_port, 'INERTIA_SSR_PORT' => (string) $application->ssr_port] : ['INERTIA_SSR' => 'false'];
        }

        if (!$on) {
            return ['INERTIA_SSR_ENABLED' => 'false'];
        }

        return [
            'INERTIA_SSR_ENABLED' => 'true',
            'INERTIA_SSR_URL' => 'http://127.0.0.1:' . $application->ssr_port,
            'INERTIA_SSR_PORT' => (string) $application->ssr_port,
        ];
    }

    /**
     * @param  array<string, mixed>  $stack
     * @return array<string, string>
     */
    private function reverbValues(Application $application, array $stack): array
    {
        $credentials = $this->reverb->credentials($application);

        if (!$this->reverb->ready($application, $stack) || $credentials === null) {
            return [];
        }

        $domain = (string) $application->openableDomain();

        return [
            'REVERB_SERVER_HOST' => '127.0.0.1',
            'REVERB_SERVER_PORT' => (string) $this->reverb->port($application),
            'REVERB_HOST' => $domain,
            'REVERB_PORT' => '443',
            'REVERB_SCHEME' => 'https',
            'VITE_REVERB_HOST' => $domain,
            'VITE_REVERB_PORT' => '443',
            'VITE_REVERB_SCHEME' => 'https',
            'VITE_REVERB_APP_KEY' => $credentials['key'],
        ];
    }
}
