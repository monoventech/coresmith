<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Moves;

use App\Enums\ApplicationStatus;
use App\Enums\ApplicationType;
use App\Enums\CloudProviderType;
use App\Enums\DatabaseAccess;
use App\Enums\DatabaseType;
use App\Enums\Edition;
use App\Enums\PackageSource;
use App\Enums\PoolMode;
use App\Enums\ServiceKind;
use App\Enums\SourceProviderType;
use App\Http\Requests\Database\TestCopyRequest;
use App\Http\Requests\Service\ServiceRequest;
use App\Models\DatabasePool;
use App\Models\DatabaseReplica;
use App\Models\DatabaseUser;
use App\Models\SavedQuery;
use App\Models\Service;
use App\Services\Database\EngineUpgrade;
use App\Services\Database\S3DestinationInput;
use App\Services\Database\TestCopies\HiddenColumn;
use App\Services\Database\TestCopies\TestCopies;
use App\Services\Network\OwnAddress;
use App\Services\Network\PublicAddress;
use App\Services\Runtime\AsdfManager;
use App\Services\SafeName;
use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use phpseclib3\Crypt\PublicKeyLoader;
use Throwable;

final class MoveChecks
{
    public const LIMIT = 10;

    public const TEAMMATES = 50;

    private const FINGERPRINT = '/^SHA256:[A-Za-z0-9+\/]{43}$/D';

    private const PART = "Part of the team in the file isn't valid. Download the move file again.";

    public function __construct(private readonly OwnAddress $own) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    public function problems(array $payload): array
    {
        $cloud = Edition::current()->isCloud();
        $servers = $this->records($payload, 'servers');
        $applications = $this->records($payload, 'applications');
        $refs = [
            'servers' => $this->refs($servers),
            'applications' => $this->refs($applications),
            'projects' => $this->refs($this->records($payload, 'projects')),
            'cloud_providers' => $this->refs($this->records($payload, 'cloud_providers')),
            'source_providers' => $this->refs($this->records($payload, 'source_providers')),
        ];

        $problems = [
            $this->passes(['team' => $payload['team'] ?? null], ['team' => ['required', 'array'], 'team.name' => ['required', 'string', 'max:255']]) ? null : self::PART,
            $cloud && count($this->records($payload, 'members')) > self::TEAMMATES ? 'This team has more than ' . self::TEAMMATES . ' teammates to invite. Move it with fewer, then invite the rest here.' : null,
            ...array_map(fn(array $server): ?string => $this->server($server, $refs, $cloud), $servers),
            ...array_map(fn(array $application): ?string => $this->passes($application, $this->applicationRules($refs)) ? null : $this->named($application['name'] ?? null, 'An app') . "'s settings in the file aren't valid. Download the move file again.", $applications),
            ...array_map(fn(array $database): ?string => $this->passes($database, $this->databaseRules($refs)) ? null : 'The ' . $this->named($database['name'] ?? null, 'moved') . " database's settings in the file aren't valid. Download the move file again.", $this->records($payload, 'databases')),
            ...array_map(fn(array $replica): ?string => $this->passes($replica, $this->replicaRules($refs, $replica)) ? null : "A replica's settings in the file aren't valid. Download the move file again.", $this->records($payload, 'replicas')),
            ...array_map(fn(array $service): ?string => $this->passes($service, $this->serviceRules($refs, $service)) ? null : $this->named($service['name'] ?? null, 'A service') . "'s settings in the file aren't valid. Download the move file again.", $this->records($payload, 'services')),
            $this->backups($payload['backup_destination'] ?? null),
            ...array_map(fn(array $record): ?string => $this->passes($record, ['ref' => ['required'], 'name' => ['required', 'string', 'max:255']]) ? null : self::PART, $this->records($payload, 'projects')),
            ...array_map(fn(array $record): ?string => $this->passes($record, ['ref' => ['required'], 'type' => ['required', Rule::enum(CloudProviderType::class)], 'name' => ['required', 'string', 'max:255'], 'api_token' => ['required', 'string']]) ? null : self::PART, $this->records($payload, 'cloud_providers')),
            ...array_map(fn(array $record): ?string => $this->passes($record, ['ref' => ['required'], 'custom_host' => ['nullable', 'string', $this->domain(...)]]) ? null : self::PART, $this->known($this->records($payload, 'source_providers'), 'type', SourceProviderType::class)),
            ...array_map(fn(array $record): ?string => $this->passes($record, ['application' => ['required', Rule::in($refs['applications'])], 'secret' => ['required', 'string', 'max:255'], 'provider' => ['required', 'string', 'max:32']]) ? null : self::PART, $this->records($payload, 'webhook_endpoints')),
            ...array_map(fn(array $record): ?string => $this->passes($record, $this->packageRules($refs)) ? null : self::PART, $this->known($this->records($payload, 'package_credentials'), 'source', PackageSource::class)),
        ];

        return array_slice(array_values(array_filter($problems, fn(?string $problem): bool => $problem !== null)), 0, self::LIMIT);
    }

