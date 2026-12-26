<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import FieldError from '@/components/FieldError.svelte'
    import { Button } from '@/components/ui/button'
    import { Checkbox } from '@/components/ui/checkbox'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import { NativeSelect } from '@/components/ui/native-select'
    import { Skeleton } from '@/components/ui/skeleton'
    import type { HiddenColumn, TestCopyColumns } from '@/lib/databases'
    import { hiddenKey, hiddenLabel } from '@/lib/databases'
    import { onMount } from 'svelte'

    type Column = Pick<HiddenColumn, 'schema' | 'table' | 'column'>
    type Kind = HiddenColumn['as']

    const PER_PAGE = 25
    const KINDS = [
        { value: 'email', label: 'Email' },
        { value: 'text', label: 'Text' },
        { value: 'empty', label: 'Empty' }
    ]

    let {
        id,
        href,
        database,
        initial = null,
        onchange,
        onready,
        error
    }: {
        id: string
        href: string
        database: string
        initial?: HiddenColumn[] | null
        onchange: (hides: HiddenColumn[]) => void
        onready?: (ready: boolean) => void
        error?: string
    } = $props()

    let status = $state<'loading' | 'ready' | 'failed'>('loading')
    let failure = $state('')
    let columns = $state<Column[]>([])
    let gone = $state<Column[]>([])
    let suggested = $state<Column[]>([])
    let chosen = $state<Record<string, Kind>>({})
    let pinned = $state<string[]>([])
    let every = $state(false)
    let query = $state('')
    let page = $state(1)

    const all = $derived([...columns, ...gone])
    const known = $derived(new Map(all.map((column) => [hiddenKey(column), column])))
    const missing = $derived(new Set(gone.map(hiddenKey)))
    const shortlist = $derived([
        ...suggested,
        ...all.filter(
            (column) =>
                pinned.includes(hiddenKey(column)) && !suggested.some((hint) => hiddenKey(hint) === hiddenKey(column))
        )
    ])
    const listed = $derived(every ? all : shortlist)
    const matching = $derived(
        listed.filter((column) => hiddenLabel(column).toLowerCase().includes(query.trim().toLowerCase()))
    )
    const pages = $derived(Math.max(1, Math.ceil(matching.length / PER_PAGE)))
    const shown = $derived(matching.slice((page - 1) * PER_PAGE, page * PER_PAGE))
    const count = $derived(Object.keys(chosen).length)
    const searchable = $derived(every || shortlist.length > PER_PAGE)

    function sync() {
        onchange(
            Object.entries(chosen).flatMap(([key, as]) => {
                const column = known.get(key)

                return column ? [{ ...column, as }] : []
            })
        )
    }

    function toggle(column: Column, on: boolean, as: Kind = 'text') {
        const key = hiddenKey(column)
        const next = { ...chosen }

        if (on) {
            next[key] = next[key] ?? as
            pinned = pinned.includes(key) ? pinned : [...pinned, key]
        } else {
            delete next[key]
        }

        chosen = next
        sync()
    }

    function kind(column: Column, as: string) {
        chosen = { ...chosen, [hiddenKey(column)]: as as Kind }
        sync()
    }

    function show(all: boolean) {
        every = all
        query = ''
        page = 1
    }

    async function load() {
        status = 'loading'
        onready?.(false)

        try {
            const response = await fetch(href, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })

            if (!response.ok) {
                throw new Error(String(response.status))
            }

            const body = (await response.json()) as TestCopyColumns

            if ('error' in body) {
                failure = body.error
                status = 'failed'

                return
            }

            columns = body.tables.flatMap((table) =>
                table.columns.map((column) => ({ schema: table.schema, table: table.name, column }))
            )
            const listedKeys = new Set(columns.map(hiddenKey))
            gone = (initial ?? [])
                .filter((hide) => !listedKeys.has(hiddenKey(hide)))
                .map(({ schema, table, column }) => ({ schema, table, column }))
            suggested = body.suggested.map(({ schema, table, column }) => ({ schema, table, column }))
            chosen = Object.fromEntries((initial ?? body.suggested).map((hide) => [hiddenKey(hide), hide.as]))
            pinned = Object.keys(chosen)
            sync()
            status = 'ready'
            onready?.(true)
        } catch {
            failure = `Coresmith couldn't read ${database}'s columns. Try again in a moment.`
            status = 'failed'
        }
    }

    onMount(load)
</script>

