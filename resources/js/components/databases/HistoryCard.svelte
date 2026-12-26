<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import FieldError from '@/components/FieldError.svelte'
    import RestorePlaceSelect from '@/components/databases/RestorePlaceSelect.svelte'
    import PlanNote from '@/components/settings/PlanNote.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import type { DatabaseHistory } from '@/lib/databases'
    import { firstPlace } from '@/lib/databases'
    import { Link, router } from '@inertiajs/svelte'
    import { untrack } from 'svelte'

    let {
        history,
        server,
        database,
        busy = false,
        stopped = false
    }: {
        history: DatabaseHistory
        server: { id: string; name: string }
        database: { id: string; name: string }
        busy?: boolean
        stopped?: boolean
    } = $props()

    let asking = $state<'on' | 'off' | null>(null)
    let working = $state(false)
    let picked = $state(
        untrack(() =>
            history.places.some((place) => place.id === server.id && place.reason !== null)
                ? (history.windows.at(-1)?.until ?? '')
                : ''
        )
    )
    let on = $state(untrack(() => firstPlace(history.places)))
    let errors = $state<Record<string, string>>({})

    const month = new Intl.DateTimeFormat('en-GB', { month: 'short', timeZone: 'UTC' })
    const weekday = new Intl.DateTimeFormat('en-GB', { weekday: 'long' })
    const clock = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit' })
    const at = (moment: string) => new Date(`${moment}Z`)
    const shown = (moment: string) => `${month.format(at(moment))} ${at(moment).getUTCDate()}, ${moment.slice(11, 16)}`
    const minute = (time: number) => `${new Date(time).toISOString().slice(0, 16)}:00`
    const exact = (moment: string) => (moment.length === 16 ? `${moment}:00` : moment.slice(0, 19))
    const holds = (moment: string) => history.windows.some((each) => each.from <= moment && moment <= each.until)

    const first = $derived(history.windows[0]?.from ?? '')
    const last = $derived(history.windows.at(-1)?.until ?? '')
    const where = $derived(history.places.find((place) => place.id === on)?.name ?? server.name)
    const chosen = $derived(exact(picked))
    const away = $derived(chosen !== '' && !Number.isNaN(at(chosen).getTime()) && at(chosen).getTimezoneOffset() !== 0)
    const quick = $derived(
        [
            { label: 'The newest moment', moment: last },
            { label: '10 minutes ago', moment: minute(Date.now() - 10 * 60_000) },
            { label: 'An hour ago', moment: minute(Date.now() - 60 * 60_000) },
            { label: 'A day ago', moment: minute(Date.now() - 1440 * 60_000) }
        ].filter((each) => holds(each.moment))
    )

    $effect(() => {
        const next = firstPlace(history.places)

        untrack(() => {
            if (!history.places.some((place) => place.id === on && place.reason === null)) {
                on = next
            }
        })
    })

    function change() {
        const options = {
            preserveScroll: true,
            onStart: () => (working = true),
            onFinish: () => ((working = false), (asking = null))
        }
        const href = route(`servers.databases.history.${asking === 'off' ? 'destroy' : 'store'}`, [
            server.id,
            database.id
        ])

        if (asking === 'off') {
            router.delete(href, options)
        } else {
            router.post(href, {}, options)
        }
    }

    function goBack(event: SubmitEvent) {
        event.preventDefault()

        if (!holds(chosen)) {
            errors = {
                moment:
                    history.windows.length > 1
                        ? 'Coresmith has no changes from that minute. Pick one within the times above.'
                        : `Pick a minute from ${shown(first)} to ${shown(last)} UTC.`
            }

            return
        }

        router.post(
            route('servers.databases.back', [server.id, database.id]),
            { moment: chosen, on },
            {
                preserveScroll: true,
                onStart: () => ((working = true), (errors = {})),
                onError: (failed) => (errors = failed),
                onFinish: () => (working = false)
            }
        )
    }
</script>

