<script module lang="ts">
    export const layout = { detail: true }
</script>

<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import AppHead from '@/components/AppHead.svelte'
    import BackLink from '@/components/BackLink.svelte'
    import DataTrouble from '@/components/databases/data/DataTrouble.svelte'
    import SqlConsole from '@/components/databases/data/SqlConsole.svelte'
    import TableRows from '@/components/databases/data/TableRows.svelte'
    import TablesList from '@/components/databases/data/TablesList.svelte'
    import PageTabs from '@/components/PageTabs.svelte'
    import { Button } from '@/components/ui/button'
    import { Skeleton } from '@/components/ui/skeleton'
    import type { AiButton } from '@/lib/ai'
    import type { DataLimits, DataUrls, DataView, SavedQuery, TableList, TableName, Trouble } from '@/lib/databaseData'
    import { ask, tableLabel } from '@/lib/databaseData'
    import { cn } from '@/lib/utils'
    import { onMount, untrack } from 'svelte'

    let {
        server,
        database,
        urls,
        ai,
        queries,
        view,
        blocked,
        limits
    }: {
        server: { name: string }
        database: { name: string; type: string; href: string }
        urls: DataUrls
        ai: AiButton
        queries: SavedQuery[]
        view: DataView
        blocked: Trouble | null
        limits: DataLimits
    } = $props()

    let list = $state<TableList | null>(null)
    let trouble = $state<Trouble | null>(null)
    let reading = $state(false)
    let stale = $state(0)
    let changed = $state(false)
    let sql = $state(untrack(() => view.starter ?? ''))
    let sqlTab = $state<ReturnType<typeof SqlConsole> | null>(null)
    let wroteSql = $state(untrack(() => view.tab === 'sql'))

    const table = $derived(
        view.table === null
            ? null
            : (list?.tables.find((each) => tableLabel(each) === tableLabel(view.table as TableName)) ?? null)
    )

    function hrefOf(change: { table?: TableName; page?: number; sort?: string | null; descending?: boolean }): string {
        const named = change.table ?? view.table
        const same = change.table === undefined
        const sort = 'sort' in change ? change.sort : same ? view.sort : null
        const descending = 'sort' in change ? change.descending : same && view.descending
        const query = new URLSearchParams({
            ...(named ? { table: named.name } : {}),
            ...(named?.schema ? { schema: named.schema } : {}),
            ...(sort ? { sort } : {}),
            ...(sort && descending ? { dir: 'desc' } : {}),
            ...(change.page && change.page > 1 ? { page: String(change.page) } : {})
        })

        return query.size > 0 ? `${urls.page}?${query}` : urls.page
    }

    const tabs = $derived([
        { label: 'Tables', href: hrefOf({ page: view.page }), current: view.tab === 'tables' },
        { label: 'SQL', href: `${urls.page}?tab=sql`, current: view.tab === 'sql' }
    ])

    async function readTables(fresh = false) {
        reading = true

        const reply = await ask<TableList>(`${urls.tables}${fresh ? '?fresh=1' : ''}`)

        reading = false
        trouble = reply.trouble
        list = reply.trouble ? null : reply.answer
    }

    onMount(() => {
        if (blocked === null) {
            void readTables()
        }
    })

    $effect(() => {
        if (view.tab === 'sql') {
            wroteSql = true
        } else if (changed) {
            changed = false
            untrack(() => {
                stale += 1
                void readTables(true)
            })
        }
    })
</script>

<AppHead title="Data in {database.name}" />

<BackLink href={database.href} label={database.name} />

<div class="mb-4">
    <h1 class="type-h1 m-0">Data</h1>
    <p class="type-body-sm mt-1.5 mb-0 text-muted-foreground">
        <span class="font-mono">{database.name}</span> · on {server.name}
    </p>
</div>

{#if blocked}
    <p class="type-body-sm m-0 text-muted-foreground" role="status" data-testid="data-blocked">{blocked.text}</p>
{:else}
    <PageTabs {tabs} label="Data" stay={['view']} class="mb-5" />

    <div class={cn(view.tab === 'sql' && 'hidden')}>
        {#if trouble}
            <DataTrouble {trouble}>
                {#snippet action()}
                    <Button
                        variant="outline"
                        size="sm"
                        class="max-sm:h-11"
                        disabled={reading}
                        onclick={() => readTables()}>{reading ? 'Trying…' : 'Try again'}</Button
                    >
                {/snippet}
            </DataTrouble>
        {:else if list === null}
            <p class="sr-only" role="status">Reading the tables of {database.name}…</p>
            <div class="grid gap-4 lg:grid-cols-[15rem_minmax(0,1fr)]" aria-hidden="true">
                <Skeleton class="h-72 rounded-xl" />
                <Skeleton class="h-72 rounded-xl max-lg:hidden" />
            </div>
        {:else if list.tables.length === 0}
            <p class="type-body-sm m-0 text-muted-foreground" data-testid="data-no-tables">
                {database.name} has no tables yet. Deploy an app that makes some, or write the SQL yourself.
            </p>
        {:else}
            <div class="grid items-start gap-4 lg:grid-cols-[15rem_minmax(0,1fr)]">
                <div class={cn('min-w-0', view.table && 'max-lg:hidden')}>
                    <TablesList
                        {list}
                        chosen={view.table}
                        {reading}
                        hrefOf={(each) => hrefOf({ table: { schema: each.schema, name: each.name } })}
                        onrefresh={() => readTables(true)}
                    />
                </div>
                <div class={cn('min-w-0', !view.table && 'max-lg:hidden')}>
                    {#if table}
                        {#key tableLabel(table)}
                            <TableRows
                                {urls}
                                engine={database.type}
                                {table}
                                {view}
                                {limits}
                                {stale}
                                {hrefOf}
                                onsql={(starter) => (sqlTab ? sqlTab.put(starter) : (sql = starter))}
                            />
                        {/key}
                    {:else if view.table}
                        <DataTrouble
                            trouble={{
                                kind: 'gone',
                                text: `There's no table called ${tableLabel(view.table)} any more.`,
                                words: null
                            }}
                        />
                    {:else}
                        <p
                            class="m-0 rounded-xl border border-dashed border-border px-5 py-12 text-center text-[13.5px] text-muted-foreground"
                        >
                            Pick a table to see its rows.
                        </p>
                    {/if}
                </div>
            </div>
        {/if}
    </div>

    {#if wroteSql}
        <div class={cn(view.tab !== 'sql' && 'hidden')}>
            <SqlConsole
                bind:this={sqlTab}
                {database}
                {urls}
                {ai}
                {queries}
                tables={list?.tables ?? []}
                {limits}
                bind:sql
                onchanged={() => (changed = true)}
            />
        </div>
    {/if}
{/if}