    /**
     * @param  array<string, mixed>  $server
     * @param  array<string, list<string>>  $refs
     */
    private function server(array $server, array $refs, bool $cloud): ?string
    {
        $name = $this->named($server['name'] ?? null, 'A server');
        $rules = [
            'ref' => ['required'],
            'name' => ['required', 'string', 'max:255'],
            'ip_address' => ['required', 'ip'],
            'ssh_port' => ['required', 'integer', 'between:1,65535'],
            'ssh_user' => ['required', 'string', 'regex:' . SafeName::SYSTEM_USER_PATTERN],
            'ssh_private_key' => ['required', 'string', $this->privateKey(...)],
            'ssh_public_key' => ['required', 'string'],
            'host_key_fingerprint' => ['required', 'string', 'regex:' . self::FINGERPRINT],
            'cloud_provider' => ['nullable', Rule::in($refs['cloud_providers'])],
            'tags' => ['nullable', 'array'],
            'installed_runtimes' => ['nullable', 'array'],
            'meta' => ['nullable', 'array'],
            'meta.runtime_user' => ['nullable', Rule::in([AsdfManager::CORESMITH_HOST_USER])],
            'engines' => ['nullable', 'array'],
            'engines.*.type' => ['required', 'distinct', Rule::in([DatabaseType::Postgresql->value, DatabaseType::Mysql->value])],
            'engines.*.memory_mb' => ['nullable', 'integer', 'between:1,100000000'],
            'engines.*.max_connections' => ['nullable', 'integer', 'between:1,100000'],
            'engines.*.starts_on' => ['nullable', 'integer', 'between:1,999'],
            'engines.*.version' => ['nullable', 'string', 'regex:/^\d{1,3}(\.\d{1,3}){0,2}$/D'],
            'engines.*.suggested' => ['nullable', 'boolean'],
            'engines.*.restarts_itself' => ['nullable', 'boolean'],
            'engines.*.isolated' => ['nullable', 'boolean'],
            'engines.*.upgrade' => ['nullable', 'array'],
            'engines.*.upgrade.state' => ['required_with:engines.*.upgrade', Rule::in([EngineUpgrade::DONE, EngineUpgrade::FAILED])],
            'engines.*.upgrade.from' => ['nullable', 'integer', 'between:1,999'],
            'engines.*.upgrade.to' => ['nullable', 'integer', 'between:1,999'],
            'engines.*.upgrade.kept' => ['nullable', 'integer', 'between:1,999'],
            'engines.*.upgrade.kept_until' => ['nullable', 'date'],
            'engines.*.upgrade.back' => ['nullable', 'boolean'],
        ];

        if (!$this->passes($server, $rules)) {
            return "{$name}'s connection details in the file aren't valid. Download the move file again.";
        }

        $address = (string) $server['ip_address'];

        if ($cloud && (!PublicAddress::is($address) || $this->own->is($address))) {
            return "{$name} is at {$address}, which Coresmith Cloud can't reach. Give it a public address before you move the team.";
        }

        return null;
    }

