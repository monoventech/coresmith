<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Spinner } from '@/components/ui/spinner'
    import type { RestoreState } from '@/lib/databases'
    import { restoreStep, some } from '@/lib/databases'
    import { cn } from '@/lib/utils'
    import { Link, router } from '@inertiajs/svelte'
    import { tick, untrack } from 'svelte'

    let {
        restore,
        server,
        database
    }: {
        restore: RestoreState
        server: { id: string }
        database: { id: string; name: string }
    } = $props()

    const SHOWN = 3

    let asking = $state(false)
    let working = $state(false)
    let seen = $state<string[]>([])
    let notice = $state<HTMLElement | null>(null)

    const names = (apps: RestoreState['apps']) => some(apps.map((app) => app.name))
    const switching = $derived(restore.apps.filter((app) => app.state === 'switching'))
    const failed = $derived(restore.apps.filter((app) => app.state === 'failed'))
    const left = $derived(restore.apps.filter((app) => app.state !== 'switching'))
    const away = $derived(left.filter((app) => app.away !== null))
    const reached = $derived(left.filter((app) => app.away === null))
    const switched = $derived(seen.filter((name) => restore.apps.every((app) => app.name !== name)))
    const busy = $derived(switching.length > 0)
    const retrying = $derived(failed.length > 0 && failed.length === left.length)

    $effect(() => {
        const found = switching.map((app) => app.name)
        untrack(() => (seen = [...new Set([...seen, ...found])]))
    })

    $effect(() => {
        if (!busy) {
            return
        }

        const timer = setInterval(() => router.reload({ only: ['restore', 'connected', 'pool'] }), 3000)

        return () => clearInterval(timer)
    })

    let sent = false

    function takeOver() {
        const asked = asking

        router.post(
            route('servers.databases.take-over', [server.id, database.id]),
            {},
            {
                preserveScroll: true,
                onStart: () => (working = true),
                onFinish: () => {
                    working = false
                    sent = asked
                    asking = false

                    if (!asked) {
                        tick().then(() => notice?.focus())
                    }
                }
            }
        )
    }

    function afterAsking(event: Event) {
        if (sent) {
            event.preventDefault()
            sent = false
            notice?.focus()
        }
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
        bind:this={notice}
        tabindex="-1"
        class={cn(
            'mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 text-[13.5px] outline-none max-sm:px-3.5 max-sm:text-[12.5px]',
            busy ? 'tint-primary' : failed.length > 0 ? 'tint-warning' : 'tint-success'
        )}
        role="status"
        data-testid="restore-status"
    >
        {#if busy}<Spinner role="presentation" aria-hidden="true" />{/if}
        <div class="flex min-w-0 flex-1 flex-col gap-1 max-sm:basis-[calc(100%-2.5rem)]">
            <p class="m-0">
                {#if busy}
                    <span class="font-semibold">Switching {names(switching)} to {database.name}.</span>
                    {switching.length === 1 ? 'It restarts' : 'They restart'} with the new address.
                {:else}
                    <span class="font-semibold">
                        {#if switched.length > 0}
                            {some(switched)}
                            {switched.length === 1 ? 'uses' : 'use'}
                            {database.name} now.
                        {:else if restore.back}
                            {database.name} holds {restore.copy_of} as it was at {restore.when} UTC.
                        {:else}
                            {database.name} holds the {restore.when} backup of {restore.copy_of}.
                        {/if}
                    </span>
                    {#if left.length > failed.length}
                        {names(left.filter((app) => app.state === null))} still {left.length - failed.length === 1
                            ? 'uses'
                            : 'use'}
                        {restore.copy_of}.
                    {/if}
                {/if}
            </p>
            {#each failed.slice(0, SHOWN) as app (app.href)}
                <p class="m-0 wrap-anywhere" data-testid="not-switched">
                    <Link
                        href={app.href}
                        class="focus-ring rounded-sm font-mono text-primary-strong underline-offset-4 hover:underline"
                    >
                        {app.name}
                    </Link> didn't switch. {app.error}
                </p>
            {/each}
            {#if failed.length > SHOWN}
                <p class="m-0">{failed.length - SHOWN} more didn't either.</p>
            {/if}
        </div>
        {#if !busy && left.length > 0}
            <button
                type="button"
                class="focus-ring quick-action h-8! px-3! text-[12.5px]! disabled:cursor-not-allowed disabled:opacity-50 max-sm:h-11!"
                disabled={working}
                onclick={() => (retrying ? takeOver() : (asking = true))}
            >
                {retrying ? 'Try again' : `Switch to ${database.name}`}
            </button>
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
    <Dialog.Content data-testid="take-over-dialog" onCloseAutoFocus={afterAsking}>
        <Dialog.Header>
            <Dialog.Title>Switch {names(left)} to {database.name}?</Dialog.Title>
            <Dialog.Description class="flex flex-col gap-2.5">
                <span>
                    Anything saved in {restore.copy_of} since {restore.when}
                    {restore.back ? 'UTC ' : ''}isn't in {database.name}. {restore.copy_of} itself stays as it is.
                </span>
                {#if reached.length > 0}
                    <span>
                        Coresmith gives {left.length === 1 ? 'it' : away.length > 0 ? names(reached) : 'them'} the new address
                        and password, then restarts {reached.length === 1 ? 'it' : 'them'}.
                        {reached.length === 1
                            ? `If it doesn't start, it goes back to ${restore.copy_of}.`
                            : `An app that doesn't start goes back to ${restore.copy_of}.`}
                    </span>
                {/if}
                {#if away.length > 0}
                    <span>
                        {some([...new Set(away.flatMap((app) => app.away ?? []))])} isn't answering, so {names(away)}
                        {away.length === 1 ? 'gets' : 'get'} the new address and password for when
                        {away.length === 1 ? 'it runs' : 'they run'} again. To bring {away.length === 1 ? 'it' : 'them'} back
                        sooner, move {away.length === 1 ? 'it' : 'them'} to another server after this.
                    </span>
                {/if}
            </Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer class="mt-6">
            <Button variant="ghost" onclick={() => (asking = false)}>Cancel</Button>
            <Button disabled={working} onclick={takeOver}>
                {working ? 'Switching…' : `Switch to ${database.name}`}
            </Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
