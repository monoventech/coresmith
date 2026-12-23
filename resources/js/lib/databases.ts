import type { StateTone } from '@/lib/fleet'
import type { Pages } from '@/lib/paging'

export type BackupRow = {
    stamp: string
    when: string
    size: string
    on_server: boolean
    in_s3: boolean
    note?: string | null
}

export type BackupList = { rows: BackupRow[]; pages?: Pages; server_error: string | null; s3_error: string | null }

export type AppSettings = {
    state: 'older' | 'restarting' | 'failed' | 'unsure' | 'away'
    error: string | null
    server?: string
    follows?: boolean
}

export type ConnectedApp = {
    name: string
    href: string
    server?: string | null
    away?: boolean
    runs?: boolean
    settings?: AppSettings | null
    left?: boolean
    can_restart?: boolean
    disconnect_href?: string | null
    link?: { state: 'linking' | 'linked' | 'failed'; error: string | null; retry: string | null } | null
}

export type BackupSchedule = { every: 'night' | 'hour'; kept: number; last: string | null; error: string | null }

export type SwitchingApp = {
    name: string
    href: string
    state: 'switching' | 'failed' | null
    error: string | null
    away: string | null
}

export type RestoreState = {
    state: 'running' | 'done' | 'failed'
    when: string
    step: string | null
    error: string | null
    copy_of: string | null
    apps: SwitchingApp[]
    back?: boolean
    import: string | null
    left: string[]
}

export function listed(names: string[]): string {
    return new Intl.ListFormat('en-GB', { style: 'long', type: 'conjunction' }).format(names)
}

export function some(names: string[], shown = 4): string {
    return listed(names.length > shown + 1 ? [...names.slice(0, shown), `${names.length - shown} more`] : names)
}

export type RestorePlace = { id: string; name: string; reason: string | null }

export type DeletedDatabaseRow = {
    id: string
    name: string
    type: string
    deleted_on: string
    kept_until: string
    href: string
}

export type HiddenColumn = { schema: string | null; table: string; column: string; as: 'email' | 'text' | 'empty' }

export type TestCopyColumns =
    | { tables: { schema: string | null; name: string; columns: string[] }[]; suggested: HiddenColumn[] }
    | { error: string }

export type TestCopySource = {
    role: 'source'
    server: string
    newest: { here: string | null; bucket: string | null }
    refusal: string | null
    copies: {
        id: string
        name: string
        href: string
        server: string | null
        hides: number
        when: string | null
        state: string
    }[]
    columns_href: string
    store_href: string
    moment: boolean
}

export type TestCopyOf = {
    role: 'copy'
    source: { name: string; href: string | null } | null
    source_name: string
    hides: (HiddenColumn & { label: string })[]
    when: string | null
    refusal: string | null
    elsewhere: boolean
    refresh_href: string | null
    columns_href: string | null
}

export function hiddenKey(hide: Pick<HiddenColumn, 'schema' | 'table' | 'column'>): string {
    return [hide.schema ?? '', hide.table, hide.column].join('\u0000')
}

export function hiddenLabel(hide: Pick<HiddenColumn, 'schema' | 'table' | 'column'>): string {
    return [hide.schema, hide.table, hide.column].filter((part) => part !== null).join('.')
}

export function firstPlace(places: RestorePlace[]): string {
    return places.find((place) => place.reason === null)?.id ?? ''
}

export function placesForBackup(places: RestorePlace[], serverId: string, row: BackupRow | null): RestorePlace[] {
    return places.map((place) =>
        place.reason !== null || place.id === serverId || row?.in_s3
            ? place
            : { ...place, reason: "this backup isn't in S3" }
    )
}

export type RestoreApp = { id: string; name: string; uses: boolean; running: boolean }

export function appsToStop(apps: RestoreApp[]): string[] {
    return apps.filter((app) => app.running && app.uses).map((app) => app.id)
}

export type SqliteFiles = {
    app: string
    href: string
    running: boolean
    files: { path: string; size: string }[]
    more: number
    rails: boolean
}

