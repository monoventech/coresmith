<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import FieldError from '@/components/FieldError.svelte'
    import PlanNote from '@/components/settings/PlanNote.svelte'
    import { Badge } from '@/components/ui/badge'
    import { Button, buttonVariants } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import * as Progress from '@/components/ui/progress'
    import * as RadioGroup from '@/components/ui/radio-group'
    import type { DatabaseReplica } from '@/lib/databases'
    import { cn } from '@/lib/utils'
    import { Link, router } from '@inertiajs/svelte'

    let {
        replica,
        server,
        database,
        busy = false,
        switching = $bindable(false)
    }: {
        replica: DatabaseReplica
        server: { id: string; name: string }
        database: { id: string; name: string }
        busy?: boolean
        switching?: boolean
    } = $props()

    let adding = $state(false)
    let removing = $state(false)
    let working = $state(false)
    let picked = $state('')
    let error = $state<string | undefined>()
    let copied = $state<string | null>(null)

    const other = $derived(replica.on?.name ?? '')
    const usable = $derived(replica.places.filter((place) => place.reason === null))
    const target = $derived(usable.find((place) => place.id === picked) ?? null)
    const without = $derived(replica.down)
    const copying = $derived(replica.state === 'copying')
    const badge = $derived.by(() => {
        if (replica.state !== 'following') {
            return null
        }

        if (replica.error || replica.down) {
            return replica.down
                ? { tone: 'warning' as const, label: 'Ready to take over' }
                : { tone: 'destructive' as const, label: 'Not following' }
        }

        return replica.behind || replica.catching_up
            ? { tone: 'warning' as const, label: replica.behind ? 'Behind' : 'Catching up' }
            : { tone: 'success' as const, label: 'Up to date' }
    })
    const addresses = $derived(
        replica.address === null
            ? []
            : [
                  { label: `On ${other}`, value: replica.address.here },
                  ...(replica.address.elsewhere === null
                      ? []
                      : [{ label: `On ${server.name} and your apps' servers`, value: replica.address.elsewhere }])
              ]
    )

    const href = (name: string) => route(`servers.databases.replica.${name}`, [server.id, database.id])

    function send(name: string, data: Record<string, string | boolean>, done: () => void) {
        router.post(href(name), data, {
            preserveScroll: true,
            onStart: () => ((working = true), (error = undefined)),
            onSuccess: done,
            onError: (errors) => (error = errors.server ?? "Coresmith couldn't start it. Try again."),
            onFinish: () => (working = false)
        })
    }

    function open() {
        picked = usable.length === 1 ? usable[0].id : ''
        error = undefined
        adding = true
    }

    function add(event: SubmitEvent) {
        event.preventDefault()

        if (target === null) {
            error = 'Pick a server.'

            return
        }

        send('store', { server: target.id }, () => (adding = false))
    }

    function remove() {
        router.delete(href('destroy'), {
            preserveScroll: true,
            onStart: () => (working = true),
            onFinish: () => ((working = false), (removing = false))
        })
    }

    async function copy(value: string) {
        await navigator.clipboard.writeText(value)
        copied = value
        setTimeout(() => (copied = null), 2000)
    }
</script>