    /**
     * @param  array<string, list<string>>  $refs
     * @return array<string, list<mixed>>
     */
    private function applicationRules(array $refs): array
    {
        return [
            'ref' => ['required'],
            'server' => ['required', Rule::in($refs['servers'])],
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'regex:' . SafeName::SLUG_PATTERN],
            'system_user' => ['required', 'string', 'regex:' . SafeName::SYSTEM_USER_PATTERN],
            'type' => ['required', Rule::enum(ApplicationType::class)],
            'status' => ['nullable', Rule::enum(ApplicationStatus::class)],
            'domain' => ['nullable', 'string', $this->domain(...)],
            'additional_domains' => ['nullable', 'array'],
            'additional_domains.*' => ['string', $this->domain(...)],
            'base_port' => ['nullable', 'integer', 'between:1,65535'],
            'source_provider' => ['nullable', Rule::in($refs['source_providers'])],
            'project' => ['nullable', Rule::in($refs['projects'])],
            'tags' => ['nullable', 'array'],
        ];
    }

    /**
     * @param  array<string, list<string>>  $refs
     * @return array<string, list<mixed>>
     */
    private function databaseRules(array $refs): array
    {
        return [
            'server' => ['required', Rule::in($refs['servers'])],
            'type' => ['required', Rule::enum(DatabaseType::class)->only(DatabaseType::servers())],
            'name' => ['required', 'string', 'regex:' . SafeName::DATABASE_PATTERN],
            'db_user' => ['nullable', 'string', 'regex:' . SafeName::DATABASE_PATTERN],
            'port' => ['nullable', 'integer', 'between:1,65535'],
            'project' => ['nullable', Rule::in($refs['projects'])],
            'users' => ['sometimes', 'array', 'max:' . DatabaseUser::MOST],
            'users.*.name' => ['required', 'string', 'regex:' . SafeName::DATABASE_PATTERN, 'max:32'],
            'users.*.access' => ['required', Rule::enum(DatabaseAccess::class)],
            'users.*.password' => ['required', 'string', 'max:255'],
            'queries' => ['sometimes', 'array', 'max:' . SavedQuery::MOST, fn(string $attribute, mixed $queries, Closure $fail) => SavedQuery::namedApart(array_column(array_filter((array) $queries, is_array(...)), 'name')) || $fail('Two saved queries have one name.')],
            'queries.*.name' => ['required', 'string', 'max:' . SavedQuery::LONGEST_NAME],
            'queries.*.sql' => ['required', 'string', 'max:' . SavedQuery::LONGEST],
            'pool' => ['nullable', 'array'],
            'pool.mode' => ['required_with:pool', Rule::enum(PoolMode::class)],
            'pool.size' => ['required_with:pool', 'integer', 'between:1,10000'],
            'pool.state' => ['required_with:pool', Rule::in(DatabasePool::RUNNING)],
            'pool.switched_at' => ['nullable', 'date'],
            'ref' => ['nullable', 'string', 'max:64'],
            'branch' => ['nullable', 'array'],
            'branch.of' => ['required_with:branch', 'string', 'max:64'],
            'branch.of_name' => ['required_with:branch', 'string', 'regex:' . SafeName::DATABASE_PATTERN],
            'branch.from' => ['nullable', Rule::in(TestCopies::SOURCES)],
            'branch.hides' => ['sometimes', 'array', 'max:' . TestCopyRequest::MOST_HIDDEN],
            'branch.hides.*.schema' => ['nullable', 'string', 'max:63'],
            'branch.hides.*.table' => ['required', 'string', 'max:64'],
            'branch.hides.*.column' => ['required', 'string', 'max:64'],
            'branch.hides.*.as' => ['required', Rule::in(HiddenColumn::KINDS)],
            'branch.filling' => ['nullable', 'boolean'],
            'branch.made_at' => ['nullable', 'date'],
            'branch.refreshed_at' => ['nullable', 'date'],
        ];
    }

    /**
     * @param  array<string, list<string>>  $refs
     * @param  array<string, mixed>  $replica
     * @return array<string, list<mixed>>
     */
    private function replicaRules(array $refs, array $replica): array
    {
        return [
            'server' => ['required', Rule::in($refs['servers'])],
            'replica_server' => ['required', Rule::in($refs['servers']), Rule::notIn([$replica['server'] ?? null])],
            'type' => ['required', Rule::in([DatabaseType::Postgresql->value, DatabaseType::Mysql->value])],
            'state' => ['required', Rule::in([DatabaseReplica::FOLLOWING, DatabaseReplica::RETURNING, DatabaseReplica::FAILED, DatabaseReplica::LEFT])],
            'password' => ['nullable', 'string', 'regex:' . DatabaseReplica::PASSWORD],
            'major' => ['nullable', 'integer', 'between:1,9999'],
            'bytes' => ['nullable', 'integer', 'min:0'],
            'copied_at' => ['nullable', 'date'],
            'switched_at' => ['nullable', 'date'],
        ];
    }

    /**
     * @param  array<string, list<string>>  $refs
     * @param  array<string, mixed>  $service
     * @return array<string, list<mixed>>
     */
    private function serviceRules(array $refs, array $service): array
    {
        $slug = is_string($service['slug'] ?? null) ? $service['slug'] : '';

        return [
            'server' => ['required', Rule::in($refs['servers'])],
            'name' => ['required', 'string', 'max:60'],
            'slug' => ['required', 'string', 'max:' . Service::MAX_SLUG_LENGTH, 'regex:' . SafeName::SLUG_PATTERN],
            'system_user' => ['required', Rule::in([Service::USER_PREFIX . $slug])],
            'marker' => ['required', 'ulid'],
            'created_at' => ['required', 'date'],
            'kind' => ['required', Rule::enum(ServiceKind::class)],
            'command' => ['required', 'string', 'max:' . ServiceRequest::COMMAND_LENGTH],
            'folder' => ['nullable', 'string', 'regex:' . SafeName::RELATIVE_PATH_PATTERN],
            'variables' => ['nullable', 'string', 'max:65535'],
            'memory_mb' => ['required', 'integer', 'min:1'],
            'local_network' => ['nullable', 'boolean'],
            'wanted' => ['nullable', 'boolean'],
            'awaits_sign_in' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @param  array<string, list<string>>  $refs
     * @return array<string, list<mixed>>
     */
    private function packageRules(array $refs): array
    {
        return [
            'target' => ['required', 'string', 'max:255'],
            'scope' => ['nullable', 'string', 'max:214'],
            'username' => ['nullable', 'string', 'max:255', 'regex:/^\S+\z/D'],
            'secret' => ['required', 'string', 'max:4096', 'regex:/^\S+\z/D'],
            'project' => ['nullable', Rule::in($refs['projects'])],
        ];
    }

    private function backups(mixed $destination): ?string
    {
        if ($destination === null) {
            return null;
        }

        if (!is_array($destination)) {
            return self::PART;
        }

        $validator = Validator::make($destination, S3DestinationInput::rules(null), S3DestinationInput::messages());

        return $validator->fails() ? "The team's S3 backup settings in the file aren't valid. " . $validator->errors()->first() : null;
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, list<mixed>>  $rules
     */
    private function passes(array $record, array $rules): bool
    {
        return !Validator::make($record, $rules)->fails();
    }

    private function privateKey(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            PublicKeyLoader::loadPrivateKey((string) $value);
        } catch (Throwable) {
            $fail('unreadable');
        }
    }

    private function domain(string $attribute, mixed $value, Closure $fail): void
    {
        if (!SafeName::isDomain(is_string($value) ? $value : null)) {
            $fail('not a domain');
        }
    }

    private function named(mixed $name, string $fallback): string
    {
        $text = is_string($name) ? Str::of($name)->squish()->limit(60)->toString() : '';

        return $text === '' ? $fallback : $text;
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @param  class-string<\BackedEnum>  $enum
     * @return list<array<string, mixed>>
     */
    private function known(array $records, string $key, string $enum): array
    {
        return array_values(array_filter($records, fn(array $record): bool => $enum::tryFrom((string) ($record[$key] ?? '')) !== null));
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return list<string>
     */
    private function refs(array $records): array
    {
        return array_values(array_map(fn(array $record): string => (string) ($record['ref'] ?? ''), $records));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function records(array $payload, string $key): array
    {
        return array_values(array_filter(is_array($payload[$key] ?? null) ? $payload[$key] : [], 'is_array'));
    }
}
