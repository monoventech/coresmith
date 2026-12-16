<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import DataGrid from '@/components/databases/data/DataGrid.svelte'
    import DataTrouble from '@/components/databases/data/DataTrouble.svelte'
    import RowSheet from '@/components/databases/data/RowSheet.svelte'
    import { Button, buttonVariants } from '@/components/ui/button'
    import { Input } from '@/components/ui/input'
    import { NativeSelect } from '@/components/ui/native-select'
    import { Skeleton } from '@/components/ui/skeleton'
    import type {
        Cell,
        DataLimits,
        DataView,
        GridColumn,
        ListedTable,
        RowFilter,
        TableRows,
        Trouble
    } from '@/lib/databaseData'
    import { ask, keyOf, needsValue, rowRange, tableLabel, TESTS } from '@/lib/databaseData'
    import { cn } from '@/lib/utils'
    import { Link } from '@inertiajs/svelte'
    import { ArrowLeft, ChevronLeft, ChevronRight, ListFilter } from '@lucide/svelte'

    let {
        database,
        serverId,
        table,
        view,
        limits,
        stale,
        listHref,
        hrefOf,
        onsql
    }: {
        database: { id: string; name: string }
        serverId: string
        table: ListedTable
        view: DataView
        limits: DataLimits
        stale: number
        listHref: string
        hrefOf: (change: { page?: number; sort?: string | null; descending?: boolean }) => string
        onsql: (sql: string) => void
    } = $props()

    let answer = $state<TableRows | null>(null)
    let trouble = $state<Trouble | null>(null)
    let reading = $state(true)
    let again = $state(0)
    let filtering = $state(false)
    let draft = $state<RowFilter>({ column: '', test: 'is', value: '' })
    let filter = $state<RowFilter | null>(null)
    let filteredPage = $state(1)
    let opened = $state<number | null>(null)
    let whole = $state<Record<number, Cell[]>>({})
    let missed = $state<number | null>(null)

    const label = $derived(tableLabel(table))
    const columns = $derived<GridColumn[]>(
        table.columns.map(([name, type, key]) => ({ name, type, key: key !== null }))
    )
    const page = $derived(filter ? filteredPage : view.page)
    const asked = $derived(
        JSON.stringify({
            schema: table.schema,
            table: table.name,
            page,
            sort: view.sort,
            descending: view.descending,
            ...(filter ?? {})
        })
    )
    const firstPart = $derived(`The first ${limits.characters.toLocaleString('en-GB')} characters.`)
    const cutIn = $derived(
        opened === null || whole[opened]
            ? []
            : (answer?.cut ?? []).filter(([row]) => row === opened).map(([, column]) => column)
    )
    const step = cn(buttonVariants({ variant: 'outline', size: 'sm' }), 'max-sm:h-11 max-sm:flex-1')

    $effect(() => {
        const request = new AbortController()
        const body = JSON.parse(asked) as Record<string, unknown>

        void again
        void stale
        reading = true

        void ask<TableRows>(route('servers.databases.data.rows', [serverId, database.id]), body, request.signal).then(
            (reply) => {
                if (request.signal.aborted) {
                    return
                }

                reading = false
                trouble = reply.trouble
                answer = reply.trouble ? null : reply.answer
                whole = {}
                opened = null
            }
        )

        return () => request.abort()
    })

    function apply(event: SubmitEvent) {
        event.preventDefault()

        if (draft.column === '') {
            return
        }

        filteredPage = 1
        filter = { ...draft, value: needsValue(draft.test) ? draft.value : '' }
    }

    function clear() {
        filter = null
        filtering = false
        draft = { column: '', test: 'is', value: '' }
    }

    async function open(row: number) {
        opened = row
        missed = null

        const values = answer?.rows[row]
        const key = values ? keyOf(table.columns, values) : null

        if (!values || !key || whole[row] || !answer?.cut.some(([at]) => at === row)) {
            return
        }

        const from = answer
        const reply = await ask<{ row: Cell[] | null }>(route('servers.databases.data.row', [serverId, database.id]), {
            schema: table.schema,
            table: table.name,
            key: JSON.stringify(key)
        })

        if (answer !== from) {
            return
        }

        if (reply.answer?.row) {
            whole[row] = reply.answer.row
        } else if (opened === row) {
            missed = row
        }
    }
</script>

