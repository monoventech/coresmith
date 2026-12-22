<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Exceptions\GitHubInstallationException;
use App\Exceptions\GitProviderException;
use App\Models\Application;
use App\Services\Git\DeployKeyManager;
use App\Services\Git\RefusalReason;

final readonly class GitFailure
{
    public const NOT_FOUND = 'not_found';

    public const UNREADABLE = 'unreadable';

    public const HOST_KEY = 'host_key';

    public const BRANCH = 'branch';

    public const DNS = 'dns';

    public const NETWORK = 'network';

    public const UNKNOWN = 'unknown';

    private function __construct(
        public string $reason,
        public bool $retryable,
        public string $kind = self::UNKNOWN,
    ) {}

    public static function from(string $output, Application $application, ?string $advice = null, ?string $unrecognised = null): self
    {
        $url = self::displayUrl((string) $application->repository_url);
        $host = self::host($url);
        $branch = (string) $application->repository_branch;

        return match (true) {
            self::mentions($output, ['Repository not found', 'remote: Not Found', 'does not appear to be a git repository']) => new self("Repository not found at {$url}. Check the URL is right and the repository still exists, then deploy again.", false, self::NOT_FOUND),
            self::mentions($output, ['REMOTE HOST IDENTIFICATION HAS CHANGED', 'Host key verification failed']) => new self(self::hostKeyChanged($host, 'deploy again'), false, self::HOST_KEY),
            self::mentions($output, ['Could not resolve host']) => new self("The server could not look up {$host}. Check its DNS settings, then deploy again.", true, self::DNS),
            self::mentions($output, ['ssh: connect to host']) => self::unreachable($host),
            self::mentions($output, ['Permission denied (publickey)', 'Could not read from remote repository', 'Authentication failed', 'could not read Username', 'terminal prompts disabled']) => new self($advice ?? self::unreadable($application, $host), false, self::UNREADABLE),
            self::mentions($output, ["Remote branch {$branch} not found", 'did not match any', 'not a valid object name', 'unknown revision', "couldn't find remote ref"]) => new self("Branch {$branch} is not in the repository. Check the branch name in the app's settings, then deploy again.", false, self::BRANCH),
            self::mentions($output, ['Connection timed out', 'Connection refused', 'Operation timed out', 'Failed to connect', 'early EOF', 'RPC failed', 'Connection reset', 'The remote end hung up unexpectedly']) => self::unreachable($host),
            default => new self($unrecognised ?? 'Git failed with an error Coresmith does not recognise. Its full output is in the log.', false),
        };
    }

    public static function hostKeyChanged(string $host, string $then): string
    {
        return "{$host}'s SSH key isn't the one Coresmith saw before. That happens when the git server is rebuilt, or when something is in the way. If you trust the new key, run sudo ssh-keygen -R {$host} -f " . DeployKeyManager::KEY_DIR . "/known_hosts on the app's server, then {$then}.";
    }

    public static function adviceFor(GitProviderException $refusal, Application $application): string
    {
        $account = (string) $application->githubConnection()?->name;
        $installation = $refusal instanceof GitHubInstallationException ? $refusal : null;

        return match ($installation?->kind) {
            GitHubInstallationException::UNINSTALLED => "Coresmith's GitHub app is no longer installed on {$account}. Connect GitHub again from Settings, Git, then deploy.",
            GitHubInstallationException::SUSPENDED => self::suspended($account),
            GitHubInstallationException::REPOSITORY => 'GitHub no longer gives Coresmith access to ' . self::repository($application) . ". Add it under Manage repositories on GitHub, or if it moved to another account, connect that account's installation from Settings, Git. Then deploy again.",
            GitHubInstallationException::REFUSED => 'GitHub would not give Coresmith a clone token for ' . self::repository($application) . '. It said: ' . RefusalReason::sentence((string) $installation?->reason) . ' Fix that on GitHub, then deploy again.',
            GitHubInstallationException::UNREACHABLE => 'Coresmith could not get a clone token from GitHub. Try again in a minute.',
            default => $refusal->getMessage(),
        };
    }

    private static function unreachable(string $host): self
    {
        return new self("The server could not reach {$host}. Check its firewall allows outbound HTTPS and SSH, then deploy again.", true, self::NETWORK);
    }

    private static function unreadable(Application $application, string $host): string
    {
        if ($application->source_provider_id === null) {
            return "Coresmith could not read the repository on {$host}. If it is private, connect your Git provider in Settings, Git, or add the app's deploy key to the repository.";
        }

        $repository = self::repository($application);

        return match (true) {
            $application->githubProblem() === 'suspended' => self::suspended((string) $application->githubConnection()?->name),
            !$application->usesGitHubToken() => "This app's GitHub connection was removed, so the private repository {$repository} could not be read. Connect GitHub again from Settings, Git, then deploy.",
            default => "GitHub did not let Coresmith read {$repository}. Check the repository is still selected for the Coresmith app on GitHub, then deploy again.",
        };
    }

    private static function suspended(string $account): string
    {
        return "Coresmith's GitHub app is suspended on {$account}. Unsuspend it on GitHub, then deploy.";
    }

    private static function repository(Application $application): string
    {
        return $application->repositoryFullName() ?? self::displayUrl((string) $application->repository_url);
    }

    /**
     * @param  list<string>  $needles
     */
    private static function mentions(string $output, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($output, $needle)) {
                return true;
            }
        }

        return false;
    }

    public static function displayUrl(string $url): string
    {
        if (preg_match('#^([a-z][a-z0-9+.-]*://)(?:[^@/]+@)?(.*)$#i', $url, $matches) === 1) {
            return $matches[1] . $matches[2];
        }

        return $url;
    }

    public static function host(string $url): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://(?:[^@/]+@)?([^/:]+)#i', $url, $matches) === 1) {
            return $matches[1];
        }

        if (preg_match('/^[^@\s]+@([^:\s]+):/', $url, $matches) === 1) {
            return $matches[1];
        }

        return 'the Git host';
    }
}