export function restoreStep(step: string | null, database: string, copy = false, back = false): string {
    switch (step) {
        case 'bringing':
            return `Copying the data over. ${database} stays as it is until that's done.`
        case 'backing_up':
            return `Backing up ${database} as it is now.`
        case 'copying':
            return 'Getting the backup ready.'
        case 'rebuilding':
            return 'Rebuilding that moment from the copies in your bucket. The more data there is, the longer it takes.'
        case 'stopping':
            return 'Stopping apps.'
        case 'hiding':
            return "Hiding personal data. Nobody can sign in to the copy until it's done."
        case 'restoring':
            return back
                ? 'Loading it into the new database.'
                : copy
                  ? 'Loading the backup.'
                  : `Replacing what's in ${database}.`
        case 'starting':
            return 'Starting apps again.'
        default:
            return 'Waiting to start.'
    }
}

export type DatabaseHistory = {
    engine: string
    restarts: boolean
    state: 'off' | 'starting' | 'on' | 'failed' | 'stopping'
    error: string | null
    plan_note: string | null
    needs_bucket: boolean
    windows: { from: string; until: string }[]
    starting_up: boolean
    room: string | null
    can_change: boolean
    can_turn_off: boolean
    can_go_back: boolean
    test_copy: boolean
    places: RestorePlace[]
}

export type DatabasePool = {
    state: 'off' | 'starting' | 'on' | 'failed' | 'ending'
    changing: boolean
    stopped: boolean
    error: string | null
    mode: 'session' | 'transaction'
    size: number
    usual: number
    fewest: number
    most: number
    port: number
    to_restart: string[]
    more_to_restart: number
    restarting: boolean
    can_restart: boolean
    to_edit: string[]
    can_change: boolean
}

export type PoolNumbers = { clients: number; waiting: number; busy: number; open: number }

export type ExpectedDatabase = {
    key: string
    lead: string
    detail: string
    field: 'database' | 'redis'
    create: { value: string; label: string } | null
    existing: { value: string; label: string }[]
}

export function databaseState(status: string, backupsFailing = false): { key: string; label: string; tone: StateTone } {
    switch (status) {
        case 'active':
            return backupsFailing
                ? { key: 'not-backed-up', label: 'Not backed up', tone: 'warning' }
                : { key: 'ready', label: 'Ready', tone: 'success' }
        case 'creating':
            return { key: 'creating', label: 'Creating', tone: 'accent' }
        case 'failed':
            return { key: 'failed', label: 'Not created', tone: 'destructive' }
        case 'down':
            return { key: 'down', label: 'Not running', tone: 'destructive' }
        case 'away':
            return { key: 'away', label: 'Unreachable', tone: 'destructive' }
        default:
            return { key: status, label: status, tone: 'default' }
    }
}

export type RedisSettings = {
    role: string
    roles: { value: string; label: string; description: string }[]
    memory_mb: number
    default_mb: number
    smallest_mb: number
    largest_mb: number
    read: boolean
    used_mb: number | null
    applied: boolean
    error: string | null
    can_change: boolean
}

export type EngineSettings = {
    name: string
    memory_mb: number
    max_connections: number
    suggested_mb: number
    smallest_mb: number
    largest_mb: number
    step_mb: number
    fewest: number
    pooling: boolean
    most: number
    restarts: boolean
    changing: boolean
    upgrading: boolean
    error: string | null
    can_change: boolean
}

export type EngineVersion = {
    type: string
    name: string
    current: string
    newer: number[]
    note: string | null
    labels: Record<number, string>
    state: 'running' | 'done' | 'failed' | null
    back: boolean
    step: string | null
    from: number | null
    to: number | null
    error: string | null
    when: string | null
    kept: number | null
    kept_until: string | null
    apps: RestoreApp[]
    can_change: boolean
}

export type DatabaseExtensions = {
    on: { name: string; label: string; about: string | null; version: string; can_turn_off: boolean }[]
    offered: { name: string; label: string; about: string }[]
    restarts: string[]
    change: { state: 'running' | 'failed'; label: string; on: boolean; error: string | null } | null
    can_change: boolean
}

