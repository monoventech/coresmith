<?php

use App\Http\Controllers\Api\ApplicationApiController;
use App\Http\Controllers\Api\DatabaseApiController;
use App\Http\Controllers\Api\DatabaseBackupApiController;
use App\Http\Controllers\Api\DeploymentApiController;
use App\Http\Controllers\Api\ProjectApiController;
use App\Http\Controllers\Api\ServerApiController;
use App\Http\Controllers\Api\TestCopyApiController;
use App\Http\Controllers\CaddyAskController;
use App\Http\Controllers\CheckInCallController;
use App\Http\Controllers\GitHubWebhookController;
use App\Http\Controllers\ReleaseFeedController;
use App\Http\Controllers\ReleaseProbeController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\WebhookController;
use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\VerifyStripeSignature;
use Illuminate\Support\Facades\Route;

Route::get('caddy/ask', CaddyAskController::class)
    ->middleware('throttle:240,1,caddy-ask')
    ->name('caddy.ask');

Route::post('webhooks/{webhook}/deploy', [WebhookController::class, 'deploy'])
    ->middleware('throttle:30,1,webhook-deploy')
    ->name('webhooks.deploy');

Route::post('webhooks/github', [GitHubWebhookController::class, 'environment'])
    ->middleware('throttle:1200,1,github-webhook')
    ->name('webhooks.github');

Route::match(['get', 'post'], 'check-in/{token}', CheckInCallController::class)
    ->where('token', '[A-Za-z0-9]{40}')
    ->middleware('throttle:check-in')
    ->name('check-in');

Route::post('stripe/webhook', [StripeWebhookController::class, 'handleWebhook'])
    ->middleware(['cloud', 'throttle:240,1,stripe-webhook', VerifyStripeSignature::class])
    ->name('cashier.webhook');

Route::post('webhooks/github/{githubApp}', [GitHubWebhookController::class, 'registered'])
    ->whereUlid('githubApp')
    ->middleware('throttle:1200,1,github-webhook')
    ->name('webhooks.github.app');

Route::get('v1/version', ReleaseFeedController::class)
    ->withoutMiddleware(EnsureInstalled::class)
    ->middleware('throttle:60,1,release-feed')
    ->name('release-feed');

Route::get('up/release', ReleaseProbeController::class)
    ->withoutMiddleware(EnsureInstalled::class)
    ->middleware('throttle:60,1,release-probe')
    ->name('release.probe');

Route::prefix('v1')->middleware(['auth:sanctum', 'throttle:120,1,api-v1', 'plan'])->group(function () {
    Route::get('servers', [ServerApiController::class, 'index'])
        ->middleware('token.can:server.view')->name('api.servers.index');
    Route::get('servers/{server}', [ServerApiController::class, 'show'])
        ->middleware('token.can:server.view')->name('api.servers.show');

    Route::get('projects', [ProjectApiController::class, 'index'])
        ->middleware('token.can:application.view')->name('api.projects.index');
    Route::get('projects/{project}', [ProjectApiController::class, 'show'])
        ->middleware('token.can:application.view')->name('api.projects.show');

    Route::get('applications', [ApplicationApiController::class, 'index'])
        ->middleware('token.can:application.view')->name('api.applications.index');
    Route::get('applications/{application}', [ApplicationApiController::class, 'show'])
        ->middleware('token.can:application.view')->name('api.applications.show');
    Route::post('applications/{application}/deploy', [ApplicationApiController::class, 'deploy'])
        ->middleware('token.can:application.deploy')->name('api.applications.deploy');

    Route::put('applications/{application}/maintenance', [ApplicationApiController::class, 'maintenance'])
        ->middleware('token.can:application.update')->name('api.applications.maintenance');

    Route::get('databases', [DatabaseApiController::class, 'index'])
        ->middleware('token.can:database.view')->name('api.databases.index');
    Route::post('databases', [DatabaseApiController::class, 'store'])
        ->middleware(['token.can:database.create', 'throttle:20,1,api-database-create'])->name('api.databases.store');
    Route::get('databases/{database}', [DatabaseApiController::class, 'show'])
        ->middleware('token.can:database.view')->name('api.databases.show');
    Route::get('databases/{database}/connection', [DatabaseApiController::class, 'connection'])
        ->middleware(['token.can:database.credentials', 'throttle:30,1,database-password'])->name('api.databases.connection');
    Route::get('databases/{database}/backups', [DatabaseBackupApiController::class, 'index'])
        ->middleware('token.can:database.view')->name('api.databases.backups.index');
    Route::post('databases/{database}/backups', [DatabaseBackupApiController::class, 'store'])
        ->middleware(['token.can:database.backup', 'throttle:10,1,database-backup'])->name('api.databases.backups.store');
    Route::post('databases/{database}/copies', [DatabaseBackupApiController::class, 'copy'])
        ->middleware(['token.can:database.restore', 'throttle:6,1,database-copy'])->name('api.databases.copies.store');
    Route::get('databases/{database}/test-copies/columns', [TestCopyApiController::class, 'columns'])
        ->middleware(['token.can:database.restore', 'throttle:30,1,api-test-copy-columns'])->name('api.databases.test-copies.columns');
    Route::post('databases/{database}/test-copies', [TestCopyApiController::class, 'store'])
        ->middleware(['token.can:database.restore', 'throttle:6,1,api-test-copy'])->name('api.databases.test-copies.store');
    Route::post('databases/{database}/refresh', [TestCopyApiController::class, 'refresh'])
        ->middleware(['token.can:database.restore', 'throttle:6,1,api-test-copy'])->name('api.databases.refresh');

    Route::get('applications/{application}/deployments', [DeploymentApiController::class, 'index'])
        ->middleware('token.can:application.view')->name('api.deployments.index');
    Route::get('applications/{application}/deployments/{deployment}', [DeploymentApiController::class, 'show'])
        ->middleware('token.can:application.view')->name('api.deployments.show');
});
