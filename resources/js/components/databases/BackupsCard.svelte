<script lang="ts">
    import Pager from '@/components/Pager.svelte'
    import { Button, buttonVariants } from '@/components/ui/button'
    import * as DropdownMenu from '@/components/ui/dropdown-menu'
    import type { BackupList, BackupRow, BackupSchedule, RestoreState } from '@/lib/databases'
    import { restoreStep } from '@/lib/databases'
    import { cn } from '@/lib/utils'
    import { EllipsisVertical } from '@lucide/svelte'

    let {
        serverName,
        databaseName,
        backups,
        schedule = null,
        restore,
        s3,
        canRestore,
        canBackup,
        canCopy = false,
        downloadHref = null,
        gaveUp,
        description = null,
        emptyText = null,
        action = null,
        onRestore,
        onCopy,
        onBackup
    }: {
        serverName: string
        databaseName: string
        backups: BackupList | null | undefined
        schedule?: BackupSchedule | null
        restore: RestoreState | null
        s3: boolean
        canRestore: boolean
        canBackup: boolean
        canCopy?: boolean
        downloadHref?: ((row: BackupRow) => string) | null
        gaveUp: boolean
        description?: string | null
        emptyText?: string | null
        action?: { label: string; aria: (when: string) => string } | null
        onRestore: (row: BackupRow) => void
        onCopy: (row: BackupRow) => void
        onBackup: () => void
    } = $props()

    const running = $derived(restore?.state === 'running')
    const when = $derived(schedule?.every === 'hour' ? 'at half past every hour' : 'every night at 02:30')
    const first = $derived(schedule?.every === 'hour' ? 'at half past the hour' : 'tonight at 02:30')

    function where(row: BackupRow): string {
        if (row.on_server && row.in_s3) {
            return `on ${serverName} and in S3`
        }

        return row.on_server ? `on ${serverName}` : 'in S3'
    }
</script>

<div class="rounded-xl border border-border bg-card px-5.5 py-5" data-testid="backups-card">
    <h3 class="type-h3 m-0 mb-1">Saved backups</h3>
    <p class="mb-3 text-[12.5px] text-muted-foreground" data-testid="backups-schedule">
        {#if description}{description}{:else}Coresmith backs up {databaseName}
            {when} and keeps the newest {schedule?.kept} on {serverName}{s3 ? ', with a copy of each in S3' : ''}.
            Restoring replaces everything in {databaseName}.{/if}
    </p>

    {#if schedule?.error}
        <p class="tint-warning m-0 mb-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]" data-testid="backup-error">
            {schedule?.error}
        </p>
    {/if}

    {#if restore}
        <div
            class={cn(
                'mb-3 rounded-lg border px-3.5 py-2.5 text-[12.5px] leading-normal',
                restore.state === 'failed'
                    ? 'tint-destructive'
                    : restore.state === 'done'
                      ? 'tint-success'
                      : 'tint-primary'
            )}
            role="status"
            data-testid="restore-status"
        >
            {#if restore.state === 'running'}
                <p class="m-0 font-medium">
                    {#if restore.import}Importing data from {restore.import}…{:else if restore.back}Making {databaseName}
                        as
                        {restore.copy_of} was at {restore.when} UTC…{:else if restore.copy_of}Filling {databaseName}
                        from the {restore.when} backup of {restore.copy_of}…{:else}Restoring {databaseName} from {restore.when}…{/if}
                </p>
                <p class="m-0 mt-0.5">{restoreStep(restore.step, databaseName, !!restore.copy_of, restore.back)}</p>
            {:else if restore.state === 'done'}
                <p class="m-0">
                    {#if restore.import}{databaseName} now holds the data from {restore.import}.{:else if restore.back}{databaseName}
                        holds {restore.copy_of} as it was at {restore.when} UTC.{:else if restore.copy_of}{databaseName}
                        now holds the {restore.when} backup of {restore.copy_of}.{:else}Restored {databaseName} from {restore.when}.{/if}
                </p>
                {#if restore.left?.length}
                    <p class="m-0 mt-0.5" data-testid="import-left">
                        {serverName} doesn't have {restore.left.join(', ')}, which the other database used. Coresmith
                        left {restore.left.length === 1 ? 'it' : 'them'} out.
                    </p>
                {/if}
            {:else}
                <p class="m-0">{restore.error}</p>
            {/if}
        </div>
    {/if}

    {#if !backups}
        <p class="m-0 text-[12.5px] text-muted-foreground" data-testid="backups-loading">
            {gaveUp ? "Coresmith couldn't list the backups yet. Reload the page to try again." : 'Listing backups…'}
        </p>
    {:else}
        {#if backups.server_error}
            <p class="m-0 mb-2 text-[12.5px] text-muted-foreground" data-testid="backups-server-error">
                {backups.server_error}
            </p>
        {/if}
        {#if backups.s3_error}
            <p
                class="tint-warning m-0 mb-2 rounded-lg border px-3.5 py-2.5 text-[12.5px]"
                data-testid="backups-s3-error"
            >
                {backups.s3_error}
            </p>
        {/if}

        {#if backups.rows.length > 0}
            <div class="flex flex-col" data-testid="backups-list">
                {#each backups.rows as row (row.stamp)}
                    <div class="flex min-h-11 items-center gap-3 border-t border-border" data-testid="backup-row">
                        <span class="min-w-0 flex-1 font-mono text-[12.5px] text-muted-foreground">
                            <span class="text-foreground">{row.when}</span> · {row.size} · {where(row)}{row.note
                                ? ` · ${row.note}`
                                : ''}
                        </span>
                        {#if canRestore}
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={running}
                                aria-label={action ? action.aria(row.when) : `Restore the backup from ${row.when}`}
                                onclick={() => onRestore(row)}
                            >
                                {action?.label ?? 'Restore'}
                            </Button>
                        {/if}
                        {#if canCopy || downloadHref}
                            <DropdownMenu.Root>
                                <DropdownMenu.Trigger
                                    class={cn(
                                        buttonVariants({ variant: 'ghost', size: 'icon-sm' }),
                                        'max-sm:size-11 pointer-coarse:size-11'
                                    )}
                                    aria-label="More for the backup from {row.when}"
                                >
                                    <EllipsisVertical class="size-4" aria-hidden="true" />
                                </DropdownMenu.Trigger>
                                <DropdownMenu.Content align="end" class="min-w-60">
                                    {#if canCopy}
                                        <DropdownMenu.Item disabled={running} onSelect={() => onCopy(row)}>
                                            Restore as a new database
                                        </DropdownMenu.Item>
                                    {/if}
                                    {#if downloadHref}
                                        <DropdownMenu.Item onSelect={() => window.location.assign(downloadHref(row))}>
                                            Download
                                        </DropdownMenu.Item>
                                    {/if}
                                </DropdownMenu.Content>
                            </DropdownMenu.Root>
                        {/if}
                    </div>
                {/each}
            </div>
            {#if backups.pages}
                <Pager
                    pages={backups.pages}
                    label="Backup pages"
                    noun="backups"
                    only={['backups']}
                    preserveScroll
                    class="border-t border-border pt-3"
                />
            {/if}
        {:else if !backups.server_error}
            <p class="m-0 text-[12.5px] text-muted-foreground" data-testid="backups-empty">
                {emptyText ?? `No backups yet. The first one runs ${first}.`}
            </p>
            {#if canBackup}
                <div class="mt-3">
                    <Button variant="outline" size="sm" disabled={running} onclick={onBackup}>Back up now</Button>
                </div>
            {/if}
        {/if}
    {/if}
</div>
