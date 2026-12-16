<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import type { QuerySummary } from '@/lib/databases'
    import { router } from '@inertiajs/svelte'

    let {
        queries,
        external,
        serverName,
        href
    }: {
        queries: QuerySummary
        external: boolean
        serverName: string
        href: string
    } = $props()

    let asking = $state(false)
    let working = $state(false)

    const setting = $derived(queries.engine === 'PostgreSQL' ? 'pg_stat_statements' : 'performance_schema')

    function turnOn() {
        router.post(
            href,
            {},
            {
                preserveScroll: true,
                onStart: () => (working = true),
                onFinish: () => ((working = false), (asking = false))
            }
        )
    }
</script>

<div data-testid="queries-off">
    <p class="m-0 text-[12.5px] text-muted-foreground">
        {#if external}
            This {queries.engine} was already on {serverName}, so Coresmith doesn't change its settings. Turn on
            <span class="font-mono text-[12px]">{setting}</span> there to see its slowest queries here.
        {:else if !queries.turns_on}
            {queries.engine} isn't keeping track of its queries. Turn on
            <span class="font-mono text-[12px]">{setting}</span> in its settings to see the slowest ones here.
        {:else if queries.can_turn_on}
            {queries.engine} isn't keeping track of its queries yet.
        {:else}
            {queries.engine} isn't keeping track of its queries yet. Owners, Admins and whoever added {serverName} can turn
            that on.
        {/if}
    </p>
    {#if queries.can_turn_on}
        <Button class="mt-3" variant="outline" size="sm" onclick={() => (asking = true)}>Keep track of queries</Button>
    {/if}
</div>

<Dialog.Root bind:open={asking}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title
                >Restart {queries.engine} on
                <span class="inline-block max-w-full wrap-break-word">{serverName}?</span></Dialog.Title
            >
            <Dialog.Description
                >It has to restart once to start keeping track. It takes a few seconds, and until it's back, apps can't
                reach their {queries.engine} databases.</Dialog.Description
            >
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" type="button" onclick={() => (asking = false)}>Cancel</Button>
            <Button type="button" disabled={working} onclick={turnOn}>Restart {queries.engine}</Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
