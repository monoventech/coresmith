<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\Ability;
use App\Http\Requests\Database\TestCopyRequest;
use App\Models\ApiToken;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Services\Database\RestorePlaces;
use App\Services\Database\TestCopies\HiddenColumn;
use App\Services\Database\TestCopies\TestCopies;
use App\Services\Teams\TeamAccess;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class TestCopyApiController extends ApiController
{
    private const HIDES = 'Send hides as a list of columns, each with a table, a column and as: email, text or empty.';

    private const MESSAGES = ['hides.max' => 'Send ' . TestCopyRequest::MOST_HIDDEN . ' columns at most in hides.', 'hides.*' => self::HIDES, 'hides.*.*' => self::HIDES];

    public function columns(Request $request, ManagedDatabase $database, TestCopies $copies): JsonResponse
    {
        $this->source($request, $database, $copies);
        $columns = $copies->columns($database);

        return is_string($columns) ? response()->json(['message' => $columns], 503) : response()->json(['data' => $columns]);
    }

    public function store(Request $request, ManagedDatabase $database, TestCopies $copies, RestorePlaces $places): JsonResponse
    {
        $this->source($request, $database, $copies);
        $asked = $request->validate([
            'from' => ['required', Rule::in(TestCopies::SOURCES)],
            'moment' => ['required_if:from,' . TestCopies::MOMENT, 'nullable', 'date_format:Y-m-d\TH:i,Y-m-d\TH:i:s'],
            'server_id' => ['nullable', 'string'],
            ...TestCopyRequest::hiding('present'),
        ], ['from.*' => 'Send newest, now or moment as from.', 'moment.*' => 'Send the moment as 2026-12-18T09:30, in UTC.', ...self::MESSAGES]);
        $from = (string) $asked['from'];
        $from === TestCopies::NOW && $this->backsUp($request, $database);
        $moment = $from === TestCopies::MOMENT ? TestCopyRequest::at($asked['moment'] ?? null) : null;
        $kept = $from === TestCopies::MOMENT ? $copies->kept($database->server, $database, $moment) : null;
        $user = $request->user();

        try {
            $on = $places->pick($user, $database, isset($asked['server_id']) ? (string) $asked['server_id'] : null, $kept === null ? null : [(int) $kept->major]);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['server_id' => $e->errors()['on'] ?? [$e->getMessage()]])->status($e->status);
        }

        $copy = $copies->make($user, $database, $on, $from, self::hides($asked), $kept, $moment);

        return response()->json(['data' => ['id' => $copy->id, 'name' => $copy->name, 'server_id' => $copy->server_id, 'status' => $copy->status, 'state' => 'filling']], 202);
    }

    public function refresh(Request $request, ManagedDatabase $database, TestCopies $copies): JsonResponse
    {
        $this->seenDatabase($request, $database);
        abort_unless($database->isTestCopy(), 422, "{$database->name} isn't a test copy, so there's nothing to refresh it from.");
        $user = $request->user();
        $source = $database->testCopySource();
        abort_unless($user->can('restore', $database) && ($source === null || $user->can('restore', $source)), 403, 'You can refresh only the test copies you may restore, of databases you may restore.');
        $asked = $request->validate([
            'from' => ['required', Rule::in([TestCopies::NEWEST, TestCopies::NOW])],
            'stop' => ['array'],
            'stop.*' => ['string', fn(string $attribute, mixed $value, Closure $fail) => $this->stoppable($request, $database, $value, $fail)],
            ...TestCopyRequest::hiding('sometimes'),
        ], ['from.*' => 'Send newest or now as from.', ...self::MESSAGES]);
        $stop = array_values(array_map(strval(...), (array) ($asked['stop'] ?? [])));
        $stop === [] || $this->carries($request, Ability::UpdateApplication, 'stopping apps');
        $source !== null && $asked['from'] === TestCopies::NOW && $this->backsUp($request, $source);
        $refused = $copies->refresh($user, $database, (string) $asked['from'], $stop, array_key_exists('hides', $asked) ? self::hides($asked) : null);

        if ($refused !== null) {
            return response()->json(['message' => $refused], $source === null ? 422 : 409);
        }

        return response()->json(['data' => ['id' => $database->id, 'name' => $database->name, 'state' => 'filling']], 202);
    }

    private function backsUp(Request $request, ManagedDatabase $source): void
    {
        $this->carries($request, Ability::BackupDatabase, 'a backup made now');
        abort_unless($request->user()->can('backup', $source), 403, "You can't back up {$source->name}, so pick its newest backup instead.");
    }

    private function carries(Request $request, Ability $ability, string $for): void
    {
        $token = $request->user()->currentAccessToken();
        abort_unless($token instanceof ApiToken && $token->can($ability->value), 403, "This token does not carry the {$ability->value} ability, which {$for} needs.");
        abort_unless($request->user()->hasTeamAbility($this->team($request), $ability), 403, 'Your role in this team does not allow that, so no token can.');
    }

    private function source(Request $request, ManagedDatabase $database, TestCopies $copies): void
    {
        $this->seenDatabase($request, $database);
        $user = $request->user();
        abort_unless($user->hasTeamAbility($this->team($request), Ability::CreateDatabase), 403, 'Your role in this team does not allow that, so no token can.');
        abort_unless($user->can('restore', $database), 403, 'You can make test copies only of the databases you added.');
        $refusal = $copies->refusal($database);
        abort_if($refusal !== null, 422, (string) $refusal);
    }

    private function stoppable(Request $request, ManagedDatabase $database, mixed $value, Closure $fail): void
    {
        $application = is_string($value) ? Application::query()->near((string) $database->server_id, (string) $database->getKey())->find($value) : null;

        if ($application === null || !app(TeamAccess::class)->canSeeApplication($request->user(), $application)) {
            $fail("Only apps on {$database->server?->name}, or connected to {$database->name}, can be stopped.");
        } elseif (!$request->user()->can('update', $application)) {
            $fail("You can't stop {$application->name}, so leave it out of stop.");
        }
    }

    /**
     * @param  array<string, mixed>  $asked
     * @return list<HiddenColumn>
     */
    private static function hides(array $asked): array
    {
        return array_values(array_map(HiddenColumn::from(...), array_values(array_filter((array) ($asked['hides'] ?? []), is_array(...)))));
    }
}