<fieldset class="m-0 mt-4 min-w-0 border-0 p-0" data-testid="{id}-columns" aria-describedby="{id}-columns-hint">
    <legend class="mb-1 p-0 text-[13px] font-medium">Hide personal data</legend>
    <p id="{id}-columns-hint" class="m-0 mb-2 text-[12.5px] text-muted-foreground">
        Coresmith ticks the columns that look personal. Hidden emails become addresses that can't receive mail, and
        hidden text becomes a stand-in. Equal values get equal stand-ins, so joins on them still match.
    </p>

    {#if status === 'loading'}
        <p class="m-0 mb-2 text-[12.5px] text-muted-foreground" role="status">Reading {database}'s columns…</p>
        <div class="flex flex-col gap-2" aria-hidden="true">
            <Skeleton class="h-8 w-full" />
            <Skeleton class="h-8 w-5/6" />
            <Skeleton class="h-8 w-2/3" />
        </div>
    {:else if status === 'failed'}
        <div
            class="tint-warning flex flex-wrap items-center gap-x-3 gap-y-2 rounded-lg border px-3.5 py-2.5"
            role="alert"
        >
            <p class="m-0 min-w-0 flex-1 text-[12.5px]">{failure}</p>
            <Button variant="outline" size="sm" onclick={load}>Try again</Button>
        </div>
    {:else}
        {#if searchable}
            <div class="mb-2">
                <Label for="{id}-find" class="mb-1.5">Find a column</Label>
                <Input
                    id="{id}-find"
                    bind:value={query}
                    oninput={() => (page = 1)}
                    autocomplete="off"
                    spellcheck={false}
                    class="font-mono"
                />
            </div>
        {/if}

        {#if shown.length === 0}
            <p class="m-0 text-[12.5px] text-muted-foreground" data-testid="{id}-columns-empty">
                {query.trim() !== ''
                    ? 'No column matches that.'
                    : every
                      ? `${database} has no text columns to hide.`
                      : `Nothing in ${database} looks personal. Show every column to pick some, or keep the data as it is.`}
            </p>
        {:else}
            <ul class="m-0 flex list-none flex-col p-0" data-testid="{id}-columns-list">
                {#each shown as column, at (hiddenKey(column))}
                    {const key = $derived(hiddenKey(column))}
                    {const label = $derived(hiddenLabel(column))}
                    {const on = $derived(key in chosen)}
                    <li class="flex min-h-11 min-w-0 items-center gap-2.5">
                        <Checkbox
                            id="{id}-column-{at}"
                            checked={on}
                            onCheckedChange={(checked) => toggle(column, checked === true)}
                        />
                        <Label
                            for="{id}-column-{at}"
                            class="flex min-h-11 min-w-0 flex-1 flex-col items-start justify-center font-mono text-[12.5px] font-normal"
                            title={label}
                        >
                            <span class="max-w-full truncate">{label}</span>{#if missing.has(key)}<span
                                    class="font-sans text-[11.5px] text-muted-foreground"
                                >
                                    Not in {database} now
                                </span>{/if}
                        </Label>
                        {#if on}
                            <div class="w-28 shrink-0">
                                <NativeSelect
                                    aria-label="How to hide {label}"
                                    value={chosen[key]}
                                    onchange={(event: Event) =>
                                        kind(column, (event.currentTarget as HTMLSelectElement).value)}
                                    options={KINDS}
                                />
                            </div>
                        {/if}
                    </li>
                {/each}
            </ul>
        {/if}

        {#if pages > 1}
            <div class="mt-2 flex flex-wrap items-center justify-between gap-2 text-[12.5px] text-muted-foreground">
                <span aria-live="polite">
                    Columns {(page - 1) * PER_PAGE + 1} to {Math.min(page * PER_PAGE, matching.length)} of {matching.length}
                </span>
                <span class="flex gap-2">
                    <Button variant="outline" size="sm" disabled={page === 1} onclick={() => (page -= 1)}>
                        Previous
                    </Button>
                    <Button variant="outline" size="sm" disabled={page === pages} onclick={() => (page += 1)}>
                        Next
                    </Button>
                </span>
            </div>
        {/if}

        <div class="mt-2 flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
            <p class="m-0 text-[12.5px]" aria-live="polite" data-testid="{id}-columns-count">
                {count === 0
                    ? `Hides nothing, so the copy keeps ${database}'s data as it is.`
                    : `Hides ${count} ${count === 1 ? 'column' : 'columns'}.`}
            </p>
            <Button variant="link" class="text-[12.5px] max-sm:min-h-11" onclick={() => show(!every)}>
                {every ? 'Show the suggested ones' : 'Show every column'}
            </Button>
        </div>
    {/if}
    <FieldError message={error} />
</fieldset>
