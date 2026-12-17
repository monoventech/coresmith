<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\DeploymentStatus;
use App\Models\ApplicationMove;
use App\Models\Deployment;
use App\Models\Server;
use App\Services\Links\ServerLinks;
use App\Services\Moves\Servers\AppMoves;
use App\Services\Moves\Servers\CaddyCertificates;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class MoveApplication implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly ApplicationMove $move)
    {
        $this->onQueue('server-tasks');
    }

    public function handle(SSHConnectionManager $connections, CaddyCertificates $certificates): void
    {
        $move = $this->move->fresh();
        $application = $move?->application;
        $from = $move?->fromServer;
        $to = $move?->toServer;

        if ($move?->copying() === true) {
            CopyMovedData::dispatch($move);

            return;
        }

        if ($move === null || $move->state !== ApplicationMove::DEPLOYING || $move->deployment_id !== null || $application === null || $to === null) {
            return;
        }

        $unlinked = app(ServerLinks::class)->bring($application);

        if ($unlinked !== null) {
            app(AppMoves::class)->revert($move, ApplicationMove::FAILED, $unlinked);

            return;
        }

        $left = (array) $move->notes;
        $hosts = $application->allDomains();

        if ($hosts !== [] && $from !== null && !$this->bringCertificates($from, $to, $hosts, $connections, $certificates)) {
            $left['certificates'] = "Coresmith couldn't copy the certificates from {$from->name}, so {$to->name} asks for its own once DNS points at it.";
        }

        $live = $application->deployments()
            ->where('server_id', $move->from_server_id)
            ->where('release', $move->was('current_release'))
            ->where('status', DeploymentStatus::Succeeded->value)
            ->whereNotNull('commit_hash')
            ->latest('id')
            ->first();

        $deployment = Deployment::create([
            'application_id' => $application->getKey(),
            'server_id' => $to->getKey(),
            'triggered_by' => $move->user_id,
            'branch' => $application->repository_branch,
            'trigger' => 'move',
            'pinned_commit' => $live?->commit_hash,
        ]);

        $move->forceFill(['deployment_id' => $deployment->getKey(), 'notes' => $left === [] ? null : $left])->save();

        DeployApplication::dispatch($deployment, now()->format('Ymd-His'));
    }

    /**
     * @param  list<string>  $hosts
     */
    private function bringCertificates(Server $from, Server $to, array $hosts, SSHConnectionManager $connections, CaddyCertificates $certificates): bool
    {
        if ($from->unreachable_since !== null) {
            return false;
        }

        try {
            $certificates->copy($connections->for($from), $connections->for($to), $hosts);

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        } finally {
            $connections->disconnect($from);
            $connections->disconnect($to);
        }
    }
}
