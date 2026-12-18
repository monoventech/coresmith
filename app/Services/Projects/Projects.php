<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Projects;

use App\Models\AccessGrant;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Services\Panel\LiveConnections;
use App\Services\Teams\TeamAccess;
use Illuminate\Support\Facades\DB;

final class Projects
{
    public function __construct(private readonly TeamAccess $access, private readonly LiveConnections $live) {}

    public function create(Team $team, string $name, User $by): Project
    {
        $project = $team->projects()->create(['name' => $name, 'created_by' => $by->getKey()]);

        $this->access->grant($team, $by, $project);

        activity()->performedOn($team)->causedBy($by)->withProperties(['project' => $name])->log('project_created');

        return $project;
    }

    public function rename(Project $project, string $name, User $by): void
    {
        $from = $project->name;

        if ($from === $name) {
            return;
        }

        $project->update(['name' => $name]);

        activity()->performedOn($project->team)->causedBy($by)->withProperties(['from' => $from, 'project' => $name])->log('project_renamed');
    }

    public function delete(Project $project, User $by): void
    {
        $people = $this->seers([$project->getKey()]);

        DB::transaction(fn() => $project->delete());

        $this->live->closeIds($people);

        activity()->performedOn($project->team)->causedBy($by)->withProperties(['project' => $project->name])->log('project_deleted');
    }

    /**
     * @param  iterable<Application>  $applications
     * @param  iterable<ManagedDatabase>  $databases
     */
    public function file(Project $project, iterable $applications, iterable $databases, User $by): void
    {
        $left = [];

        foreach ([...$applications, ...$databases] as $subject) {
            if ($subject->project_id === $project->getKey()) {
                continue;
            }

            $left[] = $subject->project_id;
            $subject->update(['project_id' => $project->getKey()]);

            activity()->performedOn($subject)->causedBy($by)->withProperties(['project' => $project->name])->log($this->event($subject));
        }

        $this->live->closeIds($this->seers(array_values(array_unique(array_filter($left)))));
    }

    public function unfile(Application|ManagedDatabase $subject, User $by): void
    {
        $from = $subject->project?->name;
        $was = $subject->project_id;

        $subject->update(['project_id' => null]);

        $this->live->closeIds($this->seers($was === null ? [] : [(string) $was]));

        activity()->performedOn($subject)->causedBy($by)->withProperties(['project' => null, 'from' => $from])->log($this->event($subject));
    }

    /**
     * @param  list<string>  $projectIds
     * @return list<string>
     */
    private function seers(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        $granted = AccessGrant::query()->whereIn('project_id', $projectIds)->pluck('user_id');
        $makers = Project::query()->whereIn('id', $projectIds)->whereNotNull('created_by')->pluck('created_by');

        return array_values(array_unique(array_map('strval', [...$granted->all(), ...$makers->all()])));
    }

    private function event(Application|ManagedDatabase $subject): string
    {
        return $subject instanceof Application ? 'application_filed' : 'database_filed';
    }
}
