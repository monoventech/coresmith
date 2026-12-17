<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Spinner } from '@/components/ui/spinner'
    import type { RestoreState } from '@/lib/databases'
    import { listed, restoreStep } from '@/lib/databases'
    import { router } from '@inertiajs/svelte'

    let {
        restore,
        server,
        database
    }: {
        restore: RestoreState
        server: { id: string }
        database: { id: string; name: string }
    } = $props()

    let asking = $state(false)
    let working = $state(false)

    const apps = $derived(listed(restore.apps))
    const several = $derived(restore.apps.length > 1)

    function takeOver() {
        router.post(
            route('servers.databases.take-over', [server.id, database.id]),
            {},
            {
                preserveScroll: true,
                onStart: () => (working = true),
                onFinish: () => ((working = false), (asking = false))
            }
        )
    }
</script>

{#if restore.state === 'running'}
    <p
        class="tint-primary mb-4 flex items-center gap-3 rounded-xl border px-4.5 py-3 text-[13.5px] max-sm:px-3.5 max-sm:text-[12.5px]"
        role="status"
        data-testid="restore-status"
    >
        <Spinner role="presentation" aria-hidden="true" />
        <span>
            <span class="font-semibold">
                {restore.back
                    ? `Making ${database.name} as ${restore.copy_of} was at ${restore.when} UTC.`
                    : `Filling ${database.name} from the ${restore.when} backup of ${restore.copy_of}.`}
            </span>
            {restoreStep(restore.step, database.name, true, restore.back)}
        </span>
    </p>
{:else if restore.state === 'done'}
    <div
        class="tint-success mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 text-[13.5px] max-sm:px-3.5 max-sm:text-[12.5px]"
        role="status"
        data-testid="restore-status"
    >
        <p class="m-0 min-w-0 flex-1 max-sm:basis-full">
            <span class="font-semibold">
                {restore.back
                    ? `${database.name} holds ${restore.copy_of} as it was at ${restore.when} UTC.`
                    : `${database.name} holds the ${restore.when} backup of ${restore.copy_of}.`}
            </span>
            {#if restore.apps.length > 0}{apps} still {several ? 'use' : 'uses'} {restore.copy_of}.{/if}
        </p>
        {#if restore.apps.length > 0}
            <button
                type="button"
                class="focus-ring quick-action h-8! px-3! text-[12.5px]! max-sm:h-11!"
                onclick={() => (asking = true)}>Switch to {database.name}</button
            >
        {/if}
    </div>
{:else if restore.error}
    <p
        class="tint-destructive mb-4 rounded-xl border px-4.5 py-3 text-[13.5px] max-sm:px-3.5 max-sm:text-[12.5px]"
        role="alert"
        data-testid="restore-status"
    >
        {restore.error}
    </p>
{/if}

<Dialog.Root bind:open={asking}>
    <Dialog.Content data-testid="take-over-dialog">
        <Dialog.Header>
            <Dialog.Title>Switch {apps} to {database.name}?</Dialog.Title>
            <Dialog.Description>
                Coresmith gives {several ? 'them' : 'it'} the new address and password, then restarts {several
                    ? 'them'
                    : 'it'}. Anything saved in {restore.copy_of} since {restore.when}
                {restore.back ? 'UTC ' : ''}isn't in {database.name}. {restore.copy_of} itself stays as it is.
            </Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer class="mt-6">
            <Button variant="ghost" onclick={() => (asking = false)}>Cancel</Button>
            <Button disabled={working} onclick={takeOver}
                >{working ? 'Switching…' : `Switch to ${database.name}`}</Button
            >
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
