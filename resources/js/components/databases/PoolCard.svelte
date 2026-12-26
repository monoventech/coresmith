<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import FieldError from '@/components/FieldError.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import * as RadioGroup from '@/components/ui/radio-group'
    import { ask } from '@/lib/databaseData'
    import type { DatabasePool, PoolNumbers } from '@/lib/databases'
    import { some } from '@/lib/databases'
    import { cn } from '@/lib/utils'
    import { router } from '@inertiajs/svelte'

    let {
        pool,
        serverName,
        databaseName,
        href,
        apps,
        restartHref,
        busy = false
    }: {
        pool: DatabasePool
        serverName: string
        databaseName: string
        href: string
        apps: string[]
        restartHref: string
        busy?: boolean
    } = $props()

    const WAYS = [
        {
            value: 'session',
            label: 'They open one for each request',
            note: 'PHP apps do, such as Laravel and WordPress. Everything works as it did.'
        },
        {
            value: 'transaction',
            label: 'They keep theirs open',
            note: "Most Node.js, Python, Ruby, Go and Java apps do. LISTEN, session locks, SET and temporary tables only last until a transaction ends, and PHP apps don't work this way."
        }
    ]

    const names = new Intl.ListFormat('en-GB', { style: 'long', type: 'conjunction' })

    let asking = $state<'set' | 'off' | null>(null)
    let mode = $state('session')
    let size = $state<number | null>(null)
    let working = $state(false)
    let errors = $state<Record<string, string>>({})
    let numbers = $state<PoolNumbers | null>(null)

    const on = $derived(pool.state === 'on')
    const settled = $derived(on && !pool.changing && !pool.stopped)
    const waiting = $derived(
        names.format([...pool.to_restart, ...(pool.more_to_restart > 0 ? [`${pool.more_to_restart} more`] : [])])
    )
    const several = $derived(pool.to_restart.length + pool.more_to_restart !== 1)

    const finishing = $derived(
        [
            waiting === '' ? '' : `${waiting} ${several ? 'have' : 'has'} to restart.`,
            pool.to_edit.length === 0
                ? ''
                : `${waiting === '' ? 'change' : 'Change'} port ${pool.port} to 5432 in the variables of ${names.format(pool.to_edit)}, then restart ${pool.to_edit.length === 1 ? 'it' : 'them'}.`
        ]
            .filter((step) => step !== '')
            .join(' ')
    )

    function open() {
        mode = pool.mode
        size = pool.size
        errors = {}
        asking = 'set'
    }

    function startAgain() {
        mode = pool.mode
        size = pool.size
        send()
    }

    function restartApps() {
        router.post(
            restartHref,
            {},
            { preserveScroll: true, onStart: () => (working = true), onFinish: () => (working = false) }
        )
    }

    function send() {
        const options = {
            preserveScroll: true,
            onStart: () => (working = true),
            onSuccess: () => (asking = null),
            onError: (failed: Record<string, string>) => (errors = failed),
            onFinish: () => (working = false)
        }

        if (asking === 'off') {
            router.delete(href, options)
        } else {
            router.post(href, { mode, size }, options)
        }
    }

    $effect(() => {
        const request = new AbortController()

        numbers = null

        if (settled) {
            void ask<{ numbers: PoolNumbers | null }>(href, undefined, request.signal).then((reply) => {
                if (!request.signal.aborted) {
                    numbers = reply.answer?.numbers ?? null
                }
            })
        }

        return () => request.abort()
    })
</script>

