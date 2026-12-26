<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import FieldError from '@/components/FieldError.svelte'
    import { Button } from '@/components/ui/button'
    import * as Command from '@/components/ui/command'
    import * as Dialog from '@/components/ui/dialog'
    import { Switch } from '@/components/ui/switch'
    import { hasNoTables } from '@/lib/databases'
    import { router } from '@inertiajs/svelte'
    import { untrack } from 'svelte'

    type Found = {
        id: string
        name: string
        server: string | null
        uses: { kind: 'database' | 'hidden' | 'sqlite' | 'elsewhere'; name: string | null } | null
        when: 'restart' | 'start' | 'deploy' | 'away' | 'later'
        reason: string | null
    }

    let {
        open = $bindable(false),
        href,
        database,
        password,
        tablesHref
    }: { open?: boolean; href: string; database: string; password: boolean; tablesHref: string | null } = $props()

    const uid = $props.id()
    const WAIT = 200

    let query = $state('')
    let apps = $state<Found[]>([])
    let total = $state(0)
    let status = $state<'loading' | 'ready' | 'failed'>('loading')
    let picked = $state<Found | null>(null)
    let chosen = $state<boolean | null>(null)
    let checking = $state(true)
    let blank = $state(false)
    let working = $state(false)
    let error = $state<string | undefined>(undefined)
    let timer: ReturnType<typeof setTimeout> | undefined
    let asked = 0

    const restart = $derived(chosen ?? !blank)
    const waits = $derived(checking && chosen === null && picked?.reason === null && picked.when === 'restart')
    const restarts = $derived(picked?.reason === null && picked.when === 'restart' && restart)
    const wanted = $derived(query.trim().toLowerCase())
    const shown = $derived(apps.filter((app) => app.name.toLowerCase().includes(wanted)))

    function uses(app: Found): string | null {
        switch (app.uses?.kind) {
            case 'database':
            case 'elsewhere':
                return `uses ${app.uses.name}`
            case 'hidden':
                return 'uses another database'
            case 'sqlite':
                return 'uses SQLite'
            default:
                return null
        }
    }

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

    async function check() {
        checking = true
        blank = tablesHref !== null && (await hasNoTables(tablesHref)) === true
        checking = false
    }

    $effect(() => {
        if (!open) {
            return
        }

        untrack(() => {
            query = ''
            apps = []
            total = 0
            picked = null
            error = undefined
            chosen = null
            void load('')
            void check()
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
                <Dialog.Description>
                    Coresmith puts {database}'s address{password ? ' and password' : ''} in the app's variables, and updates
                    them when they change.
                </Dialog.Description>
            </Dialog.Header>
            <Command.Root shouldFilter={false} class="rounded-lg border border-border">
                <Command.Input bind:value={query} oninput={typed} placeholder="Find an app" aria-label="Find an app" />
                <Command.List tabindex={0} class="focus-ring max-h-56 rounded-md" data-testid="connectable-apps">
                    {#if status === 'failed'}
                        <p class="m-0 px-2 py-3 text-[12.5px] text-muted-foreground" role="status">
                            Couldn't load your apps.
                        </p>
                        <Command.Item value="retry" onSelect={() => void load(query)}>Try again</Command.Item>
                    {:else if shown.length === 0}
                        <p class="m-0 px-2 py-3 text-[12.5px] text-muted-foreground" role="status">
                            {status === 'loading'
                                ? 'Looking…'
                                : query.trim() === ''
                                  ? 'No other app to connect.'
                                  : 'No app matches.'}
                        </p>
                    {/if}
                    {#each status === 'failed' ? [] : shown as app (app.id)}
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
                                >
                                    {[app.server, uses(app)].filter(Boolean).join(' · ')}
                                </span>
                            </span>
                        </Command.Item>
                    {/each}
                </Command.List>
                {#if status === 'ready' && total > shown.length}
                    <p class="m-0 border-t border-border px-3 py-2 text-[12px] text-muted-foreground">
                        Showing {shown.length} of {total}. Type to narrow it down.
                    </p>
                {/if}
            </Command.Root>
            <div class="flex flex-col gap-3 text-[13px]" aria-live="polite" data-testid="connect-note">
                {#if picked?.reason}
                    <p class="tint-warning m-0 rounded-lg border px-3.5 py-2.5 text-[12.5px]">{picked.reason}</p>
                {:else if picked}
                    {#if picked.uses}
                        <p class="m-0">
                            {#if picked.uses.kind === 'database'}
                                {picked.name} uses {picked.uses.name} now. It switches to {database}, and {picked.uses
                                    .name} keeps its data.
                            {:else if picked.uses.kind === 'hidden'}
                                {picked.name} uses another database now. It switches to {database}, and the other one
                                keeps its data.
                            {:else if picked.uses.kind === 'sqlite'}
                                {picked.name} keeps its data in SQLite now. It switches to {database}, and that data
                                doesn't come along.
                            {:else}
                                {picked.name} uses a database at {picked.uses.name} now. Coresmith changes its variables to
                                {database}, and the data there doesn't come along.
                            {/if}
                        </p>
                    {/if}
                    {#if picked.when === 'restart'}
                        <div class="flex items-start justify-between gap-4">
                            <div class="min-w-0">
                                <span id="{uid}-restart" class="font-medium">Restart {picked.name} now</span>
                                <p id="{uid}-restart-note" class="m-0 mt-0.5 text-[12.5px] text-muted-foreground">
                                    {#if waits}
                                        Checking whether {database} has tables…
                                    {:else if blank}
                                        {database} has no tables yet. Leave this off and deploy {picked.name}, so its
                                        migrations make them.
                                    {:else}
                                        It takes a few seconds. If {picked.name} doesn't start with {database}, it goes
                                        back to its older settings.
                                    {/if}
                                </p>
                            </div>
                            <Switch
                                bind:checked={() => restart, (on) => (chosen = on)}
                                disabled={waits}
                                aria-labelledby="{uid}-restart"
                                aria-describedby="{uid}-restart-note"
                            />
                        </div>
                    {:else if picked.when === 'deploy'}
                        <p class="m-0">{picked.name} uses {database} from its next deploy.</p>
                    {:else if picked.when === 'start'}
                        <p class="m-0">{picked.name} isn't running. It uses {database} when it starts.</p>
                    {:else if picked.when === 'away'}
                        <p class="m-0">
                            {picked.name}'s server isn't answering, so {picked.name} keeps its older settings until it restarts
                            or deploys.
                        </p>
                    {:else}
                        <p class="m-0">
                            {picked.name} keeps its older settings until someone who can change it restarts or deploys it.
                        </p>
                    {/if}
                {/if}
            </div>
            <FieldError message={error} />
            <Dialog.Footer>
                <Button variant="ghost" type="button" onclick={() => (open = false)}>Cancel</Button>
                <Button type="submit" disabled={working || waits || picked === null || picked.reason !== null}>
                    {restarts ? 'Connect and restart' : 'Connect'}
                </Button>
            </Dialog.Footer>
        </form>
    </Dialog.Content>
</Dialog.Root>
