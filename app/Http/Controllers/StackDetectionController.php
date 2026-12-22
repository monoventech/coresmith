<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\ApplicationType;
use App\Enums\ServerStatus;
use App\Enums\SourceProviderType;
use App\Exceptions\GitProviderException;
use App\Exceptions\SubmoduleRefused;
use App\Jobs\LinkRepository;
use App\Models\Application;
use App\Models\Server;
use App\Models\SourceProvider;
use App\Models\User;
use App\Services\Database\AppDatabaseChoice;
use App\Services\Deployment\StartingEnvironment;
use App\Services\Deployment\Submodules;
use App\Services\Detection\DetectionStore;
use App\Services\Detection\RepositoryAccess;
use App\Services\Detection\RepositoryReader;
use App\Services\Detection\StackDetector;
use App\Services\Git\GitHub\RepositoryCatalog;
use App\Services\Git\OAuthRepositoryCatalog;
use App\Services\Git\Repository;
use App\Services\Packages\PrivateSources;
use App\Services\Runtime\JsTooling;
use App\Services\Runtime\RepositoryFacts;
use App\Services\SafeName;
use App\Stacks\ProxyTrust;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StackDetectionController extends Controller
{
    private const TOOLS = ['bun' => 'Bun', 'npm' => 'npm', 'pnpm' => 'pnpm', 'yarn' => 'Yarn', 'deno' => 'Deno'];

    public function show(Request $request, Server $server, RepositoryReader $reader, StackDetector $detector, DetectionStore $store): JsonResponse
    {
        $this->authorize('view', $server);
        $this->authorize('create', [Application::class, $server->team]);

        $validated = $request->validate([
            'repository_url' => ['nullable', 'required_without:repository_id', 'string', 'max:2048', 'regex:' . SafeName::GIT_URL_PATTERN],
            'source_provider_id' => ['nullable', 'required_with:repository_id', 'string'],
            'repository_id' => ['nullable', 'string', 'regex:/^(?:' . Repository::ID_PATTERN . ')\z/'],
            'repository_branch' => ['required', 'string', 'max:255', 'regex:' . SafeName::BRANCH_PATTERN],
            'directory' => ['nullable', 'string', 'max:255', 'regex:' . SafeName::RELATIVE_PATH_PATTERN],
            'application_id' => ['nullable', 'string', 'ulid'],
        ]);

        $access = $this->setupAccess($request->user(), $server, $validated) ?? $this->access($request->user(), $server, $validated);

        if (is_string($access)) {
            return response()->json(['state' => 'failed', 'failure' => $access, 'definitive' => true]);
        }

        if ($access === null) {
            return response()->json(['state' => 'needs_key']);
        }

        if ($server->status !== ServerStatus::Active) {
            return response()->json(['state' => 'server_not_ready', 'server' => $server->name]);
        }

        $branch = (string) $validated['repository_branch'];
        $directory = (string) ($validated['directory'] ?? '/');
        $read = $reader->read($server, $access, $branch, $directory);
        $id = $store->put($request->user(), $server, $access, $branch, $directory, $read);

        if ($read->facts === null) {
            return response()->json(['id' => $id, 'state' => 'failed', 'failure' => $read->failure, 'definitive' => $read->definitive]);
        }

        $detected = $detector->detect($read->facts, fn(string $runtime): array => $read->installed($runtime), fn(string $version): ?array => $read->extensions($version), $read->arch)->toArray();

        if ($read->facts->complete && $read->folders !== [] && trim($directory, '/') === '' && isset($detected['unsettled']['type'])) {
            $detected['unsettled']['type'] .= ' Pick the folder the app is in.';
        }

        $type = ApplicationType::tryFrom((string) $detected['fields']['type']);

        return response()->json([
            'id' => $id,
            'state' => 'read',
            'commit' => $read->commit,
            ...$detected,
            'folders' => $read->folders,
            'packages' => $server->team === null ? [] : app(PrivateSources::class)->missing($read->facts, $server->team),
            'packages_href' => $server->team !== null && $request->user()->can('update', $server->team) ? route('source-providers.index') : null,
            'submodules' => $this->submodules((string) $read->facts->file('.gitmodules'), $access instanceof RepositoryAccess ? $access->url : ''),
            'builds_with' => $this->buildsWith($read->facts),
            'proxy' => $type === null ? null : ProxyTrust::missing($type, $detected['fields']['framework'], $read->facts),
            'environment' => [...app(StartingEnvironment::class)->suggestion($read->facts), 'horizon' => AppDatabaseChoice::horizon($read->facts)],
        ]);
    }

    /**
     * @return array{tool: string, lockfile: ?string}|null
     */
    private function buildsWith(RepositoryFacts $facts): ?array
    {
        $tooling = JsTooling::for(new Application(['type' => ApplicationType::Static]), $facts);

        return $tooling === null || !$tooling->build ? null : ['tool' => self::TOOLS[$tooling->manager] ?? $tooling->manager, 'lockfile' => JsTooling::lockfileFor($facts)];
    }

    /**
     * @return list<array{path: string, source: string, refused: ?string}>
     */
    private function submodules(string $file, string $parent): array
    {
        return array_map(function (array $entry) use ($parent): array {
            try {
                return ['path' => $entry['path'], 'source' => Submodules::display(Submodules::resolve($entry['url'], $parent, $entry['path'])), 'refused' => null];
            } catch (SubmoduleRefused $refused) {
                return ['path' => $entry['path'], 'source' => $entry['url'], 'refused' => $refused->getMessage()];
            }
        }, Submodules::fromFile($file));
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function setupAccess(User $user, Server $server, array $validated): ?RepositoryAccess
    {
        $id = $validated['application_id'] ?? null;
        $application = is_string($id) ? Application::query()->where('server_id', $server->getKey())->whereNotNull('deploy_key_public')->find($id) : null;

        if (!$application instanceof Application || !$user->can('update', $application)) {
            return null;
        }

        if ($application->source_provider_id === null) {
            $url = (string) ($validated['repository_url'] ?? '');

            return str_starts_with($url, 'git@') ? RepositoryAccess::forSetup($application, $url) : null;
        }

        $connection = $application->sourceProvider;
        $same = (string) $application->source_provider_id === (string) ($validated['source_provider_id'] ?? '')
            && (string) $application->repository_id === (string) ($validated['repository_id'] ?? '');

        return $same && $connection !== null && $application->repository_key_id !== null && in_array($connection->type, LinkRepository::TYPES, true) ? RepositoryAccess::linkedForSetup($application, $connection) : null;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function access(User $user, Server $server, array $validated): RepositoryAccess|string|null
    {
        $repositoryId = $validated['repository_id'] ?? null;

        if (is_string($repositoryId) && $repositoryId !== '') {
            $connection = SourceProvider::query()
                ->where('team_id', $server->team_id)
                ->whereIn('type', [SourceProviderType::GitHubApp->value, SourceProviderType::GitLab->value, SourceProviderType::Bitbucket->value])
                ->find($validated['source_provider_id'] ?? null);
            $label = $connection instanceof SourceProvider ? $connection->type->label() : 'GitHub';

            if (!$connection instanceof SourceProvider || !$connection->connected() || $server->team === null || !$connection->usableBy($user, $server->team)) {
                return "That {$label} connection isn't available. Pick another one, or connect {$label} again in Git settings.";
            }

            if ($connection->type !== SourceProviderType::GitHubApp) {
                try {
                    $repository = app(OAuthRepositoryCatalog::class)->find($connection, $repositoryId);
                } catch (GitProviderException) {
                    return OAuthRepositoryCatalog::unreachable($connection);
                }

                return $repository === null ? OAuthRepositoryCatalog::notVisible($connection) : RepositoryAccess::oauth($connection, $repository['id'], $repository['full_name'], $repository['ssh_url']);
            }

            try {
                $repository = app(RepositoryCatalog::class)->find($connection, $repositoryId);
            } catch (GitProviderException) {
                return RepositoryCatalog::UNREACHABLE;
            }

            return $repository === null ? RepositoryCatalog::NOT_VISIBLE : RepositoryAccess::github($connection, (string) $repository['id'], (string) $repository['full_name']);
        }

        $url = (string) ($validated['repository_url'] ?? '');

        return str_starts_with($url, 'https://') ? RepositoryAccess::public($url) : null;
    }
}