<div class="rounded-xl border border-border bg-card px-5.5 py-5" data-testid="pool-card">
    <h3 class="type-h3 m-0 mb-1">Connection pooling</h3>

    {#if pool.state === 'off' || pool.state === 'failed'}
        <p class="m-0 text-[12.5px] text-muted-foreground">
            Keeps connections to PostgreSQL open and lends them to your apps. An app that opens one for each request
            answers a little faster, and at a busy moment it waits its turn instead of failing with "too many clients".
        </p>
        {#if pool.error}
            <p class="tint-destructive m-0 mt-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="alert">
                {pool.error} Your apps connect as before.
            </p>
        {/if}
        {#if pool.can_change}
            <div class="mt-3">
                <Button variant="outline" size="sm" class="max-sm:h-11" disabled={busy || working} onclick={open}>
                    {pool.state === 'failed' ? 'Try again' : 'Turn on'}
                </Button>
            </div>
        {/if}
    {:else if pool.state === 'starting'}
        <p class="tint-primary m-0 mt-2 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="status">
            Setting it up on {serverName}. Your apps connect as before until it's ready.
        </p>
    {:else if on}
        <p class="m-0 text-[13px]">
            Up to {pool.size} connections, for apps that {pool.mode === 'session'
                ? 'open one for each request'
                : 'keep theirs open'}.
            {#if numbers}
                <span class="text-muted-foreground" data-testid="pool-numbers">
                    {numbers.busy} in use now{numbers.waiting > 0 ? `, ${numbers.waiting} waiting for one` : ''}.
                </span>
            {/if}
        </p>
        {#if pool.stopped}
            {@render stopped()}
        {:else if pool.changing}
            <p class="tint-primary m-0 mt-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="status">
                Saving your change. Apps keep using the pool.
            </p>
        {:else if pool.error}
            <p class="tint-destructive m-0 mt-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="alert">
                {pool.error}
            </p>
        {:else if waiting !== '' && pool.restarting}
            <p class="tint-primary m-0 mt-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="status">
                Restarting {waiting} to use it.
            </p>
        {:else if waiting !== ''}
            {@render unswitched(`${waiting} still ${several ? 'connect' : 'connects'} straight to PostgreSQL.`)}
        {/if}
        {#if pool.mode === 'transaction'}
            <p class="m-0 mt-2 text-[12.5px] text-muted-foreground">
                Deploys run migrations straight on PostgreSQL. If you run one yourself and it fails on a lock, use port
                5432.
            </p>
        {/if}
        {#if pool.can_change}
            <div class="mt-3 flex flex-wrap gap-2">
                <Button
                    variant="outline"
                    size="sm"
                    class="max-sm:h-11"
                    disabled={busy || working || pool.changing}
                    onclick={open}
                >
                    Change
                </Button>
                <Button
                    variant="ghost"
                    size="sm"
                    class="max-sm:h-11"
                    disabled={busy || working || pool.changing}
                    onclick={() => (asking = 'off')}
                >
                    Turn off
                </Button>
            </div>
        {/if}
    {:else}
        {#if finishing === '' || pool.restarting}
            <p class="tint-primary m-0 mt-2 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="status">
                {pool.restarting
                    ? `Turning it off. Restarting ${waiting} to connect straight to PostgreSQL.`
                    : 'Turning it off.'}
            </p>
        {:else}
            {@render unswitched(`Turned off, and it keeps running until you're done: ${finishing}`)}
        {/if}
        {#if pool.stopped}
            {@render stopped()}
        {/if}
        {#if pool.can_change && finishing !== ''}
            <div class="mt-3">
                <Button variant="outline" size="sm" class="max-sm:h-11" disabled={busy || working} onclick={startAgain}>
                    Turn it back on
                </Button>
            </div>
        {/if}
    {/if}
</div>

{#snippet unswitched(said: string)}
    <div
        class="tint-warning mt-3 flex flex-wrap items-center gap-x-4 gap-y-2.5 rounded-lg border px-3.5 py-2.5 text-[12.5px]"
        role="status"
    >
        <p class="m-0 min-w-0 flex-1 basis-64">{said}</p>
        {#if pool.can_restart}
            <Button
                variant="outline"
                size="sm"
                class="text-foreground max-sm:h-11"
                disabled={busy || working}
                onclick={restartApps}
            >
                Restart {several ? 'them' : 'it'}
            </Button>
        {/if}
    </div>
{/snippet}

{#snippet stopped()}
    <div
        class="tint-destructive mt-3 flex flex-wrap items-center gap-x-4 gap-y-2.5 rounded-lg border px-3.5 py-2.5 text-[12.5px]"
        role="alert"
    >
        <p class="m-0 min-w-0 flex-1 basis-64">
            It stopped running, so apps that use it can't reach this database.
            {pool.error ?? 'Coresmith keeps trying to start it.'}
        </p>
        {#if pool.can_change && on}
            <Button
                variant="outline"
                size="sm"
                class="text-foreground max-sm:h-11"
                disabled={busy || working || pool.changing}
                onclick={startAgain}
            >
                {pool.changing ? 'Starting…' : 'Start it now'}
            </Button>
        {/if}
    </div>
{/snippet}

<Dialog.Root bind:open={() => asking === 'set', (open) => !open && (asking = null)}>
    <Dialog.Content>
        <form
            class="flex flex-col gap-4"
            onsubmit={(event) => {
                event.preventDefault()
                send()
            }}
        >
            <Dialog.Header>
                <Dialog.Title>Connection pooling for {databaseName}</Dialog.Title>
                <Dialog.Description>
                    {on
                        ? 'Your apps keep using the pool while it changes.'
                        : apps.length === 0
                          ? 'Apps you connect to this database use it from then on.'
                          : `Once it's ready, Coresmith restarts ${some(apps)} to use it, which takes a few seconds.`}
                </Dialog.Description>
            </Dialog.Header>
            <div class="flex flex-col gap-1.5">
                <p id="pool-mode-label" class="m-0 text-[13px] font-medium">How your apps use connections</p>
                <RadioGroup.Root bind:value={mode} aria-labelledby="pool-mode-label" class="gap-2">
                    {#each WAYS as way (way.value)}
                        <label
                            class={cn(
                                'flex cursor-pointer items-start gap-3 rounded-md border px-3.5 py-3 hover:bg-muted',
                                mode === way.value ? 'option-selected' : 'border-border'
                            )}
                        >
                            <RadioGroup.Item
                                value={way.value}
                                class="mt-0.5"
                                aria-labelledby="pool-mode-{way.value}"
                                aria-describedby="pool-mode-{way.value}-note"
                            />
                            <span class="flex min-w-0 flex-col gap-0.5">
                                <span id="pool-mode-{way.value}" class="text-[13.5px] font-medium">{way.label}</span>
                                <span id="pool-mode-{way.value}-note" class="text-[12px] text-muted-foreground">
                                    {way.note}
                                </span>
                            </span>
                        </label>
                    {/each}
                </RadioGroup.Root>
                <FieldError message={errors.mode} />
            </div>
            <div class="flex flex-col gap-1.5">
                <Label for="pool-size">Connections to PostgreSQL</Label>
                <Input
                    id="pool-size"
                    type="number"
                    inputmode="numeric"
                    min={pool.fewest}
                    max={pool.most}
                    bind:value={size}
                    class="w-32 max-sm:h-11"
                    aria-describedby="pool-size-hint"
                    aria-invalid={errors.size ? 'true' : undefined}
                />
                <p id="pool-size-hint" class="m-0 text-[12px] text-muted-foreground">
                    The most it opens at once, up to {pool.most} here.{mode === 'session'
                        ? ' A queue worker, or anything else that keeps running, holds one for itself.'
                        : ''}
                </p>
                <FieldError message={errors.size} />
            </div>
            <Dialog.Footer>
                <Button variant="ghost" type="button" onclick={() => (asking = null)}>Cancel</Button>
                <Button type="submit" disabled={working}>{on ? 'Save' : 'Turn on'}</Button>
            </Dialog.Footer>
        </form>
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root bind:open={() => asking === 'off', (open) => !open && (asking = null)}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Turn off connection pooling?</Dialog.Title>
            <Dialog.Description>
                {apps.length === 0
                    ? 'Anything that still uses its port loses its connection.'
                    : `Coresmith restarts ${some(apps)} to connect straight to PostgreSQL, which takes a few seconds.`}
            </Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" type="button" onclick={() => (asking = null)}>Keep it on</Button>
            <Button variant="destructive" type="button" disabled={working} onclick={send}>Turn off</Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
