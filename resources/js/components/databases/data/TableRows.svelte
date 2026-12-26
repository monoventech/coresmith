<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import DataGrid from '@/components/databases/data/DataGrid.svelte'
    import DataTrouble from '@/components/databases/data/DataTrouble.svelte'
    import NewRowSheet from '@/components/databases/data/NewRowSheet.svelte'
    import RowSheet from '@/components/databases/data/RowSheet.svelte'
    import { Button, buttonVariants } from '@/components/ui/button'
    import { Input } from '@/components/ui/input'
    import { NativeSelect } from '@/components/ui/native-select'
    import { Skeleton } from '@/components/ui/skeleton'
    import type {
        Cell,
        DataLimits,
        DataUrls,
        DataView,
        GridColumn,
        ListedTable,
        RowFilter,
        TableRows,
        Trouble
    } from '@/lib/databaseData'
    import { ask, download, keyOf, needsValue, rowRange, tableLabel, TESTS } from '@/lib/databaseData'
    import { cn } from '@/lib/utils'
    import { Link } from '@inertiajs/svelte'
    import { ArrowLeft, ChevronLeft, ChevronRight, ListFilter } from '@lucide/svelte'

    let {
        urls,
        engine,
        table,
        view,
        limits,
        stale,
        hrefOf,
        onsql
    }: {
        urls: DataUrls
        engine: string
        table: ListedTable
        view: DataView
        limits: DataLimits
        stale: number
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
    let turned = $state({ order: '', page: 1 })
    let opened = $state<number | null>(null)
    let whole = $state<Record<number, Cell[]>>({})
    let missed = $state<number | null>(null)
    let adding = $state(false)
    let saving = $state(false)
    let exportTrouble = $state<Trouble | null>(null)
    let said = $state('')

    const label = $derived(tableLabel(table))
    const columns = $derived<GridColumn[]>(
        table.columns.map(([name, type, key]) => ({ name, type, key: key !== null }))
    )
    const order = $derived(`${view.sort} ${view.descending}`)
    const page = $derived(filter ? (turned.order === order ? turned.page : 1) : view.page)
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
    const step = cn(buttonVariants({ variant: 'outline', size: 'sm' }), 'max-sm:h-11 max-sm:flex-1')

    $effect(() => {
        const request = new AbortController()
        const body = JSON.parse(asked) as Record<string, unknown>

        void again
        void stale
        reading = true

        void ask<TableRows>(urls.rows, body, request.signal).then((reply) => {
            if (request.signal.aborted) {
                return
            }

            reading = false
            trouble = reply.trouble
            answer = reply.trouble ? null : reply.answer
            whole = {}
            opened = null
        })

        return () => request.abort()
    })

    function apply(event: SubmitEvent) {
        event.preventDefault()

        if (draft.column === '') {
            return
        }

        turned = { order, page: 1 }
        filter = { ...draft, value: needsValue(draft.test) ? draft.value : '' }
    }

    function clear() {
        filter = null
        filtering = false
        draft = { column: '', test: 'is', value: '' }
    }

    const named = () => ({ schema: table.schema, table: table.name })

    const cutOf = (at: number) =>
        whole[at] ? [] : (answer?.cut ?? []).filter(([row]) => row === at).map(([, column]) => column)
    const keyed = $derived(table.columns.some(([, , key]) => key !== null))
    const findable = (at: number) => keyOf(table.columns, whole[at] ?? answer?.rows[at] ?? [], cutOf(at)) !== null
    const restOf = (at: number) =>
        !keyed
            ? `${firstPart} This table has no primary key, so Coresmith can't ask for one row in full.`
            : !findable(at)
              ? `${firstPart} This row's key is too long to ask for the rest by.`
              : missed === at
                ? `${firstPart} Coresmith couldn't read the rest just now.`
                : 'Reading the rest…'
    const whyNot = (at: number) =>
        !keyed
            ? "This table has no primary key, so rows can't be changed here. Use the SQL tab instead."
            : findable(at)
              ? null
              : "This row's key is too long to find it by, so it can't be changed here. Use the SQL tab instead."

    async function change(at: number, set: Record<string, Cell>): Promise<Trouble | null> {
        const from = answer
        const values = whole[at] ?? answer?.rows[at] ?? []
        const before = Object.fromEntries(
            Object.keys(set).map((name) => [name, values[columns.findIndex((column) => column.name === name)] ?? null])
        )
        const reply = await ask<{ row: Cell[] | null }>(urls.change, {
            ...named(),
            key: JSON.stringify(keyOf(table.columns, values)),
            before: JSON.stringify(before),
            set: JSON.stringify(set)
        })

        if (reply.trouble !== null || answer === null || answer !== from) {
            return reply.trouble
        }

        if (reply.answer?.row) {
            whole[at] = reply.answer.row
            answer.rows[at] = reply.answer.row.map((cell) => cell?.slice(0, limits.characters) ?? null)
        } else {
            opened = null
            again += 1
            said = 'Saved.'
        }

        return null
    }

    async function remove(at: number): Promise<Trouble | null> {
        const reply = await ask<{ removed: boolean }>(urls.remove, {
            ...named(),
            key: JSON.stringify(keyOf(table.columns, whole[at] ?? answer?.rows[at] ?? []))
        })

        if (reply.trouble === null) {
            opened = null
            again += 1
            said = 'Deleted.'
        }

        return reply.trouble
    }

    async function add(set: Record<string, Cell>, once: string): Promise<Trouble | null> {
        const reply = await ask<{ added: boolean }>(urls.change, { ...named(), set: JSON.stringify(set), once })

        if (reply.trouble === null) {
            adding = false
            again += 1
            said = 'Added.'
        }

        return reply.trouble
    }

    async function save() {
        saving = true
        said = ''
        exportTrouble = await download(
            urls.export,
            { ...named(), sort: view.sort, descending: view.descending, ...(filter ?? {}) },
            `${label}.csv`
        )
        saving = false

        if (exportTrouble === null) {
            const total = answer?.total
            const most = limits.exported.toLocaleString('en-GB')
            said =
                total && total.exact && total.count <= limits.exported
                    ? 'Downloaded.'
                    : `Downloaded, up to the first ${most} rows.`
        }
    }

    async function open(row: number) {
        opened = row
        missed = null

        const values = answer?.rows[row]
        const key = values ? keyOf(table.columns, values, cutOf(row)) : null

        if (!values || !key || whole[row] || !answer?.cut.some(([at]) => at === row)) {
            return
        }

        const from = answer
        const reply = await ask<{ row: Cell[] | null }>(urls.row, {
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
            href={urls.page}
            only={['view']}
            preserveState
            preserveScroll
            class="focus-ring -ml-1 inline-flex min-h-11 items-center gap-1.5 rounded-sm px-1 text-[13px] font-medium text-muted-foreground no-underline lg:hidden"
        >
            <ArrowLeft class="size-4" aria-hidden="true" />Tables
        </Link>
        <div class="min-w-0 flex-1 max-lg:basis-full">
            <h2 class="m-0 truncate font-mono text-[14px] font-semibold" title={label}>{label}</h2>
            <p class="m-0 mt-0.5 text-[12.5px] text-muted-foreground" role="status" data-testid="rows-range">
                {#if answer}{rowRange(answer)}{table.size ? ` · ${table.size}` : ''}{said
                        ? ` · ${said}`
                        : ''}{:else if reading}Reading {label}…{:else}&nbsp;{/if}
            </p>
        </div>
        <div class="flex flex-wrap gap-2">
            {#if !table.view}
                <Button variant="outline" size="sm" class="max-sm:h-11" onclick={() => ((adding = true), (said = ''))}>
                    Add a row
                </Button>
            {/if}
            <Button
                variant="outline"
                size="sm"
                class="max-sm:h-11"
                aria-expanded={filtering}
                aria-controls="rows-filter"
                onclick={() => (filtering = !filtering)}
            >
                <ListFilter aria-hidden="true" />{filter ? 'Filtered' : 'Filter'}
            </Button>
            <Link
                href="{urls.page}?{new URLSearchParams({
                    tab: 'sql',
                    table: table.name,
                    ...(table.schema ? { schema: table.schema } : {})
                })}"
                only={['view']}
                preserveState
                preserveScroll
                class={cn(buttonVariants({ variant: 'outline', size: 'sm' }), 'max-sm:h-11')}
                onbefore={() => answer && onsql(answer.sql)}
            >
                Open in SQL
            </Link>
            <Button
                variant="outline"
                size="sm"
                class="max-sm:h-11"
                disabled={saving || !answer?.rows.length}
                onclick={save}
            >
                {saving ? 'Preparing…' : 'Download CSV'}
            </Button>
        </div>
    </div>

    {#if exportTrouble}
        <div class="border-t border-border p-4"><DataTrouble trouble={exportTrouble} /></div>
    {/if}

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
                    onclick={() => (turned = { order, page: page - 1 })}
                >
                    <ChevronLeft aria-hidden="true" />Previous
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    class="max-sm:h-11 max-sm:flex-1"
                    disabled={!answer.more || reading}
                    onclick={() => (turned = { order, page: page + 1 })}
                >
                    Next<ChevronRight aria-hidden="true" />
                </Button>
            {:else}
                {#if page > 1}
                    <Link
                        href={hrefOf({ page: page - 1 })}
                        only={['view']}
                        preserveState
                        preserveScroll
                        rel="prev"
                        class={step}
                    >
                        <ChevronLeft aria-hidden="true" />Previous
                    </Link>
                {:else}
                    <span class={cn(step, 'pointer-events-none opacity-50')} aria-hidden="true">
                        <ChevronLeft />Previous
                    </span>
                {/if}
                {#if answer.more}
                    <Link
                        href={hrefOf({ page: page + 1 })}
                        only={['view']}
                        preserveState
                        preserveScroll
                        rel="next"
                        class={step}
                    >
                        Next<ChevronRight aria-hidden="true" />
                    </Link>
                {:else}
                    <span class={cn(step, 'pointer-events-none opacity-50')} aria-hidden="true">
                        Next<ChevronRight />
                    </span>
                {/if}
            {/if}
        </nav>
    {/if}
</section>

{#if answer && opened !== null}
    {const at = $derived(opened)}
    <RowSheet
        bind:open={() => opened !== null, (open) => !open && (opened = null)}
        title="Row {answer.from + at}"
        {columns}
        row={whole[at] ?? answer.rows[at]}
        cut={cutOf(at)}
        rest={restOf(at)}
        previous={at > 0 ? () => open(at - 1) : null}
        next={at < answer.rows.length - 1 ? () => open(at + 1) : null}
        changes={table.view
            ? null
            : {
                  engine,
                  longest: limits.whole,
                  why: whyNot(at),
                  waiting: cutOf(at).length > 0,
                  save: (set) => change(at, set),
                  remove: () => remove(at),
                  again: () => ((opened = null), (again += 1))
              }}
    />
{/if}

<NewRowSheet bind:open={adding} table={label} {columns} {engine} longest={limits.whole} {add} />