<div class="rounded-xl border border-border bg-card px-5.5 py-5" data-testid="replica-card">
    <div class="mb-1 flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
        <h3 class="type-h3 m-0">Replica</h3>
        {#if badge}<Badge variant={badge.tone} dot>{badge.label}</Badge>{/if}
    </div>

    {#if replica.state === 'off'}
        <p class="m-0 text-[12.5px] text-muted-foreground">
            A second server that keeps a live copy of every {replica.engine} database on {server.name}. If {server.name}
            goes down, you switch to it and your apps go on there.
        </p>
        {#if replica.left.length > 0}
            <p class="m-0 mt-2 text-[12.5px] text-muted-foreground" data-testid="replica-left">
                {replica.left.join(' and ')} still {replica.left.length === 1 ? 'has' : 'have'} an old copy. Coresmith clears
                it once {replica.left.length === 1 ? 'that server answers' : 'they answer'}.
            </p>
        {/if}
        {#if replica.plan_note}
            <div class="mt-3"><PlanNote note={replica.plan_note} /></div>
        {:else if replica.can_change}
            <div class="mt-3">
                <Button variant="outline" size="sm" disabled={busy || working} onclick={open}>Add a replica</Button>
            </div>
        {/if}
    {:else if (replica.state === 'starting' || replica.state === 'copying') && !replica.stuck}
        <p class="m-0 text-[12.5px] text-muted-foreground" role="status" data-testid="replica-copying">
            {replica.state === 'starting'
                ? `Getting ${other} ready.`
                : `Copying ${replica.size ?? 'the databases'} to ${other}.`}
            {replica.state === 'starting' && replica.restarts
                ? `${replica.engine} on ${server.name} restarts once, so apps can't reach it for a few seconds.`
                : `${server.name} keeps working meanwhile.`}
        </p>
        {#if replica.progress !== null}
            <div class="mt-3 flex items-center gap-3">
                <Progress.Root value={replica.progress} aria-label="Copied so far" class="flex-1" />
                <span class="text-[12.5px] tabular-nums">{replica.progress}%</span>
            </div>
        {/if}
        {#if replica.can_change && replica.state === 'copying'}
            <div class="mt-3">
                <Button variant="ghost" size="sm" class="-ml-3" disabled={working} onclick={() => (removing = true)}>
                    Stop copying
                </Button>
            </div>
        {/if}
    {:else if replica.state === 'stopping' && !replica.stuck}
        <p class="m-0 text-[12.5px] text-muted-foreground" role="status">Removing it from {other}.</p>
    {:else if replica.state === 'switching'}
        <p class="m-0 text-[12.5px] text-muted-foreground" role="status">Switching to {other}.</p>
    {:else if replica.state === 'returning'}
        <p class="m-0 text-[12.5px] text-muted-foreground" role="status" data-testid="replica-returning">
            {other} becomes the replica once it answers again. Coresmith keeps the data it had before the switch for 7 days.
        </p>
        {#if replica.error}
            <p class="tint-warning m-0 mt-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]">{replica.error}</p>
        {/if}
        {@render foot(false)}
    {:else if replica.state === 'failed' || replica.stuck}
        <p class="tint-destructive m-0 mt-2 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="alert">
            {replica.error ?? 'That stopped before it finished.'}
        </p>
        {#if replica.can_change}
            <div class="mt-3 flex flex-wrap gap-2">
                <Button
                    variant="outline"
                    size="sm"
                    disabled={busy || working}
                    onclick={() => send('again', {}, () => {})}
                >
                    Try again
                </Button>
                <Button variant="ghost" size="sm" disabled={working} onclick={() => (removing = true)}>
                    Remove it
                </Button>
            </div>
        {/if}
    {:else}
        {#if replica.error}
            <p class="tint-warning m-0 mt-2 mb-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="alert">
                {replica.error}
            </p>
        {/if}
        <p class="m-0 text-[12.5px] text-muted-foreground" data-testid="replica-state">
            {#if replica.on?.href}
                <Link
                    href={replica.on.href}
                    class="focus-ring rounded-sm font-mono text-primary-strong underline-offset-4 hover:underline"
                >
                    {other}
                </Link>
            {:else}
                <span class="font-mono">{other}</span>
            {/if}
            {#if replica.catching_up && !replica.down}
                is catching up with {server.name}.
            {:else if replica.behind && !replica.down}
                is {replica.behind} behind {server.name}.
            {:else if replica.current_until && (replica.error || replica.down)}
                has every change up to {replica.current_until}.
            {:else}
                has every change.
            {/if}
        </p>
        {#if replica.unlinked.length > 0}
            <p
                class="tint-warning m-0 mt-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]"
                data-testid="replica-unlinked"
            >
                {replica.unlinked.join(' and ')} can't reach {other}, so apps there couldn't follow a switch. Allow UDP
                port 51872 into one of the two in your provider's firewall.
            </p>
        {/if}
        {#if addresses.length > 0}
            <div class="mt-4 border-t border-border pt-3.5" data-testid="replica-address">
                <h4 class="type-caption m-0 mb-1 text-muted-foreground">Read from it</h4>
                <p class="m-0 mb-2 text-[12.5px] text-muted-foreground">
                    For reports and other long reads. Use {database.name}'s name, user and password.
                </p>
                <dl class="m-0 flex flex-col gap-1">
                    {#each addresses as address (address.value)}
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <dt class="text-[12.5px] text-muted-foreground">{address.label}</dt>
                            <dd class="m-0 flex items-center gap-2 font-mono text-[12.5px]">
                                {address.value}
                                <Button
                                    variant="outline"
                                    size="xs"
                                    class="max-sm:h-11 max-sm:px-3.5"
                                    aria-label="Copy {address.value}"
                                    onclick={() => copy(address.value)}
                                >
                                    {copied === address.value ? 'Copied' : 'Copy'}
                                </Button>
                            </dd>
                        </div>
                    {/each}
                </dl>
            </div>
        {/if}
        {@render foot(true)}
    {/if}
</div>

{#snippet foot(ready: boolean)}
    {#if replica.can_change}
        <div class="mt-4 flex flex-wrap gap-2 border-t border-border pt-3.5">
            {#if ready}
                <Button
                    variant="outline"
                    size="sm"
                    disabled={busy || working || ((replica.error !== null || replica.catching_up) && !replica.down)}
                    onclick={() => (switching = true)}
                >
                    Switch to {other}
                </Button>
            {/if}
            <Button variant="ghost" size="sm" disabled={working} onclick={() => (removing = true)}>Remove</Button>
        </div>
    {/if}
{/snippet}

<Dialog.Root bind:open={adding}>
    <Dialog.Content class="sm:max-w-136" data-testid="replica-dialog">
        <form onsubmit={add} novalidate>
            <Dialog.Header>
                <Dialog.Title>Add a replica of {replica.engine} on {server.name}</Dialog.Title>
                <Dialog.Description>
                    Coresmith installs the same {replica.engine} on the server you pick, copies every database over and keeps
                    the copy up to date. {replica.restarts
                        ? `${replica.engine} on ${server.name} restarts once first, so apps can't reach it for a few seconds.`
                        : `${server.name} keeps working meanwhile.`}
                </Dialog.Description>
            </Dialog.Header>
            <div class="mt-4">
                {#if replica.places.length === 0}
                    <p class="m-0 text-[13px] text-muted-foreground" data-testid="replica-no-servers">
                        {server.name} is this team's only server. Add another one first.
                    </p>
                {:else}
                    <p id="replica-place-label" class="m-0 mb-2 text-[13px] font-medium">Keep it on</p>
                    <RadioGroup.Root
                        value={picked}
                        onValueChange={(value) => ((picked = value), (error = undefined))}
                        aria-labelledby="replica-place-label"
                        class="max-h-64 gap-2 overflow-y-auto p-0.5"
                    >
                        {#each replica.places as place (place.id)}
                            <label
                                class={cn(
                                    'flex min-h-11 items-start gap-3 rounded-xl border px-3.5 py-3',
                                    place.reason === null ? 'cursor-pointer hover:bg-muted' : 'cursor-not-allowed',
                                    picked === place.id ? 'option-selected' : 'border-border'
                                )}
                                data-testid="replica-place"
                            >
                                <RadioGroup.Item
                                    value={place.id}
                                    disabled={place.reason !== null}
                                    aria-labelledby={`replica-place-${place.id}`}
                                    aria-describedby={place.reason ? `replica-place-${place.id}-why` : undefined}
                                    class="mt-0.5"
                                />
                                <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                                    <span
                                        id={`replica-place-${place.id}`}
                                        class={cn(
                                            'font-mono text-[13px] font-medium break-all',
                                            place.reason !== null && 'text-muted-foreground'
                                        )}
                                    >
                                        {place.name}
                                    </span>
                                    {#if place.reason}
                                        <span
                                            id={`replica-place-${place.id}-why`}
                                            class="text-[12.5px] text-muted-foreground"
                                        >
                                            {place.reason}
                                        </span>
                                    {/if}
                                </span>
                            </label>
                        {/each}
                    </RadioGroup.Root>
                {/if}
                <FieldError message={error} />
            </div>
            <Dialog.Footer class="mt-6">
                <Button type="button" variant="ghost" onclick={() => (adding = false)}>
                    {usable.length === 0 ? 'Close' : 'Cancel'}
                </Button>
                {#if usable.length === 0}
                    <Link href={route('servers.create')} class={buttonVariants()}>Add a server</Link>
                {:else}
                    <Button type="submit" disabled={working || target === null}>
                        {target ? `Copy to ${target.name}` : 'Add the replica'}
                    </Button>
                {/if}
            </Dialog.Footer>
        </form>
    </Dialog.Content>
</Dialog.Root>

{#snippet whole(name: string)}<span class="whitespace-nowrap">{name}</span>{/snippet}

<Dialog.Root bind:open={switching}>
    <Dialog.Content data-testid="switch-dialog">
        <Dialog.Header>
            <Dialog.Title>
                {without ? `Switch to ${other} without ${server.name}?` : `Switch to ${other}?`}
            </Dialog.Title>
            <Dialog.Description>
                {#if without}
                    {@render whole(other)} has every change up to {replica.current_until ?? 'the last one it got'}.
                    Anything saved on {@render whole(server.name)}
                    after that isn't there.
                {:else}
                    {replica.engine} stops on {@render whole(server.name)}, and {@render whole(other)} takes over with every
                    change. Apps can't reach their databases for a few seconds, then restart with the new address. {@render whole(
                        server.name
                    )} becomes the replica.
                {/if}
            </Dialog.Description>
        </Dialog.Header>
        {#if without}
            <p class="m-0 mt-3 text-[13px]">
                Apps on other servers restart with the new address now. When {@render whole(server.name)} is back, its own
                apps do too and it becomes the replica. Coresmith keeps the data it had for 7 days.
            </p>
        {/if}
        <Dialog.Footer class="mt-6">
            <Button variant="ghost" onclick={() => (switching = false)}>Cancel</Button>
            <Button
                variant={without ? 'destructive' : 'default'}
                disabled={working}
                onclick={() => send('switch', { without }, () => (switching = false))}
            >
                {working ? 'Switching…' : `Switch to ${other}`}
            </Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root bind:open={removing}>
    <Dialog.Content data-testid="remove-replica-dialog">
        <Dialog.Header>
            <Dialog.Title>{copying ? 'Stop copying?' : 'Remove the replica?'}</Dialog.Title>
            <Dialog.Description>
                Coresmith deletes the copy and {replica.engine} from {@render whole(other)}, along with any older data
                kept from a switch.
                {@render whole(server.name)} and your apps stay as they are.
            </Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer class="mt-6">
            <Button variant="ghost" onclick={() => (removing = false)}>Cancel</Button>
            <Button variant="destructive" disabled={working} onclick={remove}>
                {copying ? 'Stop and remove it' : 'Remove the replica'}
            </Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
