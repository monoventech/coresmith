<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import DataGrid from '@/components/databases/data/DataGrid.svelte'
    import DataTrouble from '@/components/databases/data/DataTrouble.svelte'
    import RowSheet from '@/components/databases/data/RowSheet.svelte'
    import SavedQueries from '@/components/databases/data/SavedQueries.svelte'
    import WriteSql from '@/components/databases/data/WriteSql.svelte'
    import { Button } from '@/components/ui/button'
    import { Checkbox } from '@/components/ui/checkbox'
    import * as Dialog from '@/components/ui/dialog'
    import { Label } from '@/components/ui/label'
    import { Skeleton } from '@/components/ui/skeleton'
    import { Textarea } from '@/components/ui/textarea'
    import type { AiButton, AiSqlAnswer } from '@/lib/ai'
    import type {
        DataLimits,
        DataUrls,
        ListedTable,
        SavedQuery,
        SqlCheck,
        SqlResult,
        SqlRun,
        Trouble
    } from '@/lib/databaseData'
    import { ask, csv, saveFile } from '@/lib/databaseData'
    import { SqlDraft } from '@/lib/sqlDraft.svelte'
    import { cn } from '@/lib/utils'
    import { onDestroy, tick, untrack } from 'svelte'

    let {
        database,
        urls,
        ai,
        tables,
        limits,
        starter,
        onchanged
    }: {
        database: { name: string; type: string }
        urls: DataUrls
        ai: AiButton
        tables: ListedTable[]
        limits: DataLimits
        starter: string
        onchanged: () => void
    } = $props()

    const HINT = 'Write SQL, such as SELECT count(*) FROM users;'

    let selected = $state('')
    let changes = $state(false)
    let running = $state(false)
    let seconds = $state(0)
    let run = $state<SqlRun | null>(null)
    let trouble = $state<Trouble | null>(null)
    let check = $state<(SqlCheck & { sql: string }) | null>(null)
    let refused = $state('')
    let shown = $state(0)
    let opened = $state<number | null>(null)
    let saved = $state<SavedQuery[]>([])
    let saving = $state(false)
    let said = $state<{ text: string; sql: string } | null>(null)
    let written = $state<AiSqlAnswer | null>(null)
    const draft = new SqlDraft(untrack(() => starter))
    let card = $state<HTMLElement | null>(null)
    let timer: ReturnType<typeof setInterval> | undefined

    const keys = $derived(
        typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform) ? '⌘ Enter' : 'Ctrl Enter'
    )
    const wanted = $derived(selected || draft.sql.trim())
    const result = $derived(run?.results[shown] ?? null)
    const lines = $derived(result?.columns?.length === 1 && /plan|explain/i.test(result.columns[0] ?? ''))
    const stoppedAt = $derived.by(() => {
        const before = run?.results.length ?? 0

        if (before === 0) {
            return null
        }

        const kept = run?.open
            ? ', inside a transaction that never reached COMMIT, so nothing it changed was kept.'
            : `.${changes ? ' What ran before it stays.' : ''}`

        return `It stopped at statement ${before + 1}${kept}`
    })
    const columns = $derived((result?.columns ?? []).map((name) => ({ name, type: null, key: false })))

    onDestroy(() => clearInterval(timer))

    export function open(next: string) {
        show(next, null)
    }

    function show(next: string, query: string | null, answer: AiSqlAnswer | null = null) {
        const asSaved =
            answer !== null && saved.some((each) => each.id === draft.query && each.sql === draft.sql.trim())

        draft.put(next, query, asSaved)
        written = answer
        trouble = null
    }

    async function goBack(byKeyboard: boolean) {
        draft.back()
        written = null

        if (byKeyboard) {
            await focusEditor()
        }
    }

    async function focusEditor() {
        await tick()
        card?.querySelector<HTMLElement>('[contenteditable], textarea')?.focus()
    }

    $effect(() => {
        void draft.sql
        untrack(() => draft.typed())
    })

    async function execute(sure = false, what = wanted) {
        if (running || what === '') {
            return
        }

        running = true
        seconds = 0
        timer = setInterval(() => (seconds += 1), 1000)

        const reply = await ask<SqlRun | SqlCheck>(urls.sql, {
            sql: what,
            changes,
            sure
        })

        clearInterval(timer)
        running = false

        if (reply.answer && 'dangers' in reply.answer) {
            check = { ...reply.answer, sql: what }

            return
        }

        check = null
        refused = what
        trouble = reply.trouble
        run = reply.answer && 'results' in reply.answer ? reply.answer : null
        shown = Math.max(0, (run?.results.length ?? 0) - 1)
        opened = null

        if (changes && run) {
            onchanged()
        }
    }

    function save(from: SqlResult) {
        saveFile(`${database.name}.csv`, new Blob([csv(from.columns ?? [], from.rows)], { type: 'text/csv' }))
    }

    function allowAndRun() {
        changes = true
        void execute(false, refused)
    }
