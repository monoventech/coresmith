export type MoveTarget = {
    id: string
    name: string
    usable: boolean
    reason: string | null
    note: string | null
}

export type MoveCheck = {
    read: boolean
    away: boolean
    error: string | null
    files: number
    bytes: number
    sqlite: string[]
    services: string[]
    databases: { id: string; name: string; type: string; shared: boolean }[]
    unmanaged: string[]
    holds_data: boolean
}

export type MovePreview = {
    refusal: string | null
    deployed: boolean
    commit: string | null
    servers: MoveTarget[]
    domains: { host: string; coresmith: boolean }[]
    check: MoveCheck
    data: string | null
    copies: string[]
    stays: string[]
}

export type AppMove = {
    state: 'copying' | 'deploying' | 'cut_over' | 'finished' | 'cancelled' | 'failed'
    from: string | null
    to: string | null
    failure: string | null
    release: string | null
    cancelling: boolean
    paused: boolean
    away?: boolean
    deploy_href: string | null
    cancel_href: string | null
    finish_href: string | null
    waiting: string[]
    notes: string[]
}
