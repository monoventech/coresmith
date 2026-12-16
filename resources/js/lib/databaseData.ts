// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import { sendJson } from '@/lib/http'

export type Cell = string | null

export type GridColumn = { name: string; type: string | null; key: boolean }

export type ListedTable = {
    schema: string | null
    name: string
    view: boolean
    rows: number | null
    size: string | null
    columns: [name: string, type: string, key: number | null][]
}

export type TableList = { tables: ListedTable[]; more: boolean }

export type TableName = { schema: string | null; name: string }

export type DataView = {
    tab: 'tables' | 'sql'
    table: TableName | null
    page: number
    sort: string | null
    descending: boolean
    starter: string | null
}

export type DataUrls = {
    page: string
    tables: string
    rows: string
    row: string
    change: string
    remove: string
    export: string
    sql: string
    queries: string
}

export type SavedQuery = { id: string; name: string; sql: string }

export type DataLimits = {
    seconds: number
    rows: number
    characters: number
    whole: number
    exported: number
    words: number
    written: number
}

export type Trouble = { kind: string; text: string; words: string | null }

export type RowChanges = {
    engine: string
    longest: number
    why: string | null
    waiting: boolean
    save: (set: Record<string, Cell>) => Promise<Trouble | null>
    remove: () => Promise<Trouble | null>
    again: () => void
}

export type RowFilter = { column: string; test: string; value: string }

export type TableRows = {
    rows: Cell[][]
    cut: [row: number, column: number][]
    from: number
    to: number
    more: boolean
    total: { count: number; exact: boolean } | null
    sql: string
}

export type SqlResult = {
    columns: string[] | null
    rows: Cell[][]
    more: boolean
    done: string
    took: string | null
}

export type SqlRun = { results: SqlResult[]; notices: string | null; cut: boolean; open: boolean }

export type SqlCheck = { dangers: string[]; backup: string | null; goes_back?: boolean }

export const TESTS = [
    { value: 'is', label: 'is' },
    { value: 'not', label: "isn't" },
    { value: 'has', label: 'contains' },
    { value: 'starts', label: 'starts with' },
    { value: 'more', label: 'is more than' },
    { value: 'less', label: 'is less than' },
    { value: 'nothing', label: 'is NULL' },
    { value: 'something', label: "isn't NULL" }
]

export const needsValue = (test: string) => test !== 'nothing' && test !== 'something'

const UNANSWERED: Trouble = {
    kind: 'unanswered',
    text: "Coresmith didn't answer. Check your connection, then try again.",
    words: null
}

function refusal(status: number, message: string | undefined): Trouble {
    if (status === 429) {
        return { kind: 'busy', text: 'That was a lot at once. Wait a minute, then try again.', words: null }
    }

    if (status === 401 || status === 419) {
        return { kind: 'signed out', text: 'You were signed out. Reload the page and sign in again.', words: null }
    }

    if (status === 404) {
        return { kind: 'gone', text: "It isn't there any more. Reload the page.", words: null }
    }

    return message && status < 500 ? { kind: 'turned away', text: message, words: null } : UNANSWERED
}

export async function ask<T>(
    url: string,
    body?: Record<string, unknown>,
    signal?: AbortSignal,
    method: 'GET' | 'POST' | 'PUT' | 'DELETE' = body ? 'POST' : 'GET'
): Promise<{ trouble: Trouble | null; answer: T | null }> {
    try {
        const response = await sendJson(url, method, body, signal)
        const data = (await response.json().catch(() => null)) as
            (T & { trouble?: Trouble | null; message?: string }) | null

        if (!response.ok || data === null) {
            return { trouble: refusal(response.status, data?.message), answer: response.status === 409 ? data : null }
        }

        return { trouble: data.trouble ?? null, answer: data }
    } catch {
        return { trouble: UNANSWERED, answer: null }
    }
}

export function tableLabel(table: TableName): string {
    return table.schema ? `${table.schema}.${table.name}` : table.name
}

const exact = new Intl.NumberFormat('en-GB')
const compact = new Intl.NumberFormat('en-GB', { notation: 'compact', maximumFractionDigits: 1 })

export function about(count: number): string {
    return count < 10_000 ? exact.format(count) : compact.format(count)
}

