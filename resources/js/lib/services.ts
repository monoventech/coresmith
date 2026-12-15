// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { EntityState } from '@/lib/fleet'

export type LocalNetwork = { can_change: boolean; holds: boolean | null; names: string[] }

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
    home: string
    command: string | null
    folder: string | null
    memory_mb: number
    restarts_today: number
    trouble_since: string | null
    local_network: LocalNetwork & { allowed: boolean }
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

export function networkNote(server: string, network: LocalNetwork): string {
    if (network.holds === false) {
        return `${server} can't block it, so this service can reach your local network.`
    }

    if (!network.can_change) {
        return `Only someone who manages ${server} can change this.`
    }

    const dns = network.names.length === 0 ? '' : ` The exception is ${network.names.join(' and ')}, for DNS.`

    return `While this is off, it reaches the internet but not your router or other machines on the same network.${dns}`
}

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
