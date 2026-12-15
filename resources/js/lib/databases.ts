import type { StateTone } from '@/lib/fleet'
import type { Pages } from '@/lib/paging'

export type BackupRow = { stamp: string; when: string; size: string; on_server: boolean; in_s3: boolean }

export type BackupList = { rows: BackupRow[]; pages?: Pages; server_error: string | null; s3_error: string | null }

export type BackupSchedule = { every: 'night' | 'hour'; kept: number; last: string | null; error: string | null }

export type RestoreState = {
    state: 'running' | 'done' | 'failed'
    when: string
    step: string | null
    error: string | null
}

export type RestoreApp = { id: string; name: string; uses: boolean; running: boolean }

export function restoreStep(step: string | null, database: string): string {
    switch (step) {
        case 'backing_up':
            return `Backing up ${database} as it is now.`
        case 'copying':
            return 'Getting the backup ready.'
        case 'stopping':
            return 'Stopping apps.'
        case 'restoring':
            return `Replacing what's in ${database}.`
        case 'starting':
            return 'Starting apps again.'
        default:
            return 'Waiting to start.'
    }
}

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