export function rowRange(rows: TableRows): string {
    if (rows.rows.length === 0) {
        return rows.total?.exact && rows.total.count > 0 ? `0 of ${exact.format(rows.total.count)}` : 'No rows'
    }

    const range = `${exact.format(rows.from)}–${exact.format(rows.to)}`

    return rows.total === null
        ? range
        : `${range} of ${rows.total.exact ? exact.format(rows.total.count) : `about ${about(rows.total.count)}`}`
}

export function readable(value: string): string {
    if (!/^\s*[[{]/.test(value)) {
        return value
    }

    try {
        JSON.parse(value)
    } catch {
        return value
    }

    return laidOut(value)
}

const DEEPEST = 50

function laidOut(json: string): string {
    const token = /\s*("(?:[^"\\]|\\.)*"|[{[]\s*[\]}]|[{}[\]:,]|[^\s"{}[\]:,]+)/gy
    const line = (depth: number) => `\n${'  '.repeat(depth)}`
    let depth = 0
    let text = ''

    for (const [, part] of json.matchAll(token)) {
        if (part === '{' || part === '[') {
            if (depth === DEEPEST) {
                return json
            }

            text += part + line(++depth)
        } else if (part === '}' || part === ']') {
            text += line(--depth) + part
        } else if (part === ',') {
            text += part + line(depth)
        } else if (part === ':') {
            text += ': '
        } else {
            text += /^[{[]/.test(part) ? part.replace(/\s+/g, '') : part
        }
    }

    return text
}

export function keyOf(columns: ListedTable['columns'], row: Cell[], cut: number[] = []): string[] | null {
    if (cut.some((index) => columns[index]?.[2] !== null)) {
        return null
    }

    const key = columns
        .map((column, index) => ({ place: column[2], value: row[index] ?? null }))
        .filter((part): part is { place: number; value: Cell } => part.place !== null)
        .sort((a, b) => a.place - b.place)
        .map((part) => part.value)

    return key.length > 0 && key.every((value): value is string => value !== null) ? key : null
}

const FIXED = {
    postgresql: /^bytea$/i,
    mysql: /^(tiny|medium|long)?blob\b|^(var)?binary\b|^vector\b|^bit\b|^(multi)?(point|linestring|polygon)\b|^geom/i
}

export function choicesOf(type: string | null, engine: string): string[] | null {
    if (engine === 'postgresql') {
        return type === 'boolean' ? ['true', 'false'] : null
    }

    const listed = /^enum\((.*)\)$/is.exec(type ?? '')

    return listed
        ? [...listed[1].matchAll(/'((?:[^']|'')*)'/g)].map(([, choice]) => choice.replaceAll("''", "'"))
        : null
}

export const writable = (type: string | null, engine: string) =>
    !FIXED[engine === 'postgresql' ? 'postgresql' : 'mysql'].test(type ?? '')

export const oneLineEnding = (text: string) => !/\r/.test(text) || !/(?:^|[^\r])\n|\r(?!\n)/.test(text)

export const longType = (type: string | null) => /text|json|xml|\[\]|char|hstore|vector/i.test(type ?? '')

export function csv(columns: string[], rows: Cell[][]): string {
    const cell = (value: Cell) =>
        value === null ? '' : value === '' || /[",\r\n]/.test(value) ? `"${value.replaceAll('"', '""')}"` : value

    return [columns, ...rows].map((row) => `${row.map(cell).join(',')}\n`).join('')
}

export function saveFile(name: string, content: Blob) {
    const link = document.createElement('a')
    link.href = URL.createObjectURL(content)
    link.download = name
    link.click()
    setTimeout(() => URL.revokeObjectURL(link.href), 60_000)
}

export async function download(url: string, body: Record<string, unknown>, name: string): Promise<Trouble | null> {
    try {
        const response = await sendJson(url, 'POST', body)

        if (response.headers.get('content-type')?.startsWith('text/csv')) {
            saveFile(name, await response.blob())

            return null
        }

        const data = (await response.json().catch(() => null)) as {
            trouble?: Trouble | null
            message?: string
        } | null

        return response.ok ? (data?.trouble ?? UNANSWERED) : refusal(response.status, data?.message)
    } catch {
        return UNANSWERED
    }
}
