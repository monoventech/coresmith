<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\DatabaseType;
use App\Enums\PrivilegeLevel;
use App\Enums\ServerStatus;
use App\Models\Application;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseConnections;
use App\Services\Database\NewDatabase;
use App\Services\Database\PostgresVersions;
use App\Services\Database\TestCopies\HiddenColumn;
use App\Services\Database\TestCopies\TestCopies;
use App\Services\Teams\TeamAccess;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class DatabaseApiController extends ApiController
{
    private const REDIS_USER = 'default';

    public function index(Request $request): JsonResponse
    {
        $found = app(TeamAccess::class)->databases($request->user(), $this->team($request))->orderBy('name')->orderBy('id')->paginate($this->perPage($request));

        return response()->json(['data' => $this->present($request, $found->getCollection()), 'meta' => $this->pages($found)]);
    }

    public function show(Request $request, ManagedDatabase $database): JsonResponse
    {
        $this->seenDatabase($request, $database);

        return response()->json(['data' => $this->present($request, collect([$database]))[0]]);
    }

    public function store(Request $request, NewDatabase $new): JsonResponse
    {
        $request->validate([
            'type' => ['required', Rule::enum(DatabaseType::class)->only(DatabaseType::servers())],
            'application_id' => ['required', 'string'],
            'server_id' => ['nullable', 'string'],
            'version' => ['nullable', 'integer'],
        ], [
            'type.*' => 'Use postgresql, mysql or redis.',
            'application_id.*' => 'Name the app this database is for.',
        ]);
        $type = DatabaseType::from($request->string('type')->value());
        $application = Application::query()->where('team_id', $this->team($request)->getKey())->whereKey($request->string('application_id')->lower()->value())->first();
        $server = $this->server($request, $application);
        $version = $this->version($request, $server, $type);

        $refused = $new->refusal($request->user(), $server, $application, $type);
        $refused === null || throw ValidationException::withMessages([$refused['field'] => $refused['message']]);

        try {
            $database = $new->make($application, $server, $type, PrivilegeLevel::Standard, $version);
        } catch (QueryException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['data' => $this->present($request, collect([$database]))[0]], 202);
    }

    public function connection(Request $request, ManagedDatabase $database, DatabaseConnections $connections): JsonResponse
    {
        $this->seenDatabase($request, $database);
        abort_unless($request->user()->can('viewCredentials', $database), 403, 'Your role in this team does not allow that, so no token can.');

        if ($database->status !== ManagedDatabase::READY || ($database->hasPassword() && $database->db_password === null)) {
            return response()->json(['message' => "{$database->name} isn't ready yet. Try again in a minute."], 409);
        }

        $redis = $database->type === DatabaseType::Redis;
        $password = $database->hasPassword() ? (string) $database->db_password : null;

        if ($password !== null) {
            ManagedDatabase::query()->whereKey($database->getKey())->whereNull('credentials_shown_at')->update(['credentials_shown_at' => now()]);
            activity()->performedOn($database)->causedBy($request->user())->withProperties(['token' => $request->user()->currentAccessToken()->name])->log('database_password_read');
        }

        $url = $connections->url($database, (string) $database->host, (string) $database->port);

        return response()->json(['data' => [
            'host' => (string) $database->host,
            'port' => (int) $database->port,
            'database' => $redis ? null : $database->name,
            'user' => $redis ? ($password === null ? null : self::REDIS_USER) : $database->db_user,
            'password' => $password,
            'url' => $redis ? Str::replaceFirst('redis://:', 'redis://' . self::REDIS_USER . ':', $url) : $url,
        ]]);
    }

    private function version(Request $request, Server $server, DatabaseType $type): ?int
    {
        if ($type !== DatabaseType::Postgresql || !$request->filled('version')) {
            return null;
        }

        $wanted = $request->integer('version');
        $offered = PostgresVersions::toStartOn($server);

        if (in_array($wanted, $offered, true)) {
            return $wanted;
        }

        $engine = DatabaseEngine::query()->where('server_id', $server->getKey())->where('type', DatabaseType::Postgresql)->first();
        $runs = $offered === [] ? PostgresVersions::major($engine?->version) ?? ($engine?->starts_on === null ? PostgresVersions::usualOn($server) : (int) $engine->starts_on) : null;

        if ($runs === $wanted) {
            return null;
        }

        throw ValidationException::withMessages(['version' => $runs === null
            ? "{$server->name} can't start on that version."
            : "{$server->name} already runs PostgreSQL {$runs}, so a new database there uses {$runs}. Leave version out, or pick another server."]);
    }

    private function server(Request $request, ?Application $application): Server
    {
        $server = $request->filled('server_id') ? Server::query()->where('team_id', $this->team($request)->getKey())->whereKey($request->string('server_id')->lower()->value())->first() : $application?->server;

        if ($server === null || !$request->user()->can('view', $server)) {
            throw ValidationException::withMessages($request->filled('server_id') ? ['server_id' => 'Pick one of your servers.'] : ['application_id' => 'Pick an app you can change.']);
        }

        return $server->status === ServerStatus::Active ? $server : throw ValidationException::withMessages(['server_id' => "{$server->name} isn't ready yet."]);
    }

    /**
     * @param  list<string>  $sources
     * @return array{of: string|null, of_name: string, hides: list<array{schema: string|null, table: string, column: string, as: string}>, state: string, error: string|null, made_at: string|null, refreshed_at: string|null}
     */
    private function testCopy(ManagedDatabase $copy, array $sources): array
    {
        $branch = (array) $copy->branch;
        $restore = (array) $copy->restore;
        $state = match (true) {
            ($restore['state'] ?? null) === 'running' => 'filling',
            ($restore['state'] ?? null) === 'failed' || ($branch['filling'] ?? false) === true => 'failed',
            default => 'ready',
        };

        return [
            'of' => in_array($branch['of'], $sources, true) ? (string) $branch['of'] : null,
            'of_name' => (string) ($branch['of_name'] ?? ''),
            'hides' => array_map(fn(HiddenColumn $hide): array => $hide->toArray(), app(TestCopies::class)->hides($copy)),
            'state' => $state,
            'error' => $state !== 'failed' ? null : (is_string($restore['error'] ?? null) ? $restore['error'] : TestCopies::stuck($copy)),
            'made_at' => is_string($branch['made_at'] ?? null) ? $branch['made_at'] : null,
            'refreshed_at' => is_string($branch['refreshed_at'] ?? null) ? $branch['refreshed_at'] : null,
        ];
    }

    /**
     * @param  Collection<int, ManagedDatabase>  $databases
     * @return list<array<string, mixed>>
     */
    private function present(Request $request, Collection $databases): array
    {
        $databases = ManagedDatabase::query()->getModel()->newCollection($databases->all())->load(['server', 'applications']);
        $stopped = DatabaseEngine::stoppedOn($databases->pluck('server_id'));
        $seen = app(TeamAccess::class)->applications($request->user(), $this->team($request))->whereIn('applications.id', $databases->flatMap(fn(ManagedDatabase $database): array => $database->applications->modelKeys()))->pluck('applications.id')->all();
        $sources = app(TeamAccess::class)->databases($request->user(), $this->team($request))->whereIn('databases.id', $databases->filter(fn(ManagedDatabase $database): bool => $database->isTestCopy())->map(fn(ManagedDatabase $database): string => (string) $database->branch['of']))->pluck('databases.id')->all();

        return $databases->map(fn(ManagedDatabase $database): array => [
            'id' => $database->id,
            'name' => $database->name,
            'type' => $database->type?->value,
            'server_id' => $database->server_id,
            'project_id' => $database->project_id,
            'status' => $database->standing($stopped, $database->server?->unreachable_since === null ? [] : [$database->server_id]),
            'error' => $database->creation_error,
            'applications' => $database->applications->whereIn('id', $seen)->sortBy('name')->map(fn(Application $application): array => ['id' => $application->id, 'name' => $application->name])->values()->all(),
            'last_backup_at' => $database->last_backup_at?->toIso8601String(),
            'last_backup_error' => $database->last_backup_error,
            'test_copy' => $database->isTestCopy() ? $this->testCopy($database, $sources) : null,
            'created_at' => $database->created_at?->toIso8601String(),
        ])->values()->all();
    }
}
