// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import { untrack } from 'svelte'

export const RECENT_KEEP = 10

const lists = $state<Record<string, string[]>>({})

function storageKey(team: string): string {
    return `coresmith:recent:${team}`
}

function stored(team: string): string[] {
    try {
        const value = JSON.parse(window.localStorage.getItem(storageKey(team)) ?? '[]') as unknown

        return Array.isArray(value) ? value.filter((id): id is string => typeof id === 'string') : []
    } catch {
        return []
    }
}

export function recentlyOpened(team: string): string[] {
    return lists[team] ?? stored(team)
}

export function remember(team: string, id: string): void {
    const kept = [id, ...untrack(() => recentlyOpened(team)).filter((each) => each !== id)].slice(0, RECENT_KEEP)

    lists[team] = kept

    try {
        window.localStorage.setItem(storageKey(team), JSON.stringify(kept))
    } catch {
        return
    }
}
