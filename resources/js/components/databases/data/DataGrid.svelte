<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import type { Cell, GridColumn } from '@/lib/databaseData'
    import { cn } from '@/lib/utils'
    import { Link } from '@inertiajs/svelte'
    import { ArrowDown, ArrowUp, KeyRound } from '@lucide/svelte'

    let {
        columns,
        rows,
        label,
        first = 1,
        busy = false,
        sort = null,
        descending = false,
        sortHref = null,
        onopen
    }: {
        columns: GridColumn[]
        rows: Cell[][]
        label: string
        first?: number
        busy?: boolean
        sort?: string | null
        descending?: boolean
        sortHref?: ((column: string) => string) | null
        onopen: (row: number) => void
    } = $props()

    const SHOWN = 200

    function openRow(row: number) {
        if (window.getSelection()?.toString()) {
            return
        }

        onopen(row)
    }
</script>

<!-- svelte-ignore a11y_no_noninteractive_tabindex -->
<div
    class={cn(
        'focus-ring-inset max-h-[62vh] overflow-auto overscroll-x-contain transition-opacity duration-(--dur-fast)',
        busy && 'opacity-60'
    )}
    tabindex="0"
    role="region"
    aria-label={label}
    aria-busy={busy}
>
    <table class="w-full border-separate border-spacing-0 text-left text-[12.5px]" data-testid="data-grid">
        <thead>
            <tr>
                <th
                    scope="col"
                    class="sticky top-0 left-0 z-20 w-0 border-r border-b border-border bg-card px-2 text-right font-normal text-muted-foreground"
                >
                    <span class="sr-only">Row</span>
                </th>
                {#each columns as column, index (index)}
                    {const sorted = $derived(sort === column.name)}
                    <th
                        scope="col"
                        class="sticky top-0 z-10 border-b border-border bg-card p-0 font-medium whitespace-nowrap"
                        aria-sort={sorted ? (descending ? 'descending' : 'ascending') : undefined}
                    >
                        {#snippet heading()}
                            <span class="flex items-center gap-1.5 font-mono">
                                {#if column.key}<KeyRound
                                        class="size-3 text-muted-foreground"
                                        aria-label="Primary key"
                                    />{/if}
                                {column.name}
                                {#if sorted}
                                    {#if descending}<ArrowDown
                                            class="size-3.5 text-primary-strong"
                                            aria-hidden="true"
                                        />
                                    {:else}<ArrowUp class="size-3.5 text-primary-strong" aria-hidden="true" />{/if}
                                {/if}
                            </span>
                            {#if column.type}
                                <span class="block max-w-48 truncate text-[12px] font-normal text-muted-foreground">
                                    {column.type}
                                </span>
                            {/if}
                        {/snippet}
                        {#if sortHref}
                            <Link
                                href={sortHref(column.name)}
                                only={['view']}
                                preserveState
                                preserveScroll
                                class="focus-ring-inset block px-3 py-2 text-foreground no-underline hover:bg-accent/60"
                                title="Sort by {column.name}"
                            >
                                {@render heading()}
                            </Link>
                        {:else}
                            <span class="block px-3 py-2">{@render heading()}</span>
                        {/if}
                    </th>
                {/each}
            </tr>
        </thead>
        <tbody>
            {#each rows as row, index (index)}
                <tr class="group cursor-pointer" onclick={() => openRow(index)} data-testid="data-row">
                    <td
                        class="sticky left-0 z-10 border-r border-b border-border bg-card p-0 text-right group-hover:bg-accent"
                    >
                        <button
                            type="button"
                            class="focus-ring-inset min-h-8 w-full px-2 text-[12px] text-muted-foreground tabular-nums max-sm:min-h-11 max-sm:min-w-11"
                            aria-label="Open row {first + index}"
                            onclick={(event) => {
                                event.stopPropagation()
                                onopen(index)
                            }}
                        >
                            {first + index}
                        </button>
                    </td>
                    {#each row as cell, column (column)}
                        <td
                            class="max-w-72 truncate border-b border-border px-3 py-1.5 font-mono group-hover:bg-accent/50"
                        >
                            {#if cell === null}<span class="text-muted-foreground">NULL</span>{:else}{cell.slice(
                                    0,
                                    SHOWN
                                )}{/if}
                        </td>
                    {/each}
                </tr>
            {/each}
        </tbody>
    </table>
</div>
