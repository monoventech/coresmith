// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

export type RedisKey = { id: string; name: string; kind: string; expires: number | null; size: string | null }

export type RedisNumber = { number: number; keys: number }

export type FoundKeys = {
    number: number
    numbers: RedisNumber[]
    keys: RedisKey[]
    cursor: string | null
    looked: number
}

export type RedisItem = { name: string | null; text: string; length: number; kept: number }

export type RedisValue = {
    kind: string
    expires: number | null
    size: string | null
    total: number
    after: string | null
    items: RedisItem[]
    shown: boolean
}

export type KeyUrls = { find: string; read: string; delete: string; empty: string }

const KINDS: Record<string, string> = {
    string: 'String',
    hash: 'Hash',
    list: 'List',
    set: 'Set',
    zset: 'Sorted set',
    stream: 'Stream'
}

const COLUMNS: Record<string, [string | null, string]> = {
    hash: ['Field', 'Value'],
    list: ['Position', 'Value'],
    set: [null, 'Member'],
    zset: ['Score', 'Member'],
    stream: ['Entry', 'Fields']
}

const STEPS: [Intl.RelativeTimeFormatUnit, number][] = [
    ['day', 86_400],
    ['hour', 3600],
    ['minute', 60],
    ['second', 1]
]

const away = new Intl.RelativeTimeFormat('en-GB', { numeric: 'always' })
const counted = new Intl.NumberFormat('en-GB')

export const count = (value: number) => counted.format(value)

export const kindLabel = (kind: string) => KINDS[kind] ?? kind

export const columnsOf = (kind: string): [string | null, string] => COLUMNS[kind] ?? [null, 'Value']

export function expiry(milliseconds: number | null): string {
    if (milliseconds === null) {
        return 'no expiry'
    }

    const seconds = Math.max(1, Math.round(milliseconds / 1000))
    const [unit, size] = STEPS.find(([, each]) => seconds >= each * 0.99) ?? STEPS[STEPS.length - 1]

    return `expires ${away.format(Math.round(seconds / size), unit)}`
}

export const keysIn = (number: RedisNumber) => `${count(number.keys)} ${number.keys === 1 ? 'key' : 'keys'}`
