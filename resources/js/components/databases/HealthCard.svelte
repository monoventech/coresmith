<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import type { DatabaseHealth } from '@/lib/databases'
    import { cn } from '@/lib/utils'
    import { Link } from '@inertiajs/svelte'

    let {
        health,
        databaseName,
        serverName,
        gaveUp,
        canRaise = false,
        dataHref = null,
        logsHref = null,
        stopped = null
    }: {
        health: DatabaseHealth
        databaseName: string
        serverName: string
        gaveUp: boolean
        canRaise?: boolean
        dataHref?: string | null
        logsHref?: string | null
        stopped?: string | null
    } = $props()

    function rowsOf(name: string): string {
        const [schema, table] = name.includes('.') ? name.split(/\.(.*)/s) : [null, name]

        return `${dataHref}?${new URLSearchParams({ table, ...(schema ? { schema } : {}) })}`
    }

    const count = new Intl.NumberFormat('en-GB')
    const engine = $derived(health.version?.split(' ')[0])
    const facts = $derived([
        { label: 'Size', value: health.size, warn: false },
        { label: 'Connections', value: `${health.connections} of ${health.max_connections}`, warn: health.crowded },
        { label: 'Version', value: health.version, warn: false },
        { label: 'Running for', value: health.running, warn: false }
    ])
</script>

<div class="min-w-0 rounded-xl border border-border bg-card px-5.5 py-5" data-testid="health-card">
    <div class="mb-1 flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
        <h3 class="type-h3 m-0">Right now</h3>
        {#if logsHref}
            <Link
                href={logsHref}
                class="focus-ring rounded-sm text-[12.5px] font-medium text-primary-strong max-sm:py-3.5"
            >
                See the engine's log
            </Link>
        {/if}
    </div>
    {#if stopped}
        <p class="m-0 text-[12.5px] text-muted-foreground" data-testid="health-stopped">
            There's nothing to read while {stopped} is stopped.
        </p>
    {:else if health.state !== 'read'}
        <p class="m-0 text-[12.5px] text-muted-foreground" data-testid="health-waiting">
            {health.state === 'unread' || gaveUp
                ? `Coresmith couldn't read ${databaseName} just now. Check ${serverName} is online, then reload the page.`
                : `Reading ${databaseName}…`}
        </p>
    {:else}
        <dl class="m-0 mt-3 flex flex-wrap justify-between gap-x-6 gap-y-3 max-sm:grid max-sm:grid-cols-2">
            {#each facts as fact (fact.label)}
                <div class="min-w-0">
                    <dt class="text-[12px] text-muted-foreground">{fact.label}</dt>
                    <dd
                        class={cn('m-0 mt-0.5 text-[13.5px] font-medium', fact.warn && 'text-warning-strong')}
                        data-testid="health-{fact.label.toLowerCase().replace(' ', '-')}"
                    >
                        {fact.value}
                    </dd>
                </div>
            {/each}
        </dl>
        {#if health.crowded}
            <p class="m-0 mt-3 text-[12.5px] text-warning-strong" data-testid="health-crowded">
                {engine} on {serverName} has almost no connections left. When it runs out, apps can't reach their databases.
                {#if canRaise}
                    Raise the limit under <a
                        href="#settings"
                        class="focus-ring rounded-sm font-medium text-primary-strong underline-offset-4 hover:underline max-sm:py-3.5"
                    >
                        Memory and connections
                    </a>.
                {/if}
            </p>
        {/if}
        {#if health.tables.length > 0}
            <h4 class="type-caption m-0 mt-5 mb-1 text-muted-foreground">Biggest tables</h4>
            <ul class="m-0 list-none p-0" data-testid="health-tables">
                {#each health.tables as table (table.name)}
                    <li class="border-t border-border py-2">
                        <div class="flex items-baseline gap-3 text-[12.5px]">
                            {#if dataHref}
                                <Link
                                    href={rowsOf(table.name)}
                                    class="focus-ring min-w-0 flex-1 truncate rounded-sm font-mono text-primary-strong underline-offset-4 hover:underline max-sm:py-3.5"
                                    title="See the rows of {table.name}"
                                >
                                    {table.name}
                                </Link>
                            {:else}
                                <span class="min-w-0 flex-1 truncate font-mono" title={table.name}>{table.name}</span>
                            {/if}
                            <span class="text-muted-foreground">
                                {count.format(table.rows)}
                                {table.rows === 1 ? 'row' : 'rows'}
                            </span>
                            <span class="w-18 text-right tabular-nums">{table.size}</span>
                        </div>
                        <div class="mt-1.5 h-1 overflow-hidden rounded-full bg-muted" aria-hidden="true">
                            <div class="h-full rounded-full bg-muted-foreground/60" style:width="{table.share}%"></div>
                        </div>
                    </li>
                {/each}
            </ul>
            <p class="m-0 mt-2 text-[12px] text-muted-foreground">
                Sizes include indexes. Row counts are the database's own estimates.
            </p>
        {:else}
            <p class="m-0 mt-4 text-[12.5px] text-muted-foreground">It has no tables yet.</p>
        {/if}
    {/if}
</div>
