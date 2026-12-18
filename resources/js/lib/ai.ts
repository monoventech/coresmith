// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import { sendJson as send } from '@/lib/http'

export type AiProviderTypeOption = {
    value: string
    label: string
    name: string
    key: 'required' | 'optional'
    needs_address: boolean
    keys_url: string | null
    suggested: { main: string | null; small: string | null }
}

export type AiModelOption = { id: string; label: string }

export type AiProviderRow = {
    id: string
    type: string
    label: string
    name: string
    key_hint: string | null
    base_url: string | null
    models: AiModelOption[]
    checked_on: string | null
    refused: boolean
    console_url: string | null
}

export type AiModelPick = { provider_id: string; model: string }

export type AiUsageRow = { model: string; label: string; answers: number; input: number; output: number }

export type AiUpgrade = { label: string; href: string }

export type AiOff = {
    on: boolean
    off: string | null
    provider: string | null
    used: number | null
    limit: number | null
    resets_at: string | null
}

export type AiSource = {
    description: string
    locked: boolean
    upgrade: AiUpgrade | null
}

export type AiSettings = {
    cloud: boolean
    source: AiSource | null
    can_manage: boolean
    enabled: boolean
    status: AiOff
    types: AiProviderTypeOption[]
    providers: AiProviderRow[]
    main: AiModelPick | null
    small: AiModelPick | null
    usage: AiUsageRow[]
}

export function count(n: number, one: string, many: string): string {
    return `${new Intl.NumberFormat('en').format(n)} ${n === 1 ? one : many}`
}

export type AiSettingLink = { key: string; label: string; href: string } | null

export type AiEvidence = { line: number; text: string }

export type AiDeployAnswer = {
    cause: string
    steps: string[]
    evidence: AiEvidence[]
    confidence: 'high' | 'medium' | 'low'
    setting: AiSettingLink
}

export type AiIssue = {
    group: number
    title: string
    explanation: string
    steps: string[]
    setting: AiSettingLink
    count: number
    first: number | null
    last: number | null
}

export type AiErrorsAnswer = { range: { from: number; to: number } | null; issues: AiIssue[] }

export type AiSuggestion = { field: string; value: string; file: string; line: number | null; why: string }

export type AiCronAnswer = { expression: string; timezone: string; next: string[] }

export type AiDeployScriptAnswer = {
    summary: string
    changes: { line: number; why: string }[]
    script: string | null
    same: boolean
    held: string | null
}

export type AiQueryAnswer = { cause: string; steps: string[]; index: string | null }

export type AiSqlAnswer = { sql: string | null; says: string; changes: boolean }

export type AiButton = { href: string | null; off: string | null; upgrade: AiUpgrade | null }

export type AiState = {
    id: string | null
    status: 'pending' | 'done' | 'failed' | 'refused' | 'off'
    answer: Record<string, unknown> | null
    model: string | null
    seconds: number | null
    error: string | null
    rating: 'up' | 'down' | null
    off: (AiOff & { message: string | null }) | null
}

export type AiPanel = {
    ask: string | null
    off: { message: string; action: string | null; href: string | null; disabled: boolean } | null
    latest: AiState | null
}

const UNREACHABLE = "Coresmith didn't answer. Check your connection, then ask again."

function failed(error: string): AiState {
    return { id: null, status: 'failed', answer: null, model: null, seconds: null, error, rating: null, off: null }
}

async function read(response: Response): Promise<AiState> {
    const data = (await response.json().catch(() => null)) as (Partial<AiState> & { message?: string }) | null

    if (!response.ok || data === null || data.status === undefined) {
        return failed(data?.error ?? (response.status === 422 && data?.message ? data.message : UNREACHABLE))
    }

    return data as AiState
}

export async function ask(url: string, body: Record<string, unknown> = {}): Promise<AiState> {
    try {
        return await read(await send(url, 'POST', body))
    } catch {
        return failed(UNREACHABLE)
    }
}

export function follow(id: string, onChange: (state: AiState) => void): () => void {
    const started = Date.now()
    let stopped = false
    let timer: ReturnType<typeof setTimeout> | null = null

    const poll = async () => {
        if (stopped) {
            return
        }

        let state: AiState

        try {
            state = await read(await send(route('ai.show', id), 'GET'))
        } catch {
            state = failed(UNREACHABLE)
        }

        if (stopped) {
            return
        }

        onChange(state)

        if (state.status === 'pending' && Date.now() - started < 300_000) {
            timer = setTimeout(poll, Date.now() - started < 15_000 ? 1500 : 3000)
        }
    }

    timer = setTimeout(poll, 1500)

    return () => {
        stopped = true

        if (timer) {
            clearTimeout(timer)
        }
    }
}

export async function answerTo(url: string, body: Record<string, unknown>, left?: AbortSignal): Promise<AiState> {
    const state = await ask(url, body)
    const id = state.id

    if (state.status !== 'pending' || id === null || left?.aborted) {
        return state
    }

    return new Promise((resolve) => {
        const stop = follow(id, (next) => {
            if (next.status !== 'pending') {
                stop()
                resolve(next)
            }
        })

        left?.addEventListener('abort', stop)
    })
}

export async function rate(id: string, rating: 'up' | 'down'): Promise<'up' | 'down' | null> {
    try {
        const response = await send(route('ai.rating', id), 'PUT', { rating })
        const data = (await response.json().catch(() => null)) as { rating?: 'up' | 'down' | null } | null

        return response.ok ? (data?.rating ?? rating) : null
    } catch {
        return null
    }
}
