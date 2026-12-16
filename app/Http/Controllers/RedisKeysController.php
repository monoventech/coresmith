<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\RedisRefused;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DataPresenter;
use App\Services\Database\Redis\RedisKeys;
use App\Services\Panel\Formats;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use App\Services\Teams\TeamAccess;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

final class RedisKeysController extends Controller
{
    private const SIGN_IN_SECONDS = 10;

    private const OPENED_SECONDS = 3600;

    private const MOST_NUMBER = 9999;

    private const KEY = ['required', 'string', 'max:' . RedisKeys::NAME_BYTES * 2, 'regex:/\A(?:[0-9a-f]{2})++\z/'];

    public function __construct(
        private readonly RedisKeys $keys,
        private readonly DataPresenter $presenter,
        private readonly SSHConnectionManager $connections,
    ) {}

    public function index(Request $request, Server $server, ManagedDatabase $database, TeamAccess $access): Response
    {
        $this->allow($server, $database);

        if (Cache::add("database-data-opened:{$database->getKey()}:{$request->user()->getKey()}", true, self::OPENED_SECONDS)) {
            activity()->performedOn($database)->causedBy($request->user())->log('database_data_opened');
        }

        return Inertia::render('databases/Keys', [
            'server' => ['name' => $server->name],
            'database' => ['name' => $database->name, 'href' => route('servers.databases.show', [$server, $database]), 'shared' => $database->onSharedRedis()],
            'urls' => collect(['find', 'read', 'delete', 'empty'])->mapWithKeys(fn(string $name): array => [$name => route("servers.databases.keys.{$name}", [$server, $database])])->all(),
            'used_by' => $database->usedBy()->filter(fn(Application $application): bool => $access->canSeeApplication($request->user(), $application))->pluck('name')->values()->all(),
            'blocked' => $this->presenter->blocked($server, $database),
            'kinds' => RedisKeys::KINDS,
        ]);
    }

    public function find(Request $request, Server $server, ManagedDatabase $database): JsonResponse
    {
        $this->allow($server, $database);
        $asked = $request->validate([
            'number' => ['nullable', 'integer', 'min:0', 'max:' . self::MOST_NUMBER],
            'search' => ['nullable', 'string', 'max:512'],
            'kind' => ['nullable', 'string', Rule::in(RedisKeys::KINDS)],
            'cursor' => ['nullable', 'string', 'regex:/\A\d{1,20}\z/'],
        ]);

        return $this->reach($server, $database, function (SSHConnection $connection) use ($database, $asked): array {
            $sizes = $this->keys->sizes($connection, $database);
            $number = (int) ($asked['number'] ?? array_key_first($sizes) ?? 0);
            $found = $this->keys->find($connection, $database, $number, (string) ($asked['search'] ?? ''), (string) ($asked['kind'] ?? ''), (string) ($asked['cursor'] ?? '0'));
            $sizes += [$number => 0];
            ksort($sizes);

            return [
                'number' => $number,
                'numbers' => array_map(fn(int $each, int $keys): array => ['number' => $each, 'keys' => $keys], array_keys($sizes), $sizes),
                'keys' => array_map(fn(array $key): array => [...$key, 'size' => $key['bytes'] === null ? null : Formats::bytes($key['bytes'])], $found['keys']),
                'cursor' => $found['cursor'],
                'looked' => $found['looked'],
            ];
        });
    }

    public function read(Request $request, Server $server, ManagedDatabase $database): JsonResponse
    {
        $this->allow($server, $database);
        $asked = $request->validate([...$this->key(), 'after' => ['nullable', 'string', 'regex:/\A\d{1,20}(?:-\d{1,20})?\z/']]);

        return $this->reach($server, $database, function (SSHConnection $connection) use ($database, $asked): array {
            $value = $this->keys->read($connection, $database, (int) $asked['number'], $asked['key'], (string) ($asked['after'] ?? ''));

            return ['value' => $value === null ? null : [...$value, 'size' => $value['bytes'] === null ? null : Formats::bytes($value['bytes'])]];
        });
    }

    public function delete(Request $request, Server $server, ManagedDatabase $database): JsonResponse
    {
        $this->allow($server, $database);
        $asked = $request->validate($this->key());

        return $this->reach($server, $database, function (SSHConnection $connection) use ($request, $database, $asked): array {
            $deleted = $this->keys->delete($connection, $database, (int) $asked['number'], $asked['key']);
            $deleted && activity()->performedOn($database)->causedBy($request->user())->log('redis_key_deleted');

            return ['deleted' => $deleted];
        }, changing: true);
    }

    public function empty(Request $request, Server $server, ManagedDatabase $database): JsonResponse
    {
        $this->allow($server, $database);
        abort_if($database->onSharedRedis(), 403);
        $asked = $request->validate(['number' => ['required', 'integer', 'min:0', 'max:' . self::MOST_NUMBER], 'name' => ['required', 'string', Rule::in([$database->name])]], ['name.in' => "Type {$database->name} to empty it."]);

        return $this->reach($server, $database, function (SSHConnection $connection) use ($request, $database, $asked): array {
            $this->keys->empty($connection, $database, (int) $asked['number']);
            activity()->performedOn($database)->causedBy($request->user())->withProperties(['number' => (int) $asked['number']])->log('redis_emptied');

            return ['emptied' => true];
        }, changing: true);
    }

    /**
     * @return array<string, list<string>>
     */
    private function key(): array
    {
        return ['number' => ['required', 'integer', 'min:0', 'max:' . self::MOST_NUMBER], 'key' => self::KEY];
    }

    private function allow(Server $server, ManagedDatabase $database): void
    {
        $this->authorize('viewCredentials', $database);
        abort_unless($database->server_id === $server->id && RedisKeys::offered($database), 404);
    }

    /**
     * @param  Closure(SSHConnection): array<string, mixed>  $work
     */
    private function reach(Server $server, ManagedDatabase $database, Closure $work, bool $changing = false): JsonResponse
    {
        $blocked = $this->presenter->blocked($server, $database);

        if ($blocked !== null) {
            return response()->json(['trouble' => $blocked]);
        }

        $connection = $this->connections->brief($server, self::SIGN_IN_SECONDS);

        try {
            return response()->json($work($connection));
        } catch (RedisRefused $refused) {
            return response()->json(['trouble' => $this->presenter->refusedByRedis($server, $refused, $changing)]);
        } catch (RuntimeException) {
            return response()->json(['trouble' => $this->presenter->unreachable($server)]);
        } finally {
            $connection->disconnect();
        }
    }
}
