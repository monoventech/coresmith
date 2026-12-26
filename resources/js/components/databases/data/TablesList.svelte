<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { Button } from '@/components/ui/button'
    import { Input } from '@/components/ui/input'
    import type { ListedTable, TableList, TableName } from '@/lib/databaseData'
    import { about, tableLabel } from '@/lib/databaseData'
    import { cn } from '@/lib/utils'
    import { Link } from '@inertiajs/svelte'
    import { RefreshCw } from '@lucide/svelte'

    let {
        list,
        chosen,
        reading,
        hrefOf,
        onrefresh
    }: {
        list: TableList
        chosen: TableName | null
        reading: boolean
        hrefOf: (table: ListedTable) => string
        onrefresh: () => void
    } = $props()

    const PAGE = 30
    let typed = $state('')
    let turned = $state<number | null>(null)

    const current = $derived(chosen === null ? null : tableLabel(chosen))
    const wanted = $derived(typed.trim().toLowerCase())
    const found = $derived(list.tables.filter((table) => tableLabel(table).toLowerCase().includes(wanted)))
    const last = $derived(Math.max(1, Math.ceil(found.length / PAGE)))
    const holding = $derived(
        Math.floor(
            Math.max(
                0,
                found.findIndex((table) => tableLabel(table) === current)
            ) / PAGE
        ) + 1
    )
    const page = $derived(Math.min(last, turned ?? holding))
    const shown = $derived(found.slice((page - 1) * PAGE, page * PAGE))
</script>

<div class="rounded-xl border border-border bg-card p-3" data-testid="tables-list">
    <div class="flex items-center justify-between gap-2 pl-2.5">
        <h2 class="m-0 text-[13px] font-semibold">
            {list.more
                ? `First ${list.tables.length} tables`
                : `${list.tables.length} ${list.tables.length === 1 ? 'table' : 'tables'}`}
        </h2>
        <Button
            variant="ghost"
            size="icon-sm"
            class="max-lg:size-11"
            aria-label="Read the tables again"
            title="Read the tables again"
            disabled={reading}
            onclick={onrefresh}
        >
            <RefreshCw class={cn(reading && 'motion-safe:animate-spin')} aria-hidden="true" />
        </Button>
    </div>
    {#if list.tables.length > 8}
        <Input
            type="search"
            class="mt-2"
            placeholder="Find a table"
            aria-label="Find a table"
            bind:value={typed}
            oninput={() => (turned = null)}
        />
    {/if}
    {#if found.length === 0}
        <p class="m-0 mt-3 px-2.5 pb-1 text-[12.5px] text-muted-foreground" role="status">
            No table has "{typed.trim()}" in its name.
        </p>
    {:else}
        <ul class="m-0 mt-2 list-none p-0">
            {#each shown as table (tableLabel(table))}
                {const label = $derived(tableLabel(table))}
                <li>
                    <Link
                        href={hrefOf(table)}
                        only={['view']}
                        preserveState
                        preserveScroll
                        aria-current={label === current ? 'true' : undefined}
                        class={cn(
                            'focus-ring flex min-h-8 items-center gap-2 rounded-md px-2.5 py-1 text-[12.5px] no-underline transition-colors duration-(--dur-fast) max-lg:min-h-11',
                            label === current
                                ? 'bg-accent text-accent-foreground'
                                : 'text-foreground hover:bg-accent/60'
                        )}
                    >
                        <span class="min-w-0 flex-1 truncate font-mono" title={label}>{label}</span>
                        {#if table.view}
                            <span class="text-[12px] text-muted-foreground">view</span>
                        {:else if table.rows !== null}
                            <span class="text-[12px] text-muted-foreground tabular-nums">
                                <span class="sr-only">about</span>
                                {about(table.rows)}<span class="sr-only"> {table.rows === 1 ? 'row' : 'rows'}</span>
                            </span>
                        {/if}
                    </Link>
                </li>
            {/each}
        </ul>
    {/if}
    {#if last > 1}
        <div class="mt-2 flex items-center justify-between gap-2 border-t border-border pt-2 pl-2.5">
            <span class="text-[12px] text-muted-foreground tabular-nums">{page} of {last}</span>
            <div class="flex gap-1.5">
                <Button
                    variant="outline"
                    size="sm"
                    class="max-lg:h-11"
                    disabled={page === 1}
                    onclick={() => (turned = page - 1)}
                >
                    Previous
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    class="max-lg:h-11"
                    disabled={page === last}
                    onclick={() => (turned = page + 1)}
                >
                    Next
                </Button>
            </div>
        </div>
    {/if}
</div>