</script>

{#if ai.href || ai.off}
    <WriteSql
        {ai}
        engine={database.type}
        {limits}
        allowed={changes}
        sql={draft.sql}
        answer={written}
        onwrite={(answer) => (answer.sql === null ? (written = answer) : show(answer.sql, draft.query, answer))}
    />
{/if}

<div
    bind:this={card}
    class="overflow-hidden rounded-xl border border-border bg-card has-[.cm-focused]:border-ring has-[.cm-focused]:shadow-[0_0_0_2px_var(--background),0_0_0_4px_var(--ring)]"
>
    <SavedQueries
        database={database.name}
        url={urls.queries}
        {draft}
        bind:saved
        bind:saving
        onpick={(query) => show(query.sql, query.id)}
        onback={goBack}
        onsaid={(text) => (said = { text, sql: draft.sql })}
        onlost={focusEditor}
    />
    {#await import('@/components/databases/data/SqlEditor.svelte')}
        <div class="flex flex-col gap-2.5 p-4" aria-hidden="true">
            <Skeleton class="h-5 w-2/3" /><Skeleton class="h-5 w-1/2" />
        </div>
    {:then { default: SqlEditor }}
        <SqlEditor
            bind:value={draft.sql}
            onselect={(text) => (selected = text)}
            type={database.type}
            {tables}
            label="SQL"
            hint={HINT}
            describedby="sql-changes-note"
            onrun={() => void execute()}
        />
    {:catch}
        <Textarea
            bind:value={draft.sql}
            rows={7}
            class="rounded-none border-0 font-mono text-[13px]"
            aria-label="SQL"
            aria-describedby="sql-changes-note"
            placeholder={HINT}
            autocapitalize="off"
            autocomplete="off"
            spellcheck="false"
            onkeydown={(event) => {
                if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
                    event.preventDefault()
                    void execute()
                }
            }}
        />
    {/await}
    <div
        class={cn(
            'flex flex-wrap items-center gap-x-5 gap-y-3 border-t px-4 py-3',
            changes ? 'tint-warning' : 'border-border'
        )}
    >
        <div class="flex min-w-0 flex-1 items-start gap-2.5 max-sm:basis-full">
            <Checkbox id="sql-changes" class="mt-0.5" aria-describedby="sql-changes-note" bind:checked={changes} />
            <div class="min-w-0">
                <Label for="sql-changes" class="text-[13.5px]">Allow changes</Label>
                <p
                    id="sql-changes-note"
                    class="m-0 mt-0.5 text-[12.5px] text-muted-foreground"
                    data-testid="sql-changes-note"
                >
                    {changes
                        ? `What you run now can change and delete what's in ${database.name}.`
                        : "Until you tick this, what you run can read and can't change anything."}
                </p>
            </div>
        </div>
        <p
            class="m-0 text-[12.5px] text-muted-foreground empty:hidden max-sm:basis-full"
            role="status"
            data-testid="sql-said"
        >
            {said && said.sql === draft.sql ? said.text : ''}
        </p>
        <Button
            variant="outline"
            class="max-sm:h-11 max-sm:flex-1"
            disabled={draft.sql.trim() === ''}
            onclick={() => (saving = true)}
        >
            {draft.query === null ? 'Save query' : 'Save as new'}
        </Button>
        <Button
            class="max-sm:h-11 max-sm:flex-1"
            disabled={running || draft.sql.trim() === ''}
            aria-keyshortcuts="Meta+Enter Control+Enter"
            onclick={() => void execute()}
        >
            {running ? 'Running…' : selected ? 'Run the selection' : 'Run'}
            <kbd class="ml-1 font-mono text-[12px] opacity-80 max-sm:hidden" aria-hidden="true">{keys}</kbd>
        </Button>
    </div>
</div>

<div class="mt-4" aria-busy={running} data-testid="sql-answer">
    <p class={cn('m-0 text-[13px] text-muted-foreground', !running && 'sr-only')} role="status">
        {#if running}
            Running{seconds > 1 ? ` for ${seconds} seconds` : ''}. It stops by itself after {limits.seconds} seconds.
        {:else if run && !trouble && result}
            {result.done}
        {/if}
    </p>

    {#if !running && trouble && !(changes && trouble.kind === 'changes')}
        <DataTrouble {trouble} class="mb-4" hint={stoppedAt}>
            {#snippet action()}
                {#if trouble?.kind === 'changes' && refused === wanted}
                    <Button size="sm" class="max-sm:h-11" onclick={allowAndRun}>Allow changes and run it</Button>
                {:else if trouble?.kind === 'unreachable' || trouble?.kind === 'unanswered'}
                    <Button variant="outline" size="sm" class="max-sm:h-11" onclick={() => void execute()}>
                        Try again
                    </Button>
                {/if}
            {/snippet}
        </DataTrouble>
    {/if}

    {#if !running && run}
        {#if run.open && !trouble}
            <p class="tint-warning m-0 mb-4 rounded-xl border px-4.5 py-3 text-[13.5px]" data-testid="sql-left-open">
                This began a transaction and never committed it, so {database.name} is as it was. End with COMMIT; to keep
                the changes.
            </p>
        {/if}
        {#if run.results.length > 1}
            <div class="mb-3 flex flex-wrap gap-1.5" role="group" aria-label="Results">
                {#each run.results as each, index (index)}
                    <Button
                        variant={index === shown ? 'secondary' : 'ghost'}
                        size="sm"
                        class="max-sm:h-11"
                        aria-pressed={index === shown}
                        onclick={() => ((shown = index), (opened = null))}
                    >
                        {index + 1}. {each.done}
                    </Button>
                {/each}
            </div>
        {/if}
        {#if result}
            <section
                class="overflow-hidden rounded-xl border border-border bg-card"
                aria-label="Result"
                data-testid="sql-result"
            >
                <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-4 py-3">
                    <p class="m-0 text-[13px]">
                        <span class="font-medium">{result.done}</span>{#if result.took}<span
                                class="text-muted-foreground"
                            >
                                &nbsp;· {result.took}
                            </span>{/if}
                    </p>
                    {#if !lines && result.rows.length > 0}
                        <Button variant="outline" size="sm" class="max-sm:h-11" onclick={() => save(result)}>
                            Download CSV
                        </Button>
                    {/if}
                </div>
                {#if lines}
                    <pre
                        class="m-0 max-h-[62vh] overflow-auto border-t border-border px-4 py-3 font-mono text-[12.5px] leading-[1.6]">{result.rows
                            .map((row) => row[0] ?? '')
                            .join('\n')}</pre>
                {:else if result.rows.length > 0}
                    <div class="border-t border-border">
                        <DataGrid {columns} rows={result.rows} label="Result" onopen={(row) => (opened = row)} />
                    </div>
                {/if}
                {#if result.more}
                    <p class="m-0 border-t border-border px-4 py-3 text-[12.5px] text-muted-foreground">
                        These are the first {result.rows.length} rows. Use LIMIT and OFFSET to see others.
                    </p>
                {/if}
            </section>
        {/if}
        {#if run.cut}
            <p class="m-0 mt-3 text-[12.5px] text-muted-foreground" data-testid="sql-cut">
                Coresmith stops reading after 2 MB, and there was more. Pick fewer columns or rows to see the rest.{changes
                    ? ' Statements after that may not have run.'
                    : ''}
            </p>
        {/if}
        {#if run.notices}
            <p class="m-0 mt-4 mb-1 text-[12.5px] text-muted-foreground">The database also said:</p>
            <pre
                class="m-0 overflow-x-auto font-mono text-[12.5px] leading-[1.6] whitespace-pre-wrap">{run.notices}</pre>
        {/if}
    {/if}
</div>

{#if result && opened !== null}
    {const at = $derived(opened)}
    <RowSheet
        bind:open={() => opened !== null, (open) => !open && (opened = null)}
        title="Row {at + 1}"
        {columns}
        row={result.rows[at]}
        previous={at > 0 ? () => (opened = at - 1) : null}
        next={at < result.rows.length - 1 ? () => (opened = at + 1) : null}
    />
{/if}

<Dialog.Root bind:open={() => check !== null, (open) => !open && (check = null)}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Run this on {database.name}?</Dialog.Title>
            <Dialog.Description>
                {(check?.dangers ?? []).join(' ')} There's no undo{check?.goes_back
                    ? `, but you can go back to any minute from ${database.name}'s page.`
                    : check?.backup
                      ? `. The last backup is from ${check.backup}.`
                      : `. Coresmith has no backup of ${database.name} yet.`}
            </Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" type="button" onclick={() => (check = null)}>Cancel</Button>
            <Button
                variant="destructive"
                type="button"
                disabled={running}
                onclick={() => void execute(true, check?.sql)}
            >
                {running ? 'Running…' : 'Run it'}
            </Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
