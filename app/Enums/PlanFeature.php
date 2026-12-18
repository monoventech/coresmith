<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Enums;

enum PlanFeature: string
{
    case TeamRoles = 'team_roles';
    case SingleSignOn = 'single_sign_on';
    case OffsiteBackups = 'offsite_backups';
    case HourlyBackups = 'hourly_backups';
    case History = 'history';
    case Replicas = 'replicas';
    case Monitors = 'monitors';
    case AiHelp = 'ai_help';
    case Agents = 'agents';
    case TestCopies = 'test_copies';

    public function note(): string
    {
        return match ($this) {
            self::TeamRoles => 'Teammates and roles are part of Pro and Business.',
            self::SingleSignOn => 'Single sign-on is part of Business.',
            self::OffsiteBackups => 'Database backups to S3 are part of Pro and Business.',
            self::HourlyBackups => 'Hourly backups to S3 are part of Business.',
            self::History => 'Going back in time is part of Business.',
            self::Replicas => 'A replica on another server is part of Business.',
            self::Monitors => 'Changing monitor limits is part of Pro and Business.',
            self::AiHelp => 'AI help is part of Pro and Business.',
            self::Agents => 'Ready-made agents are part of Pro and Business. Your own commands run on every plan.',
            self::TestCopies => 'Test copies are part of Pro and Business.',
        };
    }
}
