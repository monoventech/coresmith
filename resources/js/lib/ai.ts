// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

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

export type AiOff = {
    on: boolean
    off: string | null
    provider: string | null
    used: number | null
    limit: number | null
    resets_at: string | null
}

export type AiSettings = {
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
