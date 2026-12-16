<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import QueriesOff from '@/components/databases/QueriesOff.svelte'
    import type { QuerySummary } from '@/lib/databases'
    import { oneLine } from '@/lib/databases'
    import { Link } from '@inertiajs/svelte'

    let {
        queries,
        external,
        databaseName,
        serverName,
        href,
        turnOnHref,
        gaveUp
    }: {
        queries: QuerySummary
        external: boolean
        databaseName: string
        serverName: string
        href: string
        turnOnHref: string
        gaveUp: boolean
    } = $props()
</script>

<div class="rounded-xl border border-border bg-card px-5.5 py-5" data-testid="queries-card">
    <div class="mb-1 flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
        <h3 class="type-h3 m-0">Slow queries</h3>
        {#if queries.state === 'read' && queries.count > queries.rows.length}
            <Link {href} class="focus-ring rounded-sm text-[12.5px] font-medium text-primary-strong max-sm:py-3.5"
                >See all {queries.count}</Link
            >
        {/if}
    </div>
    {#if queries.state === 'off'}
        <QueriesOff {queries} {external} {serverName} href={turnOnHref} />
    {:else if queries.state !== 'read'}
        <p class="m-0 text-[12.5px] text-muted-foreground" data-testid="queries-waiting">
            {queries.state === 'unread' || gaveUp
                ? `Coresmith couldn't read its queries just now. Check ${serverName} is online, then reload the page.`
                : 'Reading its queries…'}
        </p>
    {:else if queries.rows.length === 0}
        <p class="m-0 text-[12.5px] text-muted-foreground">No queries yet. They show up as apps use {databaseName}.</p>
    {:else}
        <p class="m-0 mb-2 text-[12.5px] text-muted-foreground">
            What took the most time{queries.since ? ` since ${queries.since}` : ''}.
        </p>
        <ul class="m-0 list-none p-0">
            {#each queries.rows as query (query.id)}
                <li class="border-t border-border py-2.5" data-testid="query-row">
                    <p class="m-0 truncate font-mono text-[12.5px]" title={oneLine(query.sql)}>{oneLine(query.sql)}</p>
                    <p class="m-0 mt-1 text-[12px] text-muted-foreground">
                        {query.average} each · {query.calls}
                        {query.calls === '1' ? 'run' : 'runs'} · {query.share}% of the time
                    </p>
                </li>
            {/each}
        </ul>
        {#if queries.count <= queries.rows.length}
            <Link {href} class="focus-ring rounded-sm text-[12.5px] font-medium text-primary-strong max-sm:py-3.5"
                >See them in full</Link
            >
        {/if}
    {/if}
</div>
