<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\SSHCommandFailedException;
use App\Http\Requests\Database\ReadRowsRequest;
use App\Http\Requests\Database\RunSqlRequest;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseData;
use App\Services\Database\DataPresenter;
use App\Services\Database\DataTable;
use App\Services\Database\History\DatabaseHistories;
use App\Services\Database\RowsAsked;
use App\Services\Database\SqlAnswer;
use App\Services\Database\SqlDangers;
use App\Services\Database\SqlRunner;
use App\Services\Panel\Formats;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

final class DatabaseDataController extends Controller
{
    private const SIGN_IN_SECONDS = 10;

    private const OPENED_SECONDS = 3600;

    private const RUNNING_SECONDS = 45;

    public function __construct(
        private readonly DatabaseData $data,
        private readonly DataPresenter $presenter,
        private readonly SSHConnectionManager $connections,
    ) {}

    public function index(Request $request, Server $server, ManagedDatabase $database): Response
    {
        $this->allow($server, $database);

        if (Cache::add("database-data-opened:{$database->getKey()}:{$request->user()->getKey()}", true, self::OPENED_SECONDS)) {
            activity()->performedOn($database)->causedBy($request->user())->log('database_data_opened');
        }

        $name = trim($request->string('table')->value());
        $table = $name === '' ? null : new DataTable(trim($request->string('schema')->value()) ?: null, $name, false, null, null, []);
        $sql = $request->query('tab') === 'sql';

        return Inertia::render('databases/Data', [
            'server' => ['name' => $server->name],
            'database' => ['name' => $database->name, 'type' => $database->type->value, 'href' => route('servers.databases.show', [$server, $database])],
            'view' => [
                'tab' => $sql ? 'sql' : 'tables',
                'table' => $table === null ? null : ['schema' => $table->schema, 'name' => $table->name],
                'page' => max(1, min(ReadRowsRequest::MOST_PAGES, $request->integer('page', 1))),
                'sort' => $request->string('sort')->value() ?: null,
                'descending' => $request->query('dir') === 'desc',
                'starter' => $sql && $table !== null ? $this->data->starter($database, $table, new RowsAsked) : null,
            ],
            'urls' => collect(['page' => 'index', 'tables' => 'tables', 'rows' => 'rows', 'row' => 'row', 'sql' => 'sql'])
                ->map(fn(string $name): string => route("servers.databases.data.{$name}", [$server, $database]))->all(),
            'blocked' => $this->presenter->blocked($server, $database),
            'limits' => ['seconds' => SqlRunner::SECONDS, 'rows' => SqlRunner::ROWS, 'characters' => DatabaseData::CHARACTERS],
        ]);
    }

    public function tables(Request $request, Server $server, ManagedDatabase $database): JsonResponse
    {
        $this->allow($server, $database);
        $kept = $request->boolean('fresh') ? null : $this->data->cached($database);

        return $kept !== null ? response()->json($this->presenter->tables($kept)) : $this->reach($server, $database, function (SSHConnection $connection) use ($server, $database): array {
            $tables = $this->data->tables($connection, $database);

            return $tables instanceof SqlAnswer ? ['trouble' => $this->presenter->troubleWith($tables, $server, $database)] : $this->presenter->tables($tables);
        });
    }

    public function rows(ReadRowsRequest $request, Server $server, ManagedDatabase $database): JsonResponse
    {
        $this->allow($server, $database);
        $asked = $request->asked();

        return $this->onTable($request, $server, $database, fn(SSHConnection $connection, DataTable $table): SqlAnswer => $this->data->rows($connection, $database, $table, $asked), fn(DataTable $table, SqlAnswer $answer): array => [...$this->presenter->rows($table, $asked, $answer), 'sql' => $this->data->starter($database, $table, $asked)]);
    }

    public function row(Request $request, Server $server, ManagedDatabase $database): JsonResponse
    {
        $this->allow($server, $database);
        $asked = $request->validate(['schema' => ['nullable', 'string', 'max:63'], 'table' => ['required', 'string', 'max:64'], 'key' => ['required', 'json', 'max:20000']]);
        $key = array_values(array_filter((array) json_decode($asked['key'], true), is_string(...)));

        return $this->onTable($request, $server, $database, function (SSHConnection $connection, DataTable $table) use ($database, $key): ?SqlAnswer {
            return $key !== [] && count($key) === count($table->key()) ? $this->data->row($connection, $database, $table, $key) : null;
        }, fn(DataTable $table, SqlAnswer $answer): array => ['row' => $answer->results[0]->rows[0] ?? null]);
    }

