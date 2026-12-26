<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import RowForm from '@/components/databases/data/RowForm.svelte'
    import * as Sheet from '@/components/ui/sheet'
    import type { Cell, GridColumn, Trouble } from '@/lib/databaseData'
    import { randomId } from '@/lib/utils'

    let {
        open = $bindable(false),
        table,
        columns,
        engine,
        longest,
        add
    }: {
        open?: boolean
        table: string
        columns: GridColumn[]
        engine: string
        longest: number
        add: (set: Record<string, Cell>, once: string) => Promise<Trouble | null>
    } = $props()

    let busy = $state(false)
    let typed = $state(false)
    let trouble = $state<Trouble | null>(null)
    let once = ''

    async function save(set: Record<string, Cell>) {
        busy = true
        trouble = await add(set, once)
        busy = false
    }

    $effect(() => {
        if (open) {
            trouble = null
            once = randomId()
        }
    })
</script>

<Sheet.Root bind:open>
    <Sheet.Content
        side="right"
        class="gap-0 data-[side=right]:w-full data-[side=right]:sm:max-w-lg"
        onInteractOutside={(event) => typed && event.preventDefault()}
        onEscapeKeydown={(event) => typed && event.preventDefault()}
    >
        <Sheet.Header class="border-b border-border px-5 py-4 pr-14">
            <Sheet.Title class="type-h3 m-0 min-w-0 truncate">Add a row to {table}</Sheet.Title>
            <Sheet.Description class="m-0 text-[12.5px] text-muted-foreground">
                What you leave alone takes the database's own default.
            </Sheet.Description>
        </Sheet.Header>
        <RowForm
            {columns}
            {engine}
            {longest}
            {trouble}
            {busy}
            bind:typed
            onsave={save}
            oncancel={() => (open = false)}
        />
    </Sheet.Content>
</Sheet.Root>
