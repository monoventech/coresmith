<script module lang="ts">
    export const layout = { detail: true }
</script>

<script lang="ts">
    import AppHead from '@/components/AppHead.svelte'
    import BackLink from '@/components/BackLink.svelte'
    import CardFact from '@/components/CardFact.svelte'
    import CardFacts from '@/components/CardFacts.svelte'
    import FieldError from '@/components/FieldError.svelte'
    import PasswordInput from '@/components/PasswordInput.svelte'
    import SectionCard, { bandX } from '@/components/SectionCard.svelte'
    import ToggleRow from '@/components/ToggleRow.svelte'
    import TypeToConfirm from '@/components/TypeToConfirm.svelte'
    import { Badge } from '@/components/ui/badge'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import { NativeSelect } from '@/components/ui/native-select'
    import { Textarea } from '@/components/ui/textarea'
    import { follow } from '@/lib/live.svelte'
    import type { MemoryOption, ServicePage } from '@/lib/services'
    import { CHANGING, upFor } from '@/lib/services'
    import { cn } from '@/lib/utils'
    import { REFRESH_HEADERS } from '@/lib/visits'
    import { router } from '@inertiajs/svelte'
    import { KeyRound, OctagonAlert } from '@lucide/svelte'
    import { onMount, untrack } from 'svelte'

    type Line = { id: string; at: number | null; text: string; level: string }

    let {
        server,
        service,
        variables = null,
        memory,
        terminal,
        can
    }: {
        server: { id: string; key: string; name: string; href: string | null }
        service: ServicePage
        variables?: string | null
        memory: MemoryOption[]
        terminal: { asks_password: boolean; unavailable: string | null }
        can: { update: boolean; delete: boolean; logs: boolean; terminal: boolean }
    } = $props()

    const POLL_MS = 3000
    const LOG_MS = 5000
    const LINES = 12

    const ids = $derived([server.id, service.id] as [string, string])
    const status = $derived(service.state)
    const ready = $derived(!['installing', 'failed', 'removing'].includes(status.key))
    const up = $derived(['up', 'starting', 'trouble', 'unknown'].includes(status.key))
    const awaiting = $derived(status.key === 'sign_in' && service.agent !== null)

    let now = $state(Date.now())
    let working = $state(false)
    let deleting = $state(false)
    let typed = $state('')
    let opening = $state<'terminal' | 'sign-in' | null>(null)
    let password = $state('')
    let openErrors = $state<Record<string, string>>({})
    let lines = $state<Line[]>([])
    let logNote = $state<string | null>('Reading the log.')

    let command = $state(untrack(() => service.command))
    let folder = $state(untrack(() => service.folder ?? ''))
    let limit = $state(untrack(() => String(service.memory_mb)))
    let env = $state(untrack(() => variables ?? ''))
    let localNetwork = $state(untrack(() => service.local_network.allowed))
    let errors = $state<Record<string, string>>({})
    let saving = $state(false)

    const changed = $derived(
        command !== service.command ||
            folder !== (service.folder ?? '') ||
            limit !== String(service.memory_mb) ||
            env !== (variables ?? '') ||
            localNetwork !== service.local_network.allowed
    )
    const networkNote = $derived(
        service.local_network.holds === false
            ? `${server.name} can't block it, so this service can reach your local network.`
            : service.local_network.can_change
              ? 'While this is off, it reaches the internet but not your router or other machines on the same network.'
              : `Only someone who manages ${server.name} can change this.`
    )

    onMount(() => follow({ only: ['service'], paused: () => working || saving }))

    onMount(() => {
        const clock = setInterval(() => (now = Date.now()), 30_000)

        return () => clearInterval(clock)
    })

    $effect(() => {
        if (!CHANGING.includes(status.key)) {
            return
        }

        const timer = setInterval(() => router.reload({ only: ['service'] }), POLL_MS)

        return () => clearInterval(timer)
    })

    async function readLog() {
        try {
            const response = await fetch(`${route('servers.services.logs.lines', ids)}?window=24h`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...REFRESH_HEADERS }
            })

            if (!response.ok) {
                throw new Error(`The log answered ${response.status}`)
            }

            const body = (await response.json()) as { entries?: Line[]; error?: string | null; pending?: boolean }

            lines = (body.entries ?? []).slice(-LINES)
            logNote =
                body.error ??
                (body.pending
                    ? 'Reading the log.'
                    : lines.length === 0
                      ? 'It has printed nothing in the last 24 hours.'
                      : null)
        } catch {
            logNote = "Coresmith couldn't read the log. It tries again in a moment."
        }
    }

    $effect(() => {
        if (!ready || !can.logs || awaiting) {
            return
        }

        void readLog()

        const timer = setInterval(() => {
            if (document.visibilityState === 'visible') {
                void readLog()
            }
        }, LOG_MS)

        return () => clearInterval(timer)
    })

    function act(href: string) {
        working = true
        router.post(href, {}, { preserveScroll: true, onFinish: () => (working = false) })
    }

    const power = (action: 'start' | 'stop' | 'restart') => act(route('servers.services.power', [...ids, action]))

    function askTerminal(what: 'terminal' | 'sign-in') {
        password = ''
        openErrors = {}

        if (terminal.asks_password) {
            opening = what
        } else {
            openTerminal(what)
        }
    }

    function openTerminal(what: 'terminal' | 'sign-in') {
        working = true
        router.post(
            route('servers.services.terminal', ids),
            {
                sign_in: what === 'sign-in',
                password: terminal.asks_password ? password : null,
                cols: Math.max(40, Math.min(240, Math.floor((window.innerWidth - 120) / 8.4))),
                rows: Math.max(12, Math.min(80, Math.floor((window.innerHeight - 240) / 18)))
            },
            {
                onError: (failed: Record<string, string>) => ((openErrors = failed), (opening = what)),
                onFinish: () => (working = false)
            }
        )
    }

    function save(event: SubmitEvent) {
        event.preventDefault()
        router.put(
            route('servers.services.update', ids),
            { command, folder, memory_mb: Number(limit), variables: env, local_network: localNetwork },
            {
                preserveScroll: true,
                onStart: () => (saving = true),
                onSuccess: () => (errors = {}),
                onError: (failed: Record<string, string>) => (errors = failed),
                onFinish: () => (saving = false)
            }
        )
    }

    function destroy() {
        working = true
        router.delete(route('servers.services.destroy', ids), { onFinish: () => (working = false) })
    }

    function clock(at: number | null): string {
        return at === null ? '' : new Date(at).toLocaleTimeString('en-GB', { hour12: false })
    }
