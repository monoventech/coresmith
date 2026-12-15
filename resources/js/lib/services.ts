// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { EntityState } from '@/lib/fleet'

export type ServiceRow = {
    id: string
    name: string
    kind: string
    state: EntityState
    memory: string | null
    memory_limit: string
    since: string | null
    href: string
}

export type ServicePage = ServiceRow & {
    slug: string
    agent: { name: string; awaits_sign_in: boolean } | null
    step: string | null
    error: string | null
    user: string
    home: string
    command: string
    folder: string | null
    memory_mb: number
    restarts_today: number
    trouble_since: string | null
    local_network: { allowed: boolean; holds: boolean | null; can_change: boolean }
    runtimes: string[]
}

export type ServiceKind = {
    value: string
    label: string
    memory_mb: number
    command: string | null
    token: string | null
    included: boolean
}

export type MemoryOption = { value: string; label: string }

export const CHANGING = ['installing', 'starting', 'removing']

const UNITS: [number, string][] = [
    [86400, 'day'],
    [3600, 'hour'],
    [60, 'minute']
]

export function upFor(since: string | null, now: number): string | null {
    if (since === null) {
        return null
    }

    const seconds = Math.max(0, Math.floor((now - Date.parse(since)) / 1000))
    const unit = UNITS.find(([size]) => seconds >= size)

    if (!unit) {
        return 'less than a minute'
    }

    const count = Math.floor(seconds / unit[0])

    return `${count} ${unit[1]}${count === 1 ? '' : 's'}`
}