    public function run(RunSqlRequest $request, Server $server, ManagedDatabase $database): JsonResponse
    {
        $this->allow($server, $database);
        $changes = $request->boolean('changes');
        $dangers = $changes && !$request->boolean('sure') ? SqlDangers::in($request->sql()) : [];

        if ($dangers !== []) {
            return response()->json(['dangers' => $dangers, 'backup' => Formats::when($database->last_backup_at), 'goes_back' => app(DatabaseHistories::class)->covers($database)]);
        }

        $lock = Cache::lock("database-sql:{$request->user()->getKey()}", self::RUNNING_SECONDS);

        if (!$lock->get()) {
            return response()->json(['message' => 'Your last query is still running. It stops by itself after ' . SqlRunner::SECONDS . ' seconds.'], 409);
        }

        try {
            return $this->reach($server, $database, function (SSHConnection $connection) use ($request, $server, $database, $changes): array {
                $answer = $this->data->run($connection, $database, $request->sql(), $changes);

                if ($changes) {
                    activity()->performedOn($database)->causedBy($request->user())->withProperties(['changed' => $this->presenter->changed($answer)])->log('database_sql_ran');
                }

                return [...$this->presenter->results($answer), 'trouble' => $this->presenter->troubleWith($answer, $server, $database)];
            });
        } finally {
            $lock->release();
        }
    }

    private function allow(Server $server, ManagedDatabase $database): void
    {
        $this->authorize('viewCredentials', $database);
        abort_unless($database->server_id === $server->id && $this->presenter->offers($database), 404);
    }

    /**
     * @param  Closure(SSHConnection, DataTable): ?SqlAnswer  $read
     * @param  Closure(DataTable, SqlAnswer): array<string, mixed>  $present
     */
    private function onTable(Request $request, Server $server, ManagedDatabase $database, Closure $read, Closure $present): JsonResponse
    {
        $schema = $request->string('schema')->value() ?: null;
        $name = $request->string('table')->value();

        return $this->reach($server, $database, function (SSHConnection $connection) use ($server, $database, $schema, $name, $read, $present): array {
            $kept = $this->data->cached($database);
            $table = $this->find($kept ?? [], $schema, $name);
            $answer = $table === null ? null : $read($connection, $table);

            if ($table === null || $answer?->trouble === SqlAnswer::REFUSED) {
                $tables = $this->data->tables($connection, $database);

                if ($tables instanceof SqlAnswer) {
                    return ['trouble' => $this->presenter->troubleWith($tables, $server, $database)];
                }

                $now = $this->find($tables, $schema, $name);

                if ($now === null) {
                    return ['trouble' => $this->presenter->gone($name)];
                }

                $answer = $table !== null && $now->toArray()['columns'] === $table->toArray()['columns'] ? $answer : $read($connection, $now);
                $table = $now;
            }

            return match (true) {
                $answer === null => ['row' => null],
                $answer->failed() => ['trouble' => $this->presenter->troubleWith($answer, $server, $database)],
                default => $present($table, $answer),
            };
        });
    }

    /**
     * @param  list<DataTable>  $tables
     */
    private function find(array $tables, ?string $schema, string $name): ?DataTable
    {
        return collect($tables)->first(fn(DataTable $table): bool => $table->called($schema, $name));
    }

    /**
     * @param  Closure(SSHConnection): array<string, mixed>  $work
     */
    private function reach(Server $server, ManagedDatabase $database, Closure $work): JsonResponse
    {
        $blocked = $this->presenter->blocked($server, $database);

        if ($blocked !== null) {
            return response()->json(['trouble' => $blocked]);
        }

        $connection = $this->connections->brief($server, self::SIGN_IN_SECONDS);

        try {
            return response()->json($work($connection));
        } catch (RuntimeException $e) {
            if ($e instanceof SSHCommandFailedException) {
                report($e);
            }

            return response()->json(['trouble' => $this->presenter->unreachable($server)]);
        } finally {
            $connection->disconnect();
        }
    }
}