</script>

<AppHead title={service.name} />

<BackLink href={server.href ?? route('dashboard')} label={server.href ? server.name : 'Fleet'} />

<div class="mb-6 flex flex-wrap items-end justify-between gap-x-6 gap-y-4">
    <div class="min-w-0">
        <div class="flex flex-wrap items-center gap-3">
            <h1 class="type-h1 m-0 font-mono font-medium wrap-anywhere">{service.name}</h1>
            <Badge variant={status.tone} dot pulse={CHANGING.includes(status.key)} data-testid="service-state"
                >{status.label}</Badge
            >
        </div>
        <p class="type-body-sm mt-1.5 text-muted-foreground">
            {service.agent ? service.kind : 'Service'} · on <span class="font-mono text-[13px]">{server.name}</span>
        </p>
    </div>
    {#if ready && (can.update || can.terminal || can.logs)}
        <div class="flex flex-wrap gap-2 max-sm:w-full max-sm:*:flex-1" data-testid="service-actions">
            {#if can.update}
                {#if up}
                    <Button variant="outline" disabled={working} onclick={() => power('restart')}>Restart</Button>
                    <Button variant="outline" disabled={working} onclick={() => power('stop')}>Stop</Button>
                {:else if !awaiting}
                    <Button disabled={working} onclick={() => power('start')}>Start</Button>
                {/if}
            {/if}
            {#if can.terminal}
                <Button
                    variant="outline"
                    disabled={working || terminal.unavailable !== null}
                    title={terminal.unavailable ?? undefined}
                    onclick={() => askTerminal('terminal')}
                    data-testid="service-terminal">Terminal</Button
                >
            {/if}
        </div>
    {/if}
</div>

{#if status.key === 'installing'}
    <div
        class="tint-primary mb-4 flex items-center gap-3 rounded-xl border px-4.5 py-3"
        role="status"
        data-testid="service-installing"
    >
        <span class="status-dot-working size-2 shrink-0 rounded-full bg-primary" aria-hidden="true"></span>
        <span class="text-[13.5px]"
            ><span class="font-semibold">Setting up {service.name}.</span>
            {service.step} This page updates when it's done.</span
        >
    </div>
{:else if status.key === 'failed'}
    <div
        class="tint-destructive mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 max-sm:items-start max-sm:px-3.5"
        role="alert"
        data-testid="service-failed"
    >
        <OctagonAlert class="size-4.5 shrink-0 text-destructive max-sm:size-4" aria-hidden="true" />
        <span class="min-w-0 flex-1 text-[13.5px] max-sm:basis-[calc(100%-1.75rem)] max-sm:text-[12.5px]">
            <span class="font-semibold">Coresmith couldn't set up {service.name} on {server.name}.</span>
            {service.error ?? 'Check the server is online, then try again.'}
        </span>
        {#if can.update}
            <button
                type="button"
                class="focus-ring quick-action h-8! px-3! text-[12.5px]! disabled:cursor-not-allowed disabled:opacity-50 max-sm:ml-7 max-sm:h-11!"
                disabled={working}
                onclick={() => act(route('servers.services.retry', ids))}>Try again</button
            >
        {/if}
    </div>
{:else if service.error}
    <div
        class="tint-destructive mb-4 flex items-center gap-3 rounded-xl border px-4.5 py-3"
        role="alert"
        data-testid="service-error"
    >
        <OctagonAlert class="size-4.5 shrink-0 text-destructive" aria-hidden="true" />
        <span class="text-[13.5px]">{service.error}</span>
    </div>
{/if}

{#if status.key === 'down'}
    <div
        class="tint-destructive mb-4 flex items-center gap-3 rounded-xl border px-4.5 py-3 max-sm:items-start max-sm:px-3.5"
        role="alert"
        data-testid="service-down"
    >
        <OctagonAlert class="size-4.5 shrink-0 text-destructive max-sm:size-4" aria-hidden="true" />
        <span class="min-w-0 flex-1 text-[13.5px] max-sm:text-[12.5px]"
            ><span class="font-semibold">{service.name} isn't running.</span> It should be, and it's stopped on
            {server.name}. {can.update ? 'Start it again here.' : 'Someone who can change it has to start it.'}</span
        >
    </div>
{/if}

{#if status.key === 'trouble'}
    <div
        class="tint-destructive mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 max-sm:items-start max-sm:px-3.5"
        role="alert"
        data-testid="service-trouble"
    >
        <OctagonAlert class="size-4.5 shrink-0 text-destructive max-sm:size-4" aria-hidden="true" />
        <span class="min-w-0 flex-1 text-[13.5px] max-sm:basis-[calc(100%-1.75rem)] max-sm:text-[12.5px]"
            ><span class="font-semibold">{service.name} keeps stopping.</span> Coresmith starts it again each time. The
            log below shows what it said last{service.agent
                ? `, and it stops like this when ${service.agent.name} isn't signed in`
                : ''}.</span
        >
        {#if service.agent && can.terminal}
            <button
                type="button"
                class="focus-ring quick-action h-8! px-3! text-[12.5px]! disabled:cursor-not-allowed disabled:opacity-50 max-sm:ml-7 max-sm:h-11!"
                disabled={working || terminal.unavailable !== null}
                onclick={() => askTerminal('sign-in')}>Sign in to {service.agent.name}</button
            >
        {/if}
    </div>
{/if}

{#if awaiting && service.agent}
    <div class="option-selected mb-4 rounded-xl border px-5.5 py-5 max-sm:px-4" data-testid="service-sign-in">
        <div class="flex items-start gap-3">
            <KeyRound class="mt-0.5 size-4.5 shrink-0 text-primary-strong" aria-hidden="true" />
            <div class="min-w-0 flex-1">
                <h2 class="type-h3 m-0">Sign in to {service.agent.name}, then start it</h2>
                <p class="m-0 mt-1 max-w-[68ch] text-[13.5px] text-muted-foreground">
                    {service.agent.name} is installed. Sign in from a terminal here, as the service's own user. The sign-in
                    stays in its home folder on {server.name}.
                </p>
                <div class="mt-4 flex flex-wrap gap-2">
                    {#if can.terminal}
                        <Button
                            disabled={working || terminal.unavailable !== null}
                            onclick={() => askTerminal('sign-in')}>Sign in to {service.agent.name}</Button
                        >
                    {/if}
                    {#if can.update}
                        <Button variant="outline" disabled={working} onclick={() => power('start')}
                            >I've signed in, start it</Button
                        >
                    {/if}
                </div>
                {#if terminal.unavailable}
                    <p class="m-0 mt-3 text-[12.5px] text-muted-foreground">{terminal.unavailable}</p>
                {:else if !can.terminal}
                    <p class="m-0 mt-3 text-[12.5px] text-muted-foreground">
                        The person who added it, or an owner, can sign in.
                    </p>
                {/if}
            </div>
        </div>
    </div>
{/if}

<div class="flex flex-col gap-4">
    {#if ready}
        <SectionCard title="Now" testid="service-now">
            <CardFacts>
                <CardFact label="Memory" mono
                    >{service.memory === null
                        ? `Up to ${service.memory_limit}`
                        : `${service.memory} of ${service.memory_limit}`}</CardFact
                >
                <CardFact label="Up for">{upFor(service.since, now) ?? 'Not running'}</CardFact>
                <CardFact label="Restarted by itself today"
                    >{service.restarts_today === 0
                        ? 'No'
                        : `${service.restarts_today} ${service.restarts_today === 1 ? 'time' : 'times'}`}</CardFact
                >
                <CardFact label="Home folder" mono wide>{service.home}</CardFact>
                {#if service.runtimes.length > 0}
                    <CardFact label="Ready to use" wide>{service.runtimes.join(', ')}</CardFact>
                {/if}
            </CardFacts>
        </SectionCard>
    {/if}

    {#if can.logs && ready && !awaiting}
        {#snippet openLogs()}
            <Button href={route('servers.services.logs', [server.key, service.slug])} variant="outline" size="sm"
                >Open logs</Button
            >
        {/snippet}
        <SectionCard title="Log" actions={openLogs} testid="service-log-card">
            <div class={cn('border-t border-border py-4', bandX)}>
                <div
                    class="terminal min-h-49 px-3.5 py-2.5 text-[11.5px] leading-[1.7]"
                    role="log"
                    aria-live="polite"
                    data-testid="service-log"
                >
                    {#if lines.length === 0}
                        <div class="opacity-60">{logNote}</div>
                    {:else}
                        {#each lines as line (line.id)}
                            <div
                                class={cn(
                                    'line-clamp-3 wrap-anywhere',
                                    line.level === 'error' && 'log-error',
                                    line.level === 'warning' && 'log-warning'
                                )}
                            >
                                <span class="log-time">{clock(line.at)}</span>
                                {line.text}
                            </div>
                        {/each}
                    {/if}
                </div>
            </div>
        </SectionCard>
    {/if}

    {#if can.update && ready}
        <SectionCard
            title="Settings"
            description={up || status.key === 'down'
                ? 'Saving restarts it with the new settings.'
                : 'They apply the next time it starts.'}
            testid="service-settings"
        >
            <form class="flex flex-col border-t border-border" onsubmit={save}>
                <div class={cn('grid grid-cols-2 gap-5 py-5 max-[900px]:grid-cols-1', bandX)}>
                    <div class="col-span-full">
                        <Label for="command" class="mb-1.5">Command</Label>
                        <Textarea
                            id="command"
                            bind:value={command}
                            rows={3}
                            required
                            spellcheck={false}
                            class="font-mono text-[13px]"
                            aria-invalid={errors.command ? true : undefined}
                            aria-describedby="command-hint"
                        />
                        <p id="command-hint" class="m-0 mt-1.5 text-[12.5px] text-muted-foreground">
                            Runs in bash and has to stay in the foreground.
                        </p>
                        <FieldError message={errors.command} />
                    </div>
                    <div>
                        <Label for="folder" class="mb-1.5">Folder</Label>
                        <Input
                            id="folder"
                            bind:value={folder}
                            autocomplete="off"
                            spellcheck={false}
                            class="font-mono text-[13px]"
                            aria-invalid={errors.folder ? true : undefined}
                            aria-describedby="folder-hint"
                        />
                        <p id="folder-hint" class="m-0 mt-1.5 text-[12.5px] text-muted-foreground">
                            Where it starts, inside its home folder.
                        </p>
                        <FieldError message={errors.folder} />
                    </div>
                    <div>
                        <Label for="memory" class="mb-1.5">Memory limit</Label>
                        <NativeSelect
                            id="memory"
                            bind:value={limit}
                            options={memory}
                            aria-invalid={errors.memory_mb ? true : undefined}
                        />
                        <FieldError message={errors.memory_mb} />
                    </div>
                    <div class="col-span-full">
                        <Label for="variables" class="mb-1.5">Variables</Label>
                        <Textarea
                            id="variables"
                            bind:value={env}
                            rows={4}
                            spellcheck={false}
                            class="font-mono text-[13px]"
                            placeholder="API_KEY=…"
                            aria-invalid={errors.variables ? true : undefined}
                            aria-describedby="variables-hint"
                        />
                        <p id="variables-hint" class="m-0 mt-1.5 text-[12.5px] text-muted-foreground">
                            One KEY=value on each line. They're stored encrypted.
                        </p>
                        <FieldError message={errors.variables} />
                    </div>
                </div>
                <ToggleRow
                    label="Let it reach the local network"
                    description={networkNote}
                    checked={localNetwork}
                    disabled={!service.local_network.can_change || service.local_network.holds === false}
                    onchange={(on) => (localNetwork = on)}
                    class={bandX}
                    testid="service-local-network"
                />
                <div class={cn('border-t border-border py-4', bandX)}>
                    <Button type="submit" size="sm" class="max-sm:min-h-11 max-sm:w-full" disabled={!changed || saving}
                        >Save</Button
                    >
                </div>
            </form>
        </SectionCard>
    {/if}

    {#if can.delete && status.key !== 'installing' && status.key !== 'removing'}
        <SectionCard
            title="Danger zone"
            description="Stops it and deletes its user and everything in its home folder on {server.name}. Push or copy anything you want to keep first."
            danger
            testid="service-danger"
        >
            <div class={cn('border-t border-border py-4', bandX)}>
                <Button
                    variant="outline"
                    size="sm"
                    class="text-destructive-strong max-sm:min-h-11 max-sm:w-full"
                    onclick={() => ((typed = ''), (deleting = true))}>Delete this service</Button
                >
            </div>
        </SectionCard>
    {/if}
</div>

<Dialog.Root bind:open={deleting}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Delete {service.name}?</Dialog.Title>
            <Dialog.Description
                >Coresmith stops it and deletes <span class="font-mono">{service.home}</span> with everything in it. There
                is no copy to bring back.</Dialog.Description
            >
        </Dialog.Header>
        <div>
            <TypeToConfirm
                id="confirm-service"
                expected={service.name}
                label="Type {service.name} to confirm"
                bind:value={typed}
            />
        </div>
        <Dialog.Footer>
            <Button variant="ghost" onclick={() => (deleting = false)}>Keep it</Button>
            <Button variant="destructive" disabled={working || typed !== service.name} onclick={destroy}
                >Delete service</Button
            >
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root open={opening !== null} onOpenChange={(open) => !open && (opening = null)}>
    <Dialog.Content>
        <form
            onsubmit={(event) => {
                event.preventDefault()
                openTerminal(opening ?? 'terminal')
            }}
        >
            <Dialog.Header>
                <Dialog.Title
                    >{opening === 'sign-in' && service.agent
                        ? `Sign in to ${service.agent.name}`
                        : `Open a terminal as ${service.name}`}</Dialog.Title
                >
                <Dialog.Description>Confirm it's you with your Coresmith password.</Dialog.Description>
            </Dialog.Header>
            <div class="mt-4">
                {#if terminal.asks_password}
                    <Label for="terminal-password" class="mb-1.5">Password</Label>
                    <PasswordInput
                        id="terminal-password"
                        value={password}
                        oninput={(event: Event) => (password = (event.currentTarget as HTMLInputElement).value)}
                        autocomplete="current-password"
                        aria-invalid={openErrors.password ? true : undefined}
                    />
                    <FieldError message={openErrors.password} />
                {/if}
                <FieldError message={openErrors.mode} />
            </div>
            <Dialog.Footer>
                <Button variant="ghost" type="button" onclick={() => (opening = null)}>Cancel</Button>
                <Button type="submit" disabled={working || (terminal.asks_password && password === '')}
                    >Open terminal</Button
                >
            </Dialog.Footer>
        </form>
    </Dialog.Content>
</Dialog.Root>
