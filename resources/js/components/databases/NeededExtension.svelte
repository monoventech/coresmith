<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { Button } from '@/components/ui/button'
    import type { DatabaseExtensions } from '@/lib/databases'
    import { cn } from '@/lib/utils'
    import { router } from '@inertiajs/svelte'

    let {
        needed,
        extensions,
        server,
        database,
        busy = false
    }: {
        needed: { name: string; label: string; deploy_href: string | null }
        extensions: DatabaseExtensions | null
        server: { id: string }
        database: { id: string }
        busy?: boolean
    } = $props()

    let working = $state(false)

    const on = $derived(extensions?.on.some((each) => each.name === needed.name) ?? false)
    const change = $derived(
        extensions?.change?.on && extensions.change.label === needed.label ? extensions.change : null
    )

    function turnOn() {
        router.post(
            route('servers.databases.extensions.store', [server.id, database.id]),
            { name: needed.name },
            { preserveScroll: true, onStart: () => (working = true), onFinish: () => (working = false) }
        )
    }
</script>

<div
    class={cn(
        'mb-4 flex flex-wrap items-center gap-x-4 gap-y-2.5 rounded-xl border px-4.5 py-3 max-sm:px-3.5',
        on ? 'tint-success' : change?.error ? 'tint-destructive' : 'tint-primary'
    )}
    role="status"
    data-testid="needed-extension"
>
    <p class="m-0 min-w-0 flex-1 basis-60 text-[13.5px] max-sm:text-[12.5px]">
        {#if on}
            {needed.label} is on. Now run the deploy again.
        {:else if change?.state === 'running'}
            Turning on {needed.label}. If the server needs its package, that comes first.
        {:else if change?.error}
            {change.error}
        {:else}
            The deploy that failed needs {needed.label}, which isn't on in this database yet.
        {/if}
    </p>
    {#if on}
        {#if needed.deploy_href}
            <Button variant="outline" size="sm" class="text-foreground max-sm:h-11" href={needed.deploy_href}
                >Back to the deploy</Button
            >
        {/if}
    {:else if change?.state !== 'running'}
        <Button size="sm" class="max-sm:h-11" disabled={busy || working} onclick={turnOn}
            >{change?.error ? 'Try again' : `Turn on ${needed.label}`}</Button
        >
    {/if}
</div>
