<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import type { DatabaseExtensions } from '@/lib/databases'
    import { router } from '@inertiajs/svelte'

    let {
        extensions,
        server,
        database,
        busy = false
    }: {
        extensions: DatabaseExtensions
        server: { id: string; name: string }
        database: { id: string; name: string }
        busy?: boolean
    } = $props()

    let picking = $state(false)
    let removing = $state<DatabaseExtensions['on'][number] | null>(null)
    let working = $state(false)

    const running = $derived(extensions.change?.state === 'running')
    const options = {
        preserveScroll: true,
        onStart: () => (working = true),
        onFinish: () => {
            working = false
            picking = false
            removing = null
        }
    }

    function turnOn(name: string) {
        router.post(route('servers.databases.extensions.store', [server.id, database.id]), { name }, options)
    }

    function turnOff() {
        if (removing !== null) {
            router.delete(
                route('servers.databases.extensions.destroy', [server.id, database.id, removing.name]),
                options
            )
        }
    }
</script>

<div class="rounded-xl border border-border bg-card px-5.5 py-5" data-testid="extensions-card">
    <h3 class="type-h3 m-0 mb-1">Extensions</h3>
    <p class="m-0 text-[12.5px] text-muted-foreground">
        {extensions.on.length === 0
            ? `${database.name} has none yet. pgvector is here, for apps that keep embeddings.`
            : `What PostgreSQL can do in ${database.name} beyond its own features.`}
    </p>

    {#if extensions.change?.state === 'running'}
        <p class="tint-primary m-0 mt-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="status">
            {extensions.change.on ? 'Turning on' : 'Turning off'}
            {extensions.change.label}.{extensions.change.on
                ? ' If the server needs its package, that comes first.'
                : ''}
        </p>
    {:else if extensions.change?.error}
        <p class="tint-destructive m-0 mt-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="alert">
            {extensions.change.error}
        </p>
    {/if}

    {#if extensions.on.length > 0}
        <ul class="m-0 mt-3 flex list-none flex-col p-0">
            {#each extensions.on as extension (extension.name)}
                <li class="flex min-h-11 items-center gap-3 border-t border-border py-1.5" data-testid="extension-row">
                    <span class="min-w-0 flex-1 text-[12.5px] text-muted-foreground">
                        <span class="font-mono wrap-anywhere text-foreground">{extension.label}</span>
                        {extension.version}
                    </span>
                    {#if extensions.can_change && extension.can_turn_off}
                        <Button
                            variant="ghost"
                            size="sm"
                            disabled={running || busy || working}
                            aria-label="Turn off {extension.label}"
                            onclick={() => (removing = extension)}
                        >
                            Turn off
                        </Button>
                    {/if}
                </li>
            {/each}
        </ul>
    {/if}

    {#if extensions.can_change && extensions.offered.length > 0}
        <Button
            variant="outline"
            size="sm"
            class="mt-3"
            disabled={running || busy || working}
            onclick={() => (picking = true)}
        >
            Turn on an extension
        </Button>
    {/if}
</div>

<Dialog.Root bind:open={picking}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Turn on an extension for {database.name}</Dialog.Title>
            <Dialog.Description>
                {extensions.restarts.length === 0
                    ? "PostgreSQL doesn't restart, and your apps keep running."
                    : `${extensions.restarts.join(' and ')} can bring a PostgreSQL update along. If it does, PostgreSQL restarts, and apps can't reach their databases for a few seconds.`}
            </Dialog.Description>
        </Dialog.Header>
        <ul class="m-0 mt-4 flex max-h-[55vh] list-none flex-col overflow-y-auto p-0" data-testid="extensions-offered">
            {#each extensions.offered as extension (extension.name)}
                <li class="flex items-center gap-3 border-t border-border py-2.5 first:border-t-0">
                    <span class="min-w-0 flex-1">
                        <span class="block font-mono text-[13px] font-medium">{extension.label}</span>
                        <span class="block text-[12.5px] text-muted-foreground">{extension.about}</span>
                    </span>
                    <Button
                        variant="outline"
                        size="sm"
                        disabled={working}
                        aria-label="Turn on {extension.label}"
                        onclick={() => turnOn(extension.name)}
                    >
                        Turn on
                    </Button>
                </li>
            {/each}
        </ul>
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root open={removing !== null} onOpenChange={(open) => !open && (removing = null)}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Turn off {removing?.label} in {database.name}?</Dialog.Title>
            <Dialog.Description>
                If a column or an index still uses it, PostgreSQL refuses and it stays on.
            </Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" type="button" onclick={() => (removing = null)}>Keep it on</Button>
            <Button type="button" disabled={working} onclick={turnOff}>Turn it off</Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
