<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import FieldError from '@/components/FieldError.svelte'
    import { Button } from '@/components/ui/button'
    import * as Command from '@/components/ui/command'
    import * as Dialog from '@/components/ui/dialog'
    import { Switch } from '@/components/ui/switch'
    import { router } from '@inertiajs/svelte'
    import { untrack } from 'svelte'

    type Found = {
        id: string
        name: string
        server: string | null
        uses: string | null
        runs: boolean
        reason: string | null
    }

    let {
        open = $bindable(false),
        href,
        database,
        empty
    }: { open?: boolean; href: string; database: string; empty: boolean } = $props()

    const uid = $props.id()
    const WAIT = 200

    let query = $state('')
    let apps = $state<Found[]>([])
    let total = $state(0)
    let status = $state<'loading' | 'ready' | 'failed'>('loading')
    let picked = $state<Found | null>(null)
    let restart = $state(true)
    let working = $state(false)
    let error = $state<string | undefined>(undefined)
    let timer: ReturnType<typeof setTimeout> | undefined
    let asked = 0

    const restarts = $derived(picked !== null && picked.reason === null && picked.runs && restart)

    async function load(value: string) {
        const ticket = ++asked
        const url = new URL(href, window.location.origin)

        status = 'loading'

        if (value.trim() !== '') {
            url.searchParams.set('q', value.trim())
        }

        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })

            if (!response.ok) {
                throw new Error(String(response.status))
            }

            const body = (await response.json()) as { apps: Found[]; total: number }

            if (ticket === asked) {
                apps = body.apps
                total = body.total
                status = 'ready'
            }
        } catch {
            if (ticket === asked) {
                status = 'failed'
            }
        }
    }

    $effect(() => {
        if (!open) {
            return
        }

        untrack(() => {
            query = ''
            picked = null
            error = undefined
            restart = !empty
            void load('')
        })

        return () => clearTimeout(timer)
    })

    function typed() {
        clearTimeout(timer)
        timer = setTimeout(() => void load(query), WAIT)
    }

    function pick(app: Found) {
        picked = app
        error = undefined
    }

    function connect(event: SubmitEvent) {
        event.preventDefault()

        if (picked === null || picked.reason !== null) {
            return
        }

        router.post(
            href,
            { app: picked.id, restart: restarts },
            {
                preserveScroll: true,
                onStart: () => ((working = true), (error = undefined)),
                onError: (errors) => (error = errors.app ?? Object.values(errors)[0]),
                onSuccess: () => (open = false),
                onFinish: () => (working = false)
            }
        )
    }
</script>

<Dialog.Root bind:open>
    <Dialog.Content data-testid="connect-app-dialog">
        <form class="flex flex-col gap-4" onsubmit={connect}>
            <Dialog.Header>
                <Dialog.Title>Connect an app to {database}</Dialog.Title>
                <Dialog.Description
                    >Coresmith puts {database}'s address and password in the app's variables, and updates them when they
                    change.</Dialog.Description
                >
            </Dialog.Header>
            <Command.Root shouldFilter={false} class="rounded-lg border border-border">
                <Command.Input
                    bind:value={query}
                    oninput={typed}
                    placeholder="Find an app"
                    aria-label="Find an app"
                    aria-controls="{uid}-list"
                />
                <Command.List
                    id="{uid}-list"
                    tabindex={0}
                    class="focus-ring max-h-56 rounded-md"
                    data-testid="connectable-apps"
                >
                    {#if status === 'failed'}
                        <p class="m-0 px-2 py-3 text-[12.5px] text-muted-foreground" role="status">
                            Couldn't load your apps.
                        </p>
                        <Command.Item value="retry" onSelect={() => void load(query)}>Try again</Command.Item>
                    {:else if apps.length === 0}
                        <p class="m-0 px-2 py-3 text-[12.5px] text-muted-foreground" role="status">
                            {status === 'loading'
                                ? 'Looking…'
                                : query.trim() === ''
                                  ? 'No other app to connect.'
                                  : 'No app matches.'}
                        </p>
                    {/if}
                    {#each status === 'failed' ? [] : apps as app (app.id)}
                        <Command.Item
                            value={app.id}
                            data-checked={app.id === picked?.id}
                            class="max-sm:min-h-11"
                            onSelect={() => pick(app)}
                        >
                            <span class="flex min-w-0 flex-1 flex-col sm:flex-row sm:items-center sm:gap-3">
                                <span class="min-w-0 truncate font-mono text-[12.5px] sm:flex-1">{app.name}</span>
                                <span
                                    class="min-w-0 truncate text-[11.5px] text-muted-foreground empty:hidden sm:max-w-1/2"
                                    >{[app.server, app.uses ? `uses ${app.uses}` : null]
                                        .filter(Boolean)
                                        .join(' · ')}</span
                                >
                            </span>
                        </Command.Item>
                    {/each}
                </Command.List>
                {#if status !== 'failed' && total > apps.length}
                    <p class="m-0 border-t border-border px-3 py-2 text-[12px] text-muted-foreground">
                        Showing {apps.length} of {total}. Type to narrow it down.
                    </p>
                {/if}
            </Command.Root>
            <div class="flex flex-col gap-3 text-[13px]" aria-live="polite" data-testid="connect-note">
                {#if picked?.reason}
                    <p class="tint-warning m-0 rounded-lg border px-3.5 py-2.5 text-[12.5px]">{picked.reason}</p>
                {:else if picked}
                    {#if picked.uses}
                        <p class="m-0">
                            {picked.name} uses {picked.uses} now. It switches to {database}, and {picked.uses} keeps its data.
                        </p>
                    {/if}
                    {#if picked.runs}
                        <div class="flex items-start justify-between gap-4">
                            <div class="min-w-0">
                                <span id="{uid}-restart" class="font-medium">Restart {picked.name} now</span>
                                <p id="{uid}-restart-note" class="m-0 mt-0.5 text-[12.5px] text-muted-foreground">
                                    {#if empty}
                                        {database} has no tables yet. Leave this off and deploy {picked.name}, so its
                                        migrations make them.
                                    {:else}
                                        It takes a few seconds. If {picked.name} doesn't start with {database}, it goes
                                        back to its older settings.
                                    {/if}
                                </p>
                            </div>
                            <Switch
                                bind:checked={restart}
                                aria-labelledby="{uid}-restart"
                                aria-describedby="{uid}-restart-note"
                            />
                        </div>
                    {:else}
                        <p class="m-0">{picked.name} uses {database} from its next deploy.</p>
                    {/if}
                {/if}
            </div>
            <FieldError message={error} />
            <Dialog.Footer>
                <Button variant="ghost" type="button" onclick={() => (open = false)}>Cancel</Button>
                <Button type="submit" disabled={working || picked === null || picked.reason !== null}
                    >{restarts ? 'Connect and restart' : 'Connect'}</Button
                >
            </Dialog.Footer>
        </form>
    </Dialog.Content>
</Dialog.Root>