export type DatabaseReplica = {
    engine: string
    state: 'off' | 'starting' | 'copying' | 'following' | 'switching' | 'returning' | 'stopping' | 'failed'
    stuck: boolean
    plan_note: string | null
    restarts?: boolean
    places: { id: string; name: string; reason: string | null }[]
    left: string[]
    can_change: boolean
    on: { name: string; href: string | null } | null
    error: string | null
    progress: number | null
    size: string | null
    behind: string | null
    catching_up: boolean
    current_until: string | null
    down: boolean
    address: { here: string; elsewhere: string | null } | null
    switch: { step: string | null; error: string | null; when: string | null; from: string | null } | null
    apps: { name: string; href: string; error: string | null }[]
    unlinked: string[]
}

export type DatabaseUsers = {
    rows: { id: string; name: string; access: string }[]
    accesses: { value: string; label: string; description: string }[]
    full: boolean
    can_change: boolean
}

export type StoppedEngine = { name: string; since: string | null; error: string | null; can_start: boolean }

export function megabytes(value: number): string {
    return `${value.toLocaleString('en-GB')}\u00a0MB`
}

export type QueryRow = {
    id: string
    sql: string
    calls: string
    average: string
    total: string
    share: number
    rows: string
    hint: string | null
}

export type QuerySummary = {
    state: 'reading' | 'unread' | 'off' | 'read'
    engine: string
    since: string | null
    count: number
    rows: QueryRow[]
    can_turn_on: boolean
    turns_on: boolean
}

export type QueryList = QuerySummary & {
    sort: string
    sorts: { value: string; label: string }[]
    pages: Pages
    most: number
}

export function oneLine(sql: string): string {
    return sql.replace(/\s+/g, ' ').trim()
}

export type DatabaseHealth = {
    state: 'reading' | 'unread' | 'read'
    size: string | null
    version: string | null
    running: string | null
    connections: number | null
    max_connections: number | null
    crowded: boolean
    tables: { name: string; rows: number; size: string; share: number }[]
}

export type DatabaseTunnel = {
    user: string
    host: string
    port: number
    local_port: number
    own_machine: boolean
    signs_in: boolean
    allowed: boolean
}

export type Connectable = {
    name: string
    type: string
    db_user: string | null
    host: string
    port: number
}

export function databaseUrl(
    database: Connectable,
    password: string | null,
    { host, port }: { host: string; port: number } = database
): string {
    const secret = password === null ? '' : `:${encodeURIComponent(password)}`

    return database.type === 'redis'
        ? `redis://${secret === '' ? '' : `${secret}@`}${host}:${port}`
        : `${database.type}://${database.db_user}${secret}@${host}:${port}/${database.name}`
}

export function tunnelCommand(tunnel: DatabaseTunnel, database: Connectable): string {
    const port = tunnel.port === 22 ? '' : ` -p ${tunnel.port}`

    return `ssh -N${port} -L ${tunnel.local_port}:127.0.0.1:${database.port} ${tunnel.user}@${tunnel.host}`
}

export function tablePlusUrl(tunnel: DatabaseTunnel, database: Connectable, password: string | null): string {
    const host = tunnel.host.includes(':') ? `[${tunnel.host}]` : tunnel.host
    const [scheme, rest] = databaseUrl(database, password, { host: '127.0.0.1', port: database.port }).split('://')
    const name = encodeURIComponent(database.name)

    return `${scheme}+ssh://${encodeURIComponent(tunnel.user)}@${host}:${tunnel.port}/${rest}?name=${name}&usePrivateKey=true`
}

const CHECK_TABLES = 5000

export async function hasNoTables(href: string): Promise<boolean | null> {
    try {
        const response = await fetch(href, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            signal: AbortSignal.timeout(CHECK_TABLES)
        })

        return response.ok ? ((await response.json()) as { empty: boolean | null }).empty : null
    } catch {
        return null
    }
}
