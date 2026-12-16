<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\DatabaseAccess;
use App\Exceptions\DatabaseUserTaken;
use App\Http\Requests\Database\StoreDatabaseUserRequest;
use App\Models\DatabaseUser;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseManager;
use App\Services\Database\DatabaseUsers;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class DatabaseUsersController extends Controller
{
    private const BUSY = 'Coresmith is still working on this database. Try again in a minute.';

    public function __construct(private readonly SSHConnectionManager $connections, private readonly DatabaseUsers $users) {}

    public function store(StoreDatabaseUserRequest $request, Server $server, ManagedDatabase $database): RedirectResponse
    {
        $this->assertTakesUsers($server, $database);

        $password = DatabaseManager::generatePassword();
        $user = new DatabaseUser(['database_id' => $database->getKey(), 'name' => $request->string('name')->value(), 'access' => $request->enum('access', DatabaseAccess::class), 'password' => $password]);

        try {
            $refused = $this->onServer($server, $database, fn(SSHConnection $connection) => $this->users->add($connection, $database, $user), "Coresmith couldn't add {$user->name} on {$server->name}. Check the server is online, then try again.");
        } catch (DatabaseUserTaken) {
            return back()->withErrors(['name' => "{$server->name} already has a database user called {$user->name}. Pick another name."]);
        }

        if ($refused !== null) {
            return back()->with('error', $refused);
        }

        $user->save();
        activity()->performedOn($database)->causedBy($request->user())->withProperties(['user' => $user->name, 'access' => $user->access->label()])->log('database_user_added');

        return back()->with(['success' => "Added {$user->name}.", 'databaseUser' => $user->name, 'databaseUserPassword' => $password]);
    }

    public function update(Request $request, Server $server, ManagedDatabase $database, DatabaseUser $databaseUser): RedirectResponse
    {
        $this->assertOwns($server, $database, $databaseUser);

        $password = DatabaseManager::generatePassword();
        $refused = $this->onServer($server, $database, fn(SSHConnection $connection) => $this->users->changePassword($connection, $database, $databaseUser, $password), "Coresmith couldn't change the password on {$server->name}, so the old one still works. Check the server is online, then try again.");

        if ($refused !== null) {
            return back()->with('error', $refused);
        }

        $databaseUser->forceFill(['password' => $password])->save();
        activity()->performedOn($database)->causedBy($request->user())->withProperties(['user' => $databaseUser->name])->log('database_user_password_rotated');

        return back()->with(['success' => "Password of {$databaseUser->name} rotated.", 'databaseUser' => $databaseUser->name, 'databaseUserPassword' => $password]);
    }

    public function destroy(Request $request, Server $server, ManagedDatabase $database, DatabaseUser $databaseUser): RedirectResponse
    {
        $this->assertOwns($server, $database, $databaseUser);

        $refused = $this->onServer($server, $database, fn(SSHConnection $connection) => $this->users->remove($connection, $database, $databaseUser), "Coresmith couldn't remove {$databaseUser->name} from {$server->name}. Check the server is online, then try again.");

        if ($refused !== null) {
            return back()->with('error', $refused);
        }

        $databaseUser->delete();
        activity()->performedOn($database)->causedBy($request->user())->withProperties(['user' => $databaseUser->name])->log('database_user_removed');

        return back()->with('success', "Removed {$databaseUser->name}.");
    }

    private function onServer(Server $server, ManagedDatabase $database, Closure $change, string $refusal): ?string
    {
        $lock = $database->credentialsLock();

        if ($database->restoring() || !$lock->get()) {
            return self::BUSY;
        }

        try {
            $change($this->connections->for($server));
        } catch (DatabaseUserTaken $e) {
            throw $e;
        } catch (RuntimeException $e) {
            report($e);

            return $refusal;
        } finally {
            $this->connections->disconnect($server);
            $lock->release();
        }

        return null;
    }

    private function assertTakesUsers(Server $server, ManagedDatabase $database): void
    {
        abort_unless($database->server_id === $server->id && $this->users->belongOn($database), 404);
    }

    private function assertOwns(Server $server, ManagedDatabase $database, DatabaseUser $databaseUser): void
    {
        $this->authorize('configure', $database);
        $this->authorize('viewCredentials', $database);
        $this->assertTakesUsers($server, $database);
        abort_unless($databaseUser->database_id === $database->getKey(), 404);
    }
}
