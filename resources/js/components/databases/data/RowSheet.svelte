<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { Button } from '@/components/ui/button'
    import * as Sheet from '@/components/ui/sheet'
    import type { Cell, GridColumn } from '@/lib/databaseData'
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
        next = null
    }: {
        open?: boolean
        title: string
        columns: GridColumn[]
        row: Cell[]
        cut?: number[]
        rest?: string | null
        previous?: (() => void) | null
        next?: (() => void) | null
    } = $props()

    let copied = $state<string | null>(null)
    let timer: ReturnType<typeof setTimeout> | undefined

    async function copy(column: string, value: string) {
        await navigator.clipboard.writeText(value)
        copied = column
        clearTimeout(timer)
        timer = setTimeout(() => (copied = null), 2000)
    }

    onDestroy(() => clearTimeout(timer))
</script>

<Sheet.Root bind:open>
    <Sheet.Content side="right" class="gap-0 data-[side=right]:w-full data-[side=right]:sm:max-w-lg">
        <Sheet.Header class="border-b border-border px-5 py-4 pr-14">
            <div class="flex items-center gap-3">
                <Sheet.Title class="type-h3 m-0 min-w-0 flex-1 truncate">{title}</Sheet.Title>
                <div class="flex gap-1.5">
                    <Button
                        variant="outline"
                        size="icon-sm"
                        class="max-sm:size-11"
                        aria-label="Previous row"
                        disabled={previous === null}
                        onclick={() => previous?.()}><ChevronUp aria-hidden="true" /></Button
                    >
                    <Button
                        variant="outline"
                        size="icon-sm"
                        class="max-sm:size-11"
                        aria-label="Next row"
                        disabled={next === null}
                        onclick={() => next?.()}><ChevronDown aria-hidden="true" /></Button
                    >
                </div>
            </div>
            <Sheet.Description class="sr-only">Every value in this row, in full.</Sheet.Description>
        </Sheet.Header>
        <dl class="m-0 min-h-0 flex-1 overflow-y-auto overscroll-contain px-5 pb-6" data-testid="row-values">
            {#each columns as column, index (index)}
                {@const value = row[index] ?? null}
                <div class="border-b border-border py-3 last:border-b-0">
                    <dt class="flex min-h-7 items-center gap-2 text-[12.5px]">
                        <span class="min-w-0 truncate font-mono font-medium" title={column.name}>{column.name}</span>
                        {#if column.type}
                            <span class="min-w-0 truncate text-muted-foreground" title={column.type}>{column.type}</span
                            >
                        {/if}
                        {#if value}
                            <Button
                                variant="ghost"
                                size="sm"
                                class="ml-auto max-sm:h-11"
                                aria-label="Copy {column.name}"
                                onclick={() => copy(column.name, value)}
                                >{copied === column.name ? 'Copied' : 'Copy'}</Button
                            >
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
    </Sheet.Content>
</Sheet.Root>
