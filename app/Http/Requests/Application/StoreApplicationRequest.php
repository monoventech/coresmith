<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Requests\Application;

use App\Enums\Ability;
use App\Enums\ApplicationType;
use App\Enums\SourceProviderType;
use App\Exceptions\GitHubInstallationException;
use App\Exceptions\GitHubLinkProofException;
use App\Exceptions\GitProviderException;
use App\Models\Application;
use App\Models\Server;
use App\Models\SourceProvider;
use App\Rules\AppAddressName;
use App\Rules\DomainAvailable;
use App\Rules\FillableProject;
use App\Services\Database\AppDatabaseChoice;
use App\Services\Database\DjangoSqlite;
use App\Services\Database\RailsDatabases;
use App\Services\Detection\DetectionStore;
use App\Services\Detection\RepositoryAccess;
use App\Services\Detection\RepositoryRead;
use App\Services\Detection\StackChecks;
use App\Services\Git\GitHub\GitHubApps;
use App\Services\Git\GitHub\LinkProof;
use App\Services\Git\GitHub\RepositoryCatalog;
use App\Services\Git\OAuthRepositoryCatalog;
use App\Services\Git\RefusalReason;
use App\Services\Git\Repository;
use App\Services\Projects\AppTags;
use App\Services\Runtime\Catalog;
use App\Services\Runtime\RuntimeLifecycle;
use App\Services\SafeName;
use App\Stacks\GoTooling;
use App\Stacks\RustFrameworks;
use App\Stacks\RustTooling;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreApplicationRequest extends FormRequest
{
    private const CONNECTION_UNAVAILABLE = "That GitHub connection isn't available. Pick another one, or connect GitHub again in Git settings.";

    private const CONNECTION_SUSPENDED = 'GitHub has suspended this installation. Unsuspend it on GitHub to deploy again.';

    private const APP_GONE = 'That GitHub connection was made through an app Coresmith no longer has. Pick another one, or connect GitHub again in Git settings.';

    private const REPOSITORY_NOT_PICKED = 'Pick a repository from the list.';

    private const OAUTH_TYPES = [SourceProviderType::GitLab->value, SourceProviderType::Bitbucket->value];

    private ?SourceProvider $connection = null;

    private ?SourceProvider $oauthConnection = null;

    /**
     * @var array{id: string, full_name: string, ssh_url: string, default_branch: string, private: bool}|null
     */
    private ?array $oauthRepository = null;

    /** @var array<string, mixed>|null */
    protected ?array $repository = null;

    private ?RepositoryRead $checked = null;

    public function authorize(): bool
    {
        $server = $this->route('server');

        return $server instanceof Server
            && $this->user()->can('view', $server)
            && $this->user()->hasTeamAbility($server->team, Ability::CreateApplication);
    }

    /**
     * @return array<string, mixed>
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('tags')) {
            $this->merge(['tags' => AppTags::normalize($this->input('tags'))]);
        }

        if ($this->has('domain')) {
            $this->merge(['domain' => DomainAvailable::normalize($this->input('domain'))]);
        }
    }

    public function rules(): array
    {
        $server = $this->route('server');

        return [
            'name' => ['required', 'string', 'max:255', ...($this->filled('domain') ? [] : [new AppAddressName($server?->team)])],
            'type' => ['required', Rule::enum(ApplicationType::class)],
            'js_runtime' => ['nullable', Rule::in(['bun', 'node', 'deno'])],
            'framework' => ['nullable', 'string', 'max:64'],
            'domain' => ['nullable', 'string', 'max:253', 'regex:' . SafeName::DOMAIN_PATTERN, new DomainAvailable((new Application)->forceFill(['server_id' => $this->route('server')?->getKey(), 'team_id' => $this->route('server')?->team_id]))],
            'redirect_twin' => ['nullable', 'boolean'],
            'repository_url' => ['nullable', 'string', 'max:2048', 'regex:' . SafeName::GIT_URL_PATTERN],
            'source_provider_id' => ['nullable', 'required_with:repository_id', 'string', Rule::exists('source_providers', 'id')->where('team_id', $server->team_id)->whereIn('type', [SourceProviderType::GitHubApp->value, ...self::OAUTH_TYPES])->whereNull('deleted_at')],
            'repository_id' => ['nullable', 'required_with:source_provider_id', 'string', 'regex:/^(?:' . Repository::ID_PATTERN . ')\\z/'],
            'repository_branch' => ['required', 'string', 'max:255', 'regex:' . SafeName::BRANCH_PATTERN],
            'runtime_version' => ['nullable', 'string', Rule::in($this->runtimeChoices())],
            'acknowledge_eol' => ['boolean'],
            'directory' => ['required', 'string', 'max:255', 'regex:' . SafeName::RELATIVE_PATH_PATTERN],
            'web_directory' => [Rule::excludeIf(fn(): bool => !$this->servesFiles()), 'required', 'string', 'max:255', 'regex:' . SafeName::RELATIVE_PATH_PATTERN],
            'main_package' => [Rule::excludeIf(fn(): bool => !in_array($this->input('type'), [ApplicationType::Go->value, ApplicationType::Rust->value], true) || ($this->input('type') === ApplicationType::Rust->value && !RustFrameworks::binary((string) $this->input('framework')))), 'required', 'string', 'max:200', 'regex:' . ($this->input('type') === ApplicationType::Rust->value ? RustTooling::NAME : GoTooling::PACKAGE)],
            'app_size' => ['required', Rule::in(['small', 'medium', 'large', 'custom'])],
            'run_migrations' => ['boolean'],
            'project_id' => ['nullable', 'string', new FillableProject($server?->team, $this->user())],
            ...AppTags::rules(),
            'detection' => ['nullable', 'string', 'max:64'],
            'database' => ['nullable', 'string', 'regex:' . AppDatabaseChoice::DATABASE],
            'redis' => ['nullable', 'string', 'regex:' . AppDatabaseChoice::REDIS],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...AppTags::messages(),
            'domain.regex' => 'Enter a valid domain name, for example app.example.com.',
            'repository_branch.regex' => 'That is not a branch name Git accepts. Use something like main or release/2.0.',
            'directory.regex' => 'Use a folder inside the repository, like / or apps/web.',
            'web_directory.regex' => 'Use a folder inside the app, like /public or dist.',
            ...($this->input('type') === ApplicationType::Rust->value ? [
                'main_package.required' => 'Pick the binary that answers web requests.',
                'main_package.regex' => 'Use the name of a binary Cargo builds, like server.',
            ] : [
                'main_package.required' => 'Pick the package that answers web requests.',
                'main_package.regex' => 'Use the folder of a package in the module, like cmd/server, or a dot for the module root.',
            ]),
            'repository_url.regex' => 'Use an https:// URL for public repositories, or git@host:owner/repo.git for private ones.',
            'source_provider_id.required_with' => self::CONNECTION_UNAVAILABLE,
            'source_provider_id.string' => self::CONNECTION_UNAVAILABLE,
            'source_provider_id.exists' => self::CONNECTION_UNAVAILABLE,
            'repository_id.required_with' => self::REPOSITORY_NOT_PICKED,
            'repository_id.string' => self::REPOSITORY_NOT_PICKED,
            'repository_id.regex' => self::REPOSITORY_NOT_PICKED,
        ];
    }

    public function runtime(): ?string
    {
        $type = $this->input('type');
        $js = $this->input('js_runtime');

        return ApplicationType::tryFrom(is_string($type) ? $type : '')?->runtime(is_string($js) ? $js : null);
    }

    public function runtimePin(): ?string
    {
        $pin = $this->input('runtime_version');

        return is_string($pin) && $pin !== '' && $this->runtime() !== null ? $pin : null;
    }

    public function isEndOfLife(string $runtime, string $pin): bool
    {
        return app(RuntimeLifecycle::class)->status($runtime, $pin)->isEol();
    }

    public function githubConnection(): ?SourceProvider
    {
        $id = $this->input('source_provider_id');
        $server = $this->route('server');

        if (!is_string($id) || $id === '' || !$server instanceof Server) {
            return null;
        }

        return $this->connection ??= SourceProvider::query()
            ->where('team_id', $server->team_id)
            ->where('type', SourceProviderType::GitHubApp->value)
            ->find($id);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function githubRepository(): ?array
    {
        return $this->repository;
    }

    public function oauthConnection(): ?SourceProvider
    {
        $id = $this->input('source_provider_id');
        $server = $this->route('server');

        if (!is_string($id) || $id === '' || !$server instanceof Server) {
            return null;
        }

        return $this->oauthConnection ??= SourceProvider::query()
            ->where('team_id', $server->team_id)
            ->whereIn('type', self::OAUTH_TYPES)
            ->find($id);
    }

    /**
     * @return array{id: string, full_name: string, ssh_url: string, default_branch: string, private: bool}|null
     */
    public function oauthRepository(): ?array
    {
        return $this->oauthRepository;
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $runtime = $this->runtime();
                $pin = $this->runtimePin();

                if ($runtime === null || $pin === null || $this->boolean('acknowledge_eol') || $validator->errors()->has('runtime_version')) {
                    return;
                }

                if ($this->isEndOfLife($runtime, $pin)) {
                    $validator->errors()->add('runtime_version', app(Catalog::class)->label($runtime) . " {$pin} no longer gets security fixes. Confirm you want it, or pick another version.");
                }
            },
            function (Validator $validator): void {
                $this->resolveRepository($validator);
            },
            function (Validator $validator): void {
                $this->checkStack($validator);
            },
            function (Validator $validator): void {
                $this->checkDatabases($validator);
            },
        ];
    }

    private function checkDatabases(Validator $validator): void
    {
        $server = $this->route('server');

        if (!$server instanceof Server || $validator->errors()->hasAny(['database', 'redis'])) {
            return;
        }

        foreach (app(AppDatabaseChoice::class)->problems($server, $this->user(), $this->databaseChoice(), $this->redisChoice()) as $field => $message) {
            $validator->errors()->add($field, $message);
        }

        if ($validator->errors()->isEmpty() && $this->databaseChoice() === 'sqlite' && strtolower((string) $this->input('framework')) === 'django' && DjangoSqlite::file($this->checked?->facts) === null && $this->keptSqliteFile() === null) {
            $validator->errors()->add('database', DjangoSqlite::UNKNOWN);
        }

        $refusal = $this->databaseChoice() === 'sqlite' && strtolower((string) $this->input('framework')) === 'rails' ? (RailsDatabases::fromFacts($this->checked?->facts) ?? $this->storedRailsDatabases())?->sqliteRefusal() : null;

        if ($validator->errors()->isEmpty() && $refusal !== null) {
            $validator->errors()->add('database', $refusal);
        }
    }

    protected function storedRailsDatabases(): ?RailsDatabases
    {
        return null;
    }

    protected function keptSqliteFile(): ?string
    {
        return null;
    }

    public function databaseChoice(): ?string
    {
        $choice = $this->input('database');

        return is_string($choice) ? $choice : null;
    }

    public function redisChoice(): ?string
    {
        $choice = $this->input('redis');

        return is_string($choice) ? $choice : null;
    }

    public function checkedRead(): ?RepositoryRead
    {
        return $this->checked;
    }

    public function hasRepository(): bool
    {
        return $this->repositoryKey() !== null;
    }

    private function checkStack(Validator $validator): void
    {
        $server = $this->route('server');
        $repository = $this->repositoryKey();

        if ($validator->errors()->isNotEmpty() || !$server instanceof Server || $repository === null) {
            return;
        }

        $read = app(DetectionStore::class)->find($this->input('detection'), $this->user(), $server, $repository, (string) $this->input('repository_branch'), (string) $this->input('directory', '/'));
        $field = $this->repository === null && $this->oauthRepository === null ? 'repository_url' : 'repository_id';

        if ($read === null) {
            return;
        }

        if ($read->facts === null) {
            if ($read->definitive) {
                $validator->errors()->add($field, (string) $read->failure);
            }

            return;
        }

        $runtime = $this->runtime();
        $current = $this->route('application');
        $choice = new Application([
            'type' => $this->input('type'),
            'framework' => $this->input('framework'),
            'js_runtime' => $this->input('js_runtime'),
            'domain' => $this->input('domain'),
            'directory' => $this->input('directory', '/'),
            'web_directory' => $this->input('web_directory'),
            'main_package' => $this->input('main_package'),
            'runtime_pins' => $runtime === null ? null : ($current instanceof Application ? $current : new Application)->pinsWith($runtime, $this->runtimePin()),
        ]);

        $blockers = app(StackChecks::class)->blockers($choice, $read->facts, fn(string $runtime): array => $read->installed($runtime), extensions: fn(string $version): ?array => $read->extensions($version), arch: $read->arch);

        foreach ($blockers as $blocker) {
            $validator->errors()->add($blocker->field === 'repository' ? $field : $blocker->field, trim($blocker->reason . ' ' . $blocker->fix));
        }

        $this->checked = $blockers === [] ? $read : null;
    }

    private function repositoryKey(): ?string
    {
        $connection = $this->githubConnection();

        if ($connection !== null && $this->repository !== null) {
            return RepositoryAccess::keyFor($connection, (string) $this->repository['id']);
        }

        if ($this->oauthConnection !== null && $this->oauthRepository !== null) {
            return RepositoryAccess::keyFor($this->oauthConnection, $this->oauthRepository['id']);
        }

        $url = $this->input('repository_url');

        return is_string($url) && $url !== '' ? $url : null;
    }

    protected function resolveRepository(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['source_provider_id', 'repository_id'])) {
            return;
        }

        $connection = $this->githubConnection();

        if ($connection === null) {
            $this->resolveOAuthRepository($validator);

            return;
        }

        $server = $this->route('server');

        if (!$server instanceof Server || $server->team === null || !$connection->usableBy($this->user(), $server->team)) {
            $validator->errors()->add('source_provider_id', self::CONNECTION_UNAVAILABLE);

            return;
        }

        if (!$connection->connected()) {
            $validator->errors()->add('source_provider_id', $connection->suspended_at === null ? self::CONNECTION_UNAVAILABLE : self::CONNECTION_SUSPENDED);

            return;
        }

        if (app(GitHubApps::class)->for($connection) === null) {
            $validator->errors()->add('source_provider_id', self::APP_GONE);

            return;
        }

        try {
            $repository = app(RepositoryCatalog::class)->find($connection, $this->string('repository_id')->value());
        } catch (GitProviderException $refusal) {
            $validator->errors()->add(...$this->refusal($connection, $refusal));

            return;
        }

        if ($repository === null) {
            $validator->errors()->add('repository_id', RepositoryCatalog::NOT_VISIBLE);

            return;
        }

        try {
            app(LinkProof::class)->check($connection, (string) $repository['full_name']);
        } catch (GitHubLinkProofException $refusal) {
            $validator->errors()->add('repository_id', $refusal->getMessage());

            return;
        } catch (GitProviderException $refusal) {
            $validator->errors()->add(...$this->refusal($connection, $refusal));

            return;
        }

        $this->repository = $repository;
    }

    private function resolveOAuthRepository(Validator $validator): void
    {
        $connection = $this->oauthConnection();
        $server = $this->route('server');

        if ($connection === null) {
            return;
        }

        if (!$server instanceof Server || $server->team === null || !$connection->usableBy($this->user(), $server->team) || !$connection->connected()) {
            $validator->errors()->add('source_provider_id', OAuthRepositoryCatalog::unavailable($connection));

            return;
        }

        try {
            $repository = app(OAuthRepositoryCatalog::class)->find($connection, $this->string('repository_id')->value());
        } catch (GitProviderException) {
            $validator->errors()->add('repository_id', OAuthRepositoryCatalog::unreachable($connection));

            return;
        }

        if ($repository === null) {
            $validator->errors()->add('repository_id', OAuthRepositoryCatalog::notVisible($connection));

            return;
        }

        $this->oauthRepository = $repository;
    }

    /**
     * @return array{string, string}
     */
    private function refusal(SourceProvider $connection, GitProviderException $refusal): array
    {
        $installation = $refusal instanceof GitHubInstallationException ? $refusal : null;

        $connection->markRefused($refusal);

        return match ($installation?->kind) {
            GitHubInstallationException::UNINSTALLED => ['source_provider_id', "Coresmith's GitHub app is no longer installed on {$connection->name}. Pick another connection, or connect GitHub again in Git settings."],
            GitHubInstallationException::SUSPENDED => ['source_provider_id', self::CONNECTION_SUSPENDED],
            GitHubInstallationException::REPOSITORY => ['repository_id', RepositoryCatalog::NOT_VISIBLE],
            GitHubInstallationException::REFUSED => ['source_provider_id', "GitHub would not give Coresmith a token for {$connection->name}. It said: " . RefusalReason::sentence((string) $installation?->reason) . ' Fix that on GitHub, then try again.'],
            default => ['repository_id', RepositoryCatalog::UNREACHABLE],
        };
    }

    /**
     * @return list<string>
     */
    private function runtimeChoices(): array
    {
        $runtime = $this->runtime();
        $current = $this->route('application');
        $pin = $current instanceof Application && $runtime !== null ? $current->pin($runtime) : null;

        return $runtime === null ? [] : [...app(Catalog::class)->choices($runtime), ...($pin === null ? [] : [$pin])];
    }

    protected function servesFiles(): bool
    {
        $type = ApplicationType::tryFrom((string) $this->input('type'));

        return $type === null || $type->language()->route(new Application(['type' => $type, 'framework' => (string) $this->input('framework')]))->servesFiles();
    }
}