<section class="overflow-hidden rounded-xl border border-border bg-card" aria-label={label} data-testid="table-rows">
    <div class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3">
        <Link
            href={listHref}
            only={['view']}
            preserveState
            class="focus-ring -ml-1 inline-flex min-h-11 items-center gap-1.5 rounded-sm px-1 text-[13px] font-medium text-muted-foreground no-underline lg:hidden"
            ><ArrowLeft class="size-4" aria-hidden="true" />Tables</Link
        >
        <div class="min-w-0 flex-1 max-lg:basis-full">
            <h2 class="m-0 truncate font-mono text-[14px] font-semibold" title={label}>{label}</h2>
            <p class="m-0 mt-0.5 text-[12.5px] text-muted-foreground" role="status" data-testid="rows-range">
                {#if answer}{rowRange(answer)}{table.size ? ` · ${table.size}` : ''}{:else if reading}Reading {label}…{:else}&nbsp;{/if}
            </p>
        </div>
        <div class="flex gap-2">
            <Button
                variant="outline"
                size="sm"
                class="max-sm:h-11"
                aria-expanded={filtering}
                aria-controls="rows-filter"
                onclick={() => (filtering = !filtering)}
                ><ListFilter aria-hidden="true" />{filter ? 'Filtered' : 'Filter'}</Button
            >
            <Link
                href={route('servers.databases.data.index', [
                    serverId,
                    database.id,
                    { tab: 'sql', table: table.name, ...(table.schema ? { schema: table.schema } : {}) }
                ])}
                only={['view']}
                preserveState
                class={cn(buttonVariants({ variant: 'outline', size: 'sm' }), 'max-sm:h-11')}
                onclick={() => answer && onsql(answer.sql)}>Open in SQL</Link
            >
        </div>
    </div>

    {#if filtering}
        <form
            id="rows-filter"
            class="flex flex-wrap items-center gap-2 border-t border-border px-4 py-3"
            onsubmit={apply}
            data-testid="rows-filter"
        >
            <div class="w-44 max-sm:w-full">
                <NativeSelect
                    aria-label="Column"
                    placeholder="Pick a column"
                    options={table.columns.map(([name]) => name)}
                    bind:value={draft.column}
                />
            </div>
            <div class="w-40 max-sm:w-full">
                <NativeSelect aria-label="Test" options={TESTS} bind:value={draft.test} />
            </div>
            {#if needsValue(draft.test)}
                <Input
                    class="min-w-40 flex-1 font-mono text-[13px]"
                    aria-label="Value"
                    placeholder="Value"
                    autocapitalize="off"
                    autocomplete="off"
                    spellcheck="false"
                    maxlength={1000}
                    bind:value={draft.value}
                />
            {/if}
            <Button type="submit" size="sm" class="h-10 max-sm:h-11" disabled={draft.column === ''}>Apply</Button>
            {#if filter}
                <Button type="button" variant="ghost" size="sm" class="h-10 max-sm:h-11" onclick={clear}>Clear</Button>
            {/if}
        </form>
    {/if}

    {#if trouble}
        <div class="border-t border-border p-4">
            <DataTrouble
                {trouble}
                hint={trouble.kind === 'late'
                    ? filter || view.sort
                        ? 'Filtering or sorting by a column without an index can take that long. Try another column.'
                        : null
                    : null}
            >
                {#snippet action()}
                    <Button variant="outline" size="sm" onclick={() => (again += 1)}>Try again</Button>
                {/snippet}
            </DataTrouble>
        </div>
    {:else if answer && answer.rows.length > 0}
        <div class="border-t border-border">
            <DataGrid
                {columns}
                rows={answer.rows}
                label="Rows of {label}"
                first={answer.from}
                busy={reading}
                sort={view.sort}
                descending={view.descending}
                sortHref={(column) =>
                    view.sort !== column
                        ? hrefOf({ sort: column })
                        : view.descending
                          ? hrefOf({ sort: null })
                          : hrefOf({ sort: column, descending: true })}
                onopen={open}
            />
        </div>
    {:else if answer}
        <p class="m-0 border-t border-border px-4 py-8 text-center text-[13px] text-muted-foreground">
            {filter ? 'Nothing matches that filter.' : page > 1 ? 'There are no more rows.' : `${label} is empty.`}
        </p>
    {:else}
        <div class="flex flex-col gap-2.5 border-t border-border p-4" aria-hidden="true">
            {#each Array(8) as _, index (index)}<Skeleton class="h-6 w-full" />{/each}
        </div>
    {/if}

    {#if answer && (page > 1 || answer.more)}
        <nav
            class="flex items-center justify-end gap-1.5 border-t border-border px-4 py-3"
            aria-label="Pages of {label}"
        >
            {#if filter}
                <Button
                    variant="outline"
                    size="sm"
                    class="max-sm:h-11 max-sm:flex-1"
                    disabled={page === 1 || reading}
                    onclick={() => (filteredPage -= 1)}><ChevronLeft aria-hidden="true" />Previous</Button
                >
                <Button
                    variant="outline"
                    size="sm"
                    class="max-sm:h-11 max-sm:flex-1"
                    disabled={!answer.more || reading}
                    onclick={() => (filteredPage += 1)}>Next<ChevronRight aria-hidden="true" /></Button
                >
            {:else}
                {#if page > 1}
                    <Link
                        href={hrefOf({ page: page - 1 })}
                        only={['view']}
                        preserveState
                        preserveScroll
                        rel="prev"
                        class={step}><ChevronLeft aria-hidden="true" />Previous</Link
                    >
                {:else}
                    <span class={cn(step, 'pointer-events-none opacity-50')} aria-hidden="true"
                        ><ChevronLeft />Previous</span
                    >
                {/if}
                {#if answer.more}
                    <Link
                        href={hrefOf({ page: page + 1 })}
                        only={['view']}
                        preserveState
                        preserveScroll
                        rel="next"
                        class={step}>Next<ChevronRight aria-hidden="true" /></Link
                    >
                {:else}
                    <span class={cn(step, 'pointer-events-none opacity-50')} aria-hidden="true"
                        >Next<ChevronRight /></span
                    >
                {/if}
            {/if}
        </nav>
    {/if}
</section>

{#if answer && opened !== null}
    {@const at = opened}
    <RowSheet
        bind:open={() => opened !== null, (open) => !open && (opened = null)}
        title="Row {answer.from + at}"
        {columns}
        row={whole[at] ?? answer.rows[at]}
        cut={cutIn}
        rest={!keyOf(table.columns, answer.rows[at])
            ? `${firstPart} This table has no primary key, so Coresmith can't ask for one row in full.`
            : missed === at
              ? `${firstPart} Coresmith couldn't read the rest just now.`
              : 'Reading the rest…'}
        previous={at > 0 ? () => open(at - 1) : null}
        next={at < answer.rows.length - 1 ? () => open(at + 1) : null}
    />
{/if}
