<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import DataTrouble from '@/components/databases/data/DataTrouble.svelte'
    import RowForm from '@/components/databases/data/RowForm.svelte'
    import { Button } from '@/components/ui/button'
    import * as Sheet from '@/components/ui/sheet'
    import type { Cell, GridColumn, RowChanges, Trouble } from '@/lib/databaseData'
    import { readable } from '@/lib/databaseData'
    import { ChevronDown, ChevronUp } from '@lucide/svelte'
    import { onDestroy } from 'svelte'

    let {
        open = $bindable(false),
        title,
        columns,
        row,
        cut = [],
        rest = null,
        previous = null,
        next = null,
        changes = null
    }: {
        open?: boolean
        title: string
        columns: GridColumn[]
        row: Cell[]
        cut?: number[]
        rest?: string | null
        previous?: (() => void) | null
        next?: (() => void) | null
        changes?: RowChanges | null
    } = $props()

    let copied = $state<string | null>(null)
    let timer: ReturnType<typeof setTimeout> | undefined
    let mode = $state<'look' | 'edit' | 'remove'>('look')
    let busy = $state(false)
    let typed = $state(false)
    let trouble = $state<Trouble | null>(null)
    let said = $state('')
    const unsure = $derived(trouble?.kind === 'moved' || trouble?.kind === 'unreachable')

    $effect(() => {
        void title
        mode = 'look'
        trouble = null
        said = ''
    })

    function turn(to: 'look' | 'edit' | 'remove') {
        mode = to
        trouble = null
        said = ''
    }

    async function save(set: Record<string, Cell>) {
        busy = true
        trouble = (await changes?.save(set)) ?? null
        busy = false

        if (trouble === null) {
            mode = 'look'
            said = 'Saved.'
        }
    }

    async function remove() {
        busy = true
        trouble = (await changes?.remove()) ?? null
        busy = false

        if (trouble !== null) {
            mode = 'look'
        }
    }

    async function copy(column: string, value: string) {
        await navigator.clipboard.writeText(value)
        copied = column
        clearTimeout(timer)
        timer = setTimeout(() => (copied = null), 2000)
    }

    onDestroy(() => clearTimeout(timer))
</script>

{#snippet readAgain()}
    <Button variant="outline" size="sm" class="max-sm:h-11" onclick={() => changes?.again()}>
        Read the rows again
    </Button>
{/snippet}

<Sheet.Root bind:open>
    <Sheet.Content
        side="right"
        class="gap-0 data-[side=right]:w-full data-[side=right]:sm:max-w-lg"
        onInteractOutside={(event) => mode === 'edit' && typed && event.preventDefault()}
        onEscapeKeydown={(event) => mode === 'edit' && typed && event.preventDefault()}
    >
        <Sheet.Header class="border-b border-border px-5 py-4 pr-14">
            <div class="flex items-center gap-3">
                <Sheet.Title class="type-h3 m-0 min-w-0 flex-1 truncate">
                    {mode === 'edit' ? `Edit ${title.toLowerCase()}` : title}
                </Sheet.Title>
                <div class={mode === 'look' ? 'flex gap-1.5' : 'hidden'}>
                    <Button
                        variant="outline"
                        size="icon-sm"
                        class="max-sm:size-11"
                        aria-label="Previous row"
                        disabled={previous === null}
                        onclick={() => previous?.()}
                    >
                        <ChevronUp aria-hidden="true" />
                    </Button>
                    <Button
                        variant="outline"
                        size="icon-sm"
                        class="max-sm:size-11"
                        aria-label="Next row"
                        disabled={next === null}
                        onclick={() => next?.()}
                    >
                        <ChevronDown aria-hidden="true" />
                    </Button>
                </div>
            </div>
            <Sheet.Description class="sr-only">Every value in this row, in full.</Sheet.Description>
        </Sheet.Header>
        {#if mode === 'edit' && changes}
            <RowForm
                {columns}
                engine={changes.engine}
                {row}
                longest={changes.longest}
                {trouble}
                {busy}
                onsave={save}
                oncancel={() => turn('look')}
                bind:typed
                action={unsure ? readAgain : undefined}
            />
        {:else}
            {#if trouble}
                <DataTrouble {trouble} action={unsure ? readAgain : undefined} class="mx-5 mt-4" />
            {/if}
            <dl class="m-0 min-h-0 flex-1 overflow-y-auto overscroll-contain px-5 pb-6" data-testid="row-values">
                {#each columns as column, index (index)}
                    {const value = $derived(row[index] ?? null)}
                    <div class="border-b border-border py-3 last:border-b-0">
                        <dt class="flex min-h-7 items-center gap-2 text-[12.5px]">
                            <span class="min-w-0 truncate font-mono font-medium" title={column.name}>
                                {column.name}
                            </span>
                            {#if column.type}
                                <span class="min-w-0 truncate text-muted-foreground" title={column.type}>
                                    {column.type}
                                </span>
                            {/if}
                            {#if value}
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    class="ml-auto max-sm:h-11"
                                    aria-label="Copy {column.name}"
                                    onclick={() => copy(column.name, value)}
                                >
                                    {copied === column.name ? 'Copied' : 'Copy'}
                                </Button>
                            {/if}
                        </dt>
                        <dd class="m-0 mt-1">
                            {#if value === null}
                                <span class="font-mono text-[12.5px] text-muted-foreground">NULL</span>
                            {:else if value === ''}
                                <span class="text-[12.5px] text-muted-foreground">Empty text</span>
                            {:else}
                                <pre
                                    class="m-0 max-h-96 overflow-auto font-mono text-[12.5px] leading-[1.6] wrap-anywhere whitespace-pre-wrap">{readable(
                                        value
                                    )}</pre>
                                {#if rest && cut.includes(index)}
                                    <p class="m-0 mt-1.5 text-[12px] text-muted-foreground">{rest}</p>
                                {/if}
                            {/if}
                        </dd>
                    </div>
                {/each}
            </dl>
            {#if changes}
                <div
                    class="flex flex-wrap items-center gap-2 border-t border-border px-5 py-4"
                    data-testid="row-actions"
                >
                    {#if changes.why}
                        <p class="m-0 text-[12.5px] text-muted-foreground">{changes.why}</p>
                    {:else if mode === 'remove'}
                        <p class="m-0 mr-auto text-[13px]" role="status">Delete this row for good?</p>
                        <Button variant="ghost" class="max-sm:h-11" disabled={busy} onclick={() => turn('look')}>
                            Keep it
                        </Button>
                        <Button variant="destructive" class="max-sm:h-11" disabled={busy} onclick={remove}>
                            {busy ? 'Deleting…' : 'Delete it'}
                        </Button>
                    {:else}
                        <p class="m-0 mr-auto text-[12.5px] text-muted-foreground" role="status">{said}</p>
                        <Button
                            variant="ghost"
                            class="text-destructive-strong max-sm:h-11"
                            onclick={() => turn('remove')}
                        >
                            Delete
                        </Button>
                        <Button
                            variant="outline"
                            class="max-sm:h-11"
                            disabled={changes.waiting}
                            onclick={() => turn('edit')}
                        >
                            Edit
                        </Button>
                    {/if}
                </div>
            {/if}
        {/if}
    </Sheet.Content>
</Sheet.Root>
