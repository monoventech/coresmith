<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\DatabaseType;
use App\Jobs\ChangeExtension;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\CoresmithDatabase;
use App\Services\Database\ExtensionChange;
use App\Services\Database\PostgresExtensions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class DatabaseExtensionsController extends Controller
{
    public function __construct(private readonly ExtensionChange $change) {}

    public function store(Request $request, Server $server, ManagedDatabase $database): RedirectResponse
    {
        $this->assertTakesExtensions($server, $database);
        $name = (string) $request->validate(['name' => ['required', 'string', Rule::in(PostgresExtensions::names())]], ['name.*' => 'Pick one of the extensions listed.'])['name'];

        return $this->change($request, $database, $name, true);
    }

    public function destroy(Request $request, Server $server, ManagedDatabase $database, string $extension): RedirectResponse
    {
        $this->assertTakesExtensions($server, $database);
        abort_unless(PostgresExtensions::about($extension) !== null, 404);

        return $this->change($request, $database, $extension, false);
    }

    private function change(Request $request, ManagedDatabase $database, string $name, bool $on): RedirectResponse
    {
        $label = PostgresExtensions::about($name)['label'] ?? $name;

        if ($database->restoring() || !$this->change->start($database, $name, $on)) {
            return back()->with('error', "Coresmith is still working on {$database->name}. Try again in a minute.");
        }

        ChangeExtension::dispatch($database, $name, $on);
        activity()->performedOn($database)->causedBy($request->user())->withProperties(['extension' => $label])->log($on ? 'database_extension_turned_on' : 'database_extension_turned_off');

        return back()->with('success', $on ? "Turning on {$label}." : "Turning off {$label}.");
    }

    private function assertTakesExtensions(Server $server, ManagedDatabase $database): void
    {
        $this->authorize('configure', $database);
        abort_unless($database->server_id === $server->id && $database->type === DatabaseType::Postgresql && $database->importsData() && !app(CoresmithDatabase::class)->holds($database), 404);
    }
}