<div class="rounded-xl border border-border bg-card px-5.5 py-5" data-testid="history-card">
    <h3 class="type-h3 m-0 mb-1">Go back in time</h3>

    {#if history.state === 'off' || history.state === 'failed'}
        <p class="m-0 text-[12.5px] text-muted-foreground">
            Make a new database as {database.name} was at any minute of the last 7 days, for example just before something
            was deleted. Coresmith keeps every change to {server.name}'s {history.engine} databases in your bucket.
        </p>
        {#if history.error}
            <p class="tint-destructive m-0 mt-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="alert">
                {history.error}
            </p>
        {/if}
        {#if history.needs_bucket}
            <p class="m-0 mt-3 text-[12.5px] text-muted-foreground" data-testid="history-bucket">
                It needs a bucket.
                <Link
                    href={route('teams.index')}
                    class="focus-ring rounded-sm font-medium text-primary-strong no-underline underline-offset-4 hover:underline"
                >
                    Connect one in Settings, Team
                </Link>
            </p>
        {:else if history.plan_note}
            <div class="mt-3"><PlanNote note={history.plan_note} /></div>
        {:else if history.can_change}
            <div class="mt-3">
                <Button
                    variant="outline"
                    size="sm"
                    disabled={busy || stopped || working}
                    onclick={() => (asking = 'on')}
                >
                    Turn on
                </Button>
            </div>
        {/if}
        {#if history.state === 'failed' && history.can_turn_off}
            {@render turnOff()}
        {/if}
    {:else if history.state === 'starting'}
        <p class="tint-primary m-0 mt-2 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="status">
            Turning it on.{history.restarts ? ` ${history.engine} on ${server.name} restarts once.` : ''}
        </p>
    {:else if history.state === 'stopping'}
        <p class="tint-primary m-0 mt-2 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="status">
            Turning it off and deleting the copies from your bucket.
        </p>
    {:else}
        {#if history.error}
            <p class="tint-warning m-0 mt-2 mb-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="alert">
                {history.error}
            </p>
        {/if}

        {#if history.test_copy}
            <p class="m-0 text-[12.5px] text-muted-foreground" data-testid="history-test-copy">
                Test copies can't go back in time, because their kept minutes include the data from before Coresmith hid
                it.
            </p>
        {:else if history.windows.length === 0}
            <p class="m-0 text-[12.5px] text-muted-foreground" role="status" data-testid="history-first">
                {#if history.starting_up}
                    Copying {server.name}'s {history.engine} databases to your bucket. Once that's done, you can go back to
                    any minute from then on.
                {:else}
                    Coresmith keeps every change to {database.name}. The minutes you can go back to show here in a
                    moment.
                {/if}
            </p>
        {:else}
            <p class="m-0 text-[12.5px] text-muted-foreground" data-testid="history-window">
                {#if history.windows.length === 1}
                    Coresmith can make {database.name} as it was at any minute from {shown(first)} to {shown(last)} UTC.
                {:else}
                    Coresmith can make {database.name} as it was at any minute in these times, in UTC:
                {/if}
            </p>
            {#if history.windows.length > 1}
                <ul class="m-0 mt-1.5 flex list-disc flex-col gap-0.5 pl-5 text-[12.5px]">
                    {#each history.windows as each (each.from)}
                        <li>{shown(each.from)} to {shown(each.until)}</li>
                    {/each}
                </ul>
            {/if}

            {#if history.can_go_back}
                <form class="mt-4" onsubmit={goBack} novalidate>
                    <Label for="history-moment" class="mb-1.5">Moment, in UTC</Label>
                    <Input
                        id="history-moment"
                        type="datetime-local"
                        class="max-w-60 font-mono text-[12.5px]"
                        min={first.slice(0, 16)}
                        max={last}
                        step="60"
                        bind:value={picked}
                        aria-invalid={errors.moment ? true : undefined}
                        aria-describedby="history-moment-note"
                    />
                    <FieldError message={errors.moment} />
                    <p id="history-moment-note" class="m-0 mt-1.5 text-[12px] text-muted-foreground">
                        {#if away}That's {weekday.format(at(chosen))}, {clock.format(at(chosen))} where you are.{/if}
                        {database.name} and its apps stay as they are. While it works, {where} needs {history.room}
                        of free disk{on === '' || on === server.id
                            ? ''
                            : ` and holds a copy of every ${history.engine} database on ${server.name}`}.
                    </p>
                    {#if quick.length > 0}
                        <div class="mt-2.5 flex flex-wrap gap-x-4 gap-y-1">
                            {#each quick as each (each.label)}
                                <button
                                    type="button"
                                    class="focus-ring min-h-7 cursor-pointer rounded-sm text-[12.5px] font-medium text-primary-strong underline-offset-4 hover:underline max-sm:min-h-11"
                                    onclick={() => ((picked = each.moment), (errors = {}))}
                                >
                                    {each.label}
                                </button>
                            {/each}
                        </div>
                    {/if}
                    <RestorePlaceSelect
                        id="history-on"
                        class="mt-4 max-w-80"
                        places={history.places}
                        bind:value={on}
                        error={errors.on}
                    />
                    <div class="mt-3">
                        <Button
                            type="submit"
                            size="sm"
                            class="max-sm:h-11"
                            disabled={busy || working || chosen === '' || (history.places.length > 0 && on === '')}
                        >
                            {working ? 'Starting…' : 'Make a database as it was'}
                        </Button>
                    </div>
                </form>
            {/if}
        {/if}

        {#if history.can_turn_off}
            {@render turnOff()}
        {/if}
    {/if}
</div>

{#snippet turnOff()}
    <div class="mt-4 border-t border-border pt-3.5">
        <Button variant="ghost" size="sm" class="-ml-3" disabled={working} onclick={() => (asking = 'off')}>
            Turn off
        </Button>
    </div>
{/snippet}

<Dialog.Root open={asking !== null} onOpenChange={(open) => !open && (asking = null)}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>
                {asking === 'off' ? 'Turn off going back in time?' : 'Turn on going back in time?'}
            </Dialog.Title>
            <Dialog.Description>
                {asking === 'off'
                    ? `Coresmith stops keeping changes to ${server.name}'s ${history.engine} databases and deletes these copies from your bucket. Your other backups carry on.`
                    : `It covers every ${history.engine} database on ${server.name}. Coresmith sends their changes to your bucket every minute and a full copy every night, and keeps 7 days of them. ${history.restarts ? `${history.engine} restarts once now, so apps can't reach it for a few seconds.` : 'Nothing restarts.'}`}
            </Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" type="button" onclick={() => (asking = null)}>Cancel</Button>
            <Button variant={asking === 'off' ? 'destructive' : 'default'} disabled={working} onclick={change}>
                {asking === 'off' ? 'Turn it off' : 'Turn it on'}
            </Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
