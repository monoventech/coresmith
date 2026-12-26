<script lang="ts">
    import AppHead from '@/components/AppHead.svelte'
    import EmptyState from '@/components/EmptyState.svelte'
    import ActivityRow from '@/components/fleet/ActivityRow.svelte'
    import DayBars from '@/components/fleet/DayBars.svelte'
    import FleetHeader from '@/components/fleet/FleetHeader.svelte'
    import MetricBar from '@/components/fleet/MetricBar.svelte'
    import MetricTrend from '@/components/fleet/MetricTrend.svelte'
    import PhoneProjects from '@/components/fleet/PhoneProjects.svelte'
    import UptimeStrip from '@/components/fleet/UptimeStrip.svelte'
    import AppTags from '@/components/projects/AppTags.svelte'
    import PhaseSegments from '@/components/shell/PhaseSegments.svelte'
    import StateDot from '@/components/StateDot.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import type { CheckInRow } from '@/lib/check-ins'
    import type { ActivityItem, ServerCard } from '@/lib/fleet'
    import { toneText } from '@/lib/fleet'
    import { follow } from '@/lib/live.svelte'
    import type { ExplorerProps } from '@/lib/panel'
    import { statusDot } from '@/lib/panel'
    import { cn } from '@/lib/utils'
    import { Link, page, router } from '@inertiajs/svelte'
    import { onMount } from 'svelte'

    type Tile = {
        id: string
        label: string
        value: string
        sub: string
        tone: 'default' | 'warning'
        href: string
        bars?: number[]
        strip?: (number | null)[]
    }

    let {
        counts,
        live = null,
        tiles = [],
        servers = [],
        shared = [],
        check_ins = { rows: [], more: 0 },
        narrowed = false,
        activity = [],
        can
    }: {
        hasTeam: boolean
        counts: { servers: number; applications: number }
        live: { application: string; server: string; phase: string; states: string[]; href: string } | null
        tiles: Tile[]
        servers: ServerCard[]
        shared: { id: string; name: string; server: string | null; href: string }[]
        check_ins?: { rows: CheckInRow[]; more: number }
        narrowed: boolean
        activity: ActivityItem[]
        can: { createServer: boolean; createApplication: boolean }
    } = $props()

    const ATTENTION = ['destructive', 'warning']
    const ATTENTION_SHOWN = 3

    const explorer = $derived(page.props.explorer as ExplorerProps | null)
    const listed = $derived(explorer !== null && (explorer.projects.length > 0 || explorer.unfiled.length > 0))

    let deployFrom = $state<ServerCard | null>(null)
    let deploying = $state<string | null>(null)

    onMount(() =>
        follow({
            only: ['counts', 'live', 'tiles', 'servers', 'shared', 'check_ins', 'activity', 'panel'],
            paused: () => deploying !== null
        })
    )

    function quickDeploy(event: MouseEvent, server: ServerCard) {
        event.stopPropagation()

        if (server.applications.length === 1) {
            deploy(server.applications[0].deploy_href)

            return
        }

        deployFrom = server
    }

    function deploy(href: string) {
        deploying = href
        router.post(href, { from: 'fleet' }, { onFinish: () => ((deploying = null), (deployFrom = null)) })
    }
</script>

<AppHead title="Fleet" />

{#snippet checkIns()}
    {#if check_ins.rows.length > 0}
        {const settings = $derived(`${route('settings.notifications')}#check-ins`)}
        <section
            class="mb-4 rounded-xl border border-border bg-card px-5.5 py-5 max-sm:px-4"
            aria-labelledby="fleet-check-ins"
            data-testid="fleet-check-ins"
        >
            <h3 id="fleet-check-ins" class="type-label mb-2 text-muted-foreground">Check-ins</h3>
            <ul class="m-0 flex list-none flex-col p-0">
                {#each check_ins.rows as row (row.id)}
                    <li
                        class="flex min-h-11 flex-wrap items-center gap-x-3 border-t border-border text-[13.5px] first:border-t-0"
                    >
                        <StateDot tone={row.state.tone} state={row.state.key} size="sm" />
                        <span class="min-w-0 truncate font-mono font-medium">{row.name}</span>
                        <span class={cn('text-[12.5px]', toneText(row.state.tone))}>{row.state.label}</span>
                        {#if row.last}
                            <span class="ml-auto text-[12.5px] text-muted-foreground max-sm:hidden">
                                last call {row.last}
                            </span>
                        {/if}
                    </li>
                {/each}
            </ul>
            <Link
                href={settings}
                class="focus-ring mt-2 inline-block rounded-sm text-[12.5px] font-medium text-primary-strong max-sm:py-3.5"
            >
                {check_ins.more > 0 ? `See ${check_ins.more} more` : 'Manage check-in links'}
            </Link>
        </section>
    {/if}
{/snippet}

<div data-screen="fleet">
    <FleetHeader {counts}>
        {#snippet action()}
            {#if servers.length > 0 && (can.createApplication || can.createServer)}
                <div class="flex flex-wrap gap-2 max-sm:w-full" data-testid="fleet-actions">
                    {#if can.createApplication}
                        <Button href={route('applications.new')} class="max-sm:w-full">Add an app</Button>
                    {/if}
                    {#if can.createServer}
                        <Button
                            href={route('servers.create')}
                            variant={can.createApplication ? 'outline' : 'default'}
                            class="max-sm:hidden"
                        >
                            Provision a server
                        </Button>
                    {/if}
                </div>
            {/if}
        {/snippet}
    </FleetHeader>

    {#if servers.length === 0 && shared.length === 0 && narrowed}
        <EmptyState
            class="mb-4"
            title="Nothing is shared with you yet."
            description="Ask an owner or admin of your team to share a server or app with you."
        />
        {@render checkIns()}
    {:else if servers.length === 0 && shared.length === 0}
        <EmptyState
            class="mb-4"
            title="No servers yet."
            description="Coresmith deploys to machines you connect. Provision your first one and it is hardened before anything runs on it."
        >
            {#snippet action()}
                {#if can.createServer}
                    <Button href={route('servers.create')}>Provision a server</Button>
                {:else}
                    <p class="text-[13px] text-muted-foreground">Ask an owner or admin of your team to connect one.</p>
                {/if}
            {/snippet}
        </EmptyState>
        {@render checkIns()}
    {:else}
        {#if live}
            {#key live.href}
                <Link
                    href={live.href}
                    class="focus-ring tint-primary mb-7 flex w-full items-center gap-3 rounded-xl border px-4.5 py-3.5 text-left text-foreground no-underline max-sm:mb-4 max-sm:min-h-12 max-sm:gap-2.5 max-sm:px-3.5 max-sm:py-3"
                    data-testid="live-deploy"
                >
                    <span class="status-dot-working size-2 shrink-0 rounded-full bg-primary" aria-hidden="true"></span>
                    <span class="text-[14px] font-medium max-sm:flex-1 max-sm:text-[13.5px]">
                        {live.application} is deploying <span class="max-sm:hidden">to {live.server}</span>
                    </span>
                    <PhaseSegments states={live.states} class="w-33 shrink-0 max-sm:hidden" />
                    <span class="text-[13px] text-muted-foreground max-sm:hidden">{live.phase}</span>
                    <span class="ml-auto shrink-0 text-[13px] font-medium text-primary-strong max-sm:text-[12.5px]">
                        Watch <span class="max-sm:hidden">live</span>
                    </span>
                </Link>
            {/key}
        {/if}

        {#if explorer && listed}
            <PhoneProjects {explorer} />
        {/if}

        <div class="mb-7 grid grid-cols-4 gap-3 max-[1080px]:grid-cols-2 max-[620px]:grid-cols-1 max-sm:hidden">
            {#each tiles as tile (`${tile.id}:${tile.href}`)}
                <Link
                    href={tile.href}
                    data-testid="tile-{tile.id}"
                    class="focus-ring hover-card block rounded-xl border border-border bg-card px-4.5 py-4 text-left text-foreground no-underline"
                >
                    <div class="type-caption text-muted-foreground">{tile.label}</div>
                    <div class="mt-1 flex items-end justify-between gap-2">
                        <div
                            class={cn(
                                'font-mono text-[26px] font-medium',
                                tile.tone === 'warning' ? 'text-warning-strong' : 'text-foreground'
                            )}
                        >
                            {tile.value}
                        </div>
                        {#if tile.bars}
                            <DayBars values={tile.bars} />
                        {/if}
                    </div>
                    <div class="mt-0.5 text-[11.5px] text-muted-foreground">{tile.sub}</div>
                    {#if tile.strip}
                        <UptimeStrip days={tile.strip} />
                    {/if}
                </Link>
            {/each}
        </div>

        {#if listed}
            <h2 class="mb-2 text-[11.5px] font-semibold tracking-[0.04em] text-muted-foreground sm:hidden">Servers</h2>
        {/if}
        <div class="mb-7 grid grid-cols-2 gap-4 max-[900px]:grid-cols-1 max-sm:gap-2.5">
            {#each servers as server (server.id)}
                {const attention = $derived(
                    server.applications.filter((application) => ATTENTION.includes(application.state.tone))
                )}
                <article
                    class="hover-card group relative rounded-xl border border-border bg-card px-5.5 py-5 text-foreground has-[.card-link:focus-visible]:shadow-[0_0_0_2px_var(--background),0_0_0_4px_var(--ring)] max-sm:p-4"
                    data-testid="server-card"
                >
                    <div class="mb-1 flex items-center gap-2.5 max-sm:mb-0 max-sm:gap-2.25">
                        <StateDot tone={server.state.tone} state={server.state.key} class="max-sm:size-1.75" />
                        <Link
                            href={server.href}
                            class="card-link min-w-0 font-mono text-[15px] font-medium wrap-anywhere text-foreground no-underline outline-none after:absolute after:inset-0 after:rounded-xl after:content-[''] max-sm:text-[14px]"
                        >
                            {server.name}
                        </Link>
                        <span
                            class={cn(
                                'ml-auto text-[12px] font-medium whitespace-nowrap max-sm:text-[11.5px]',
                                toneText(server.state.tone)
                            )}
                            data-testid="server-state"
                        >
                            {server.state.label}
                        </span>
                    </div>
                    {#if server.tags.length > 0}
                        <AppTags tags={server.tags} class="mb-1.5 max-sm:mt-1" />
                    {/if}
                    <div class="mb-4 text-[12.5px] text-muted-foreground max-sm:hidden">
                        {server.meta || 'Waiting for its first connection'}
                    </div>
                    <div class="mt-0.75 mb-3 text-[12px] text-muted-foreground sm:hidden">
                        {server.compact_meta || 'Waiting for its first connection'}
                    </div>
                    <div class="flex gap-2.5 font-mono text-[11px] text-muted-foreground sm:hidden">
                        {#if server.cpu !== null}<span>CPU {server.cpu}%</span>{/if}
                        {#if server.memory !== null}<span>MEM {server.memory}%</span>{/if}
                        {#if server.disk !== null}<span>DISK {server.disk}%</span>{/if}
                    </div>
                    <div class="grid grid-cols-3 gap-3.5 max-sm:hidden">
                        <MetricTrend label="CPU" value={server.cpu} trend={server.cpu_trend} />
                        <MetricTrend label="Memory" value={server.memory} trend={server.memory_trend} />
                        <MetricBar label="Disk" value={server.disk} warnAt={80} tall />
                    </div>
                    {#if attention.length > 0}
                        <div
                            class="relative z-10 mt-3.5 flex flex-wrap items-center gap-1.5 max-sm:hidden"
                            data-testid="server-attention"
                        >
                            {#each attention.slice(0, ATTENTION_SHOWN) as application (application.id)}
                                <Link
                                    href={application.href}
                                    class="focus-ring flex h-6.5 max-w-full min-w-0 items-center gap-1.5 rounded-md border border-border bg-background px-2 text-foreground no-underline hover:bg-muted"
                                >
                                    <span
                                        class={cn('size-1.75 shrink-0 rounded-full', statusDot(application.state.tone))}
                                        aria-hidden="true"
                                    ></span>
                                    <span class="min-w-0 truncate font-mono text-[12px]">{application.name}</span>
                                    <span class={cn('shrink-0 text-[11.5px]', toneText(application.state.tone))}>
                                        {application.state.label}
                                    </span>
                                </Link>
                            {/each}
                            {#if attention.length > ATTENTION_SHOWN}
                                <Link
                                    href={server.href}
                                    class="focus-ring rounded-sm px-1 text-[12px] text-muted-foreground no-underline hover:text-foreground"
                                >
                                    and {attention.length - ATTENTION_SHOWN} more
                                </Link>
                            {/if}
                        </div>
                    {/if}
                    <div class="relative z-10 mt-4 flex gap-2 border-t border-border pt-3 max-sm:hidden">
                        {#if server.watch_href}
                            <Link href={server.watch_href} class="focus-ring quick-action">Watch deploy</Link>
                        {:else if ['pending', 'provisioning', 'failed', 'creating', 'creation_failed'].includes(server.state.key)}
                            <Link href={server.href} class="focus-ring quick-action">Continue setup</Link>
                        {:else if server.applications.length === 0}
                            <Link
                                href={route('servers.applications.create', server.key)}
                                class="focus-ring quick-action"
                            >
                                Add an app
                            </Link>
                        {:else}
                            <button
                                type="button"
                                class="focus-ring quick-action"
                                onclick={(event) => quickDeploy(event, server)}
                            >
                                Deploy
                            </button>
                        {/if}
                        <Link href={server.logs_href} class="focus-ring quick-action">Logs</Link>
                        {#if server.cost}
                            <span
                                class="ml-auto self-center font-mono text-[12px] text-muted-foreground"
                                title="{server.provider} list price before tax"
                            >
                                {server.cost}
                            </span>
                        {/if}
                    </div>
                </article>
            {/each}
        </div>

        {#if shared.length > 0}
            <section
                class="mb-4 rounded-xl border border-border bg-card px-5.5 py-5"
                aria-labelledby="shared-apps"
                data-testid="shared-apps"
            >
                <h3 id="shared-apps" class="type-label mb-2 text-muted-foreground">Apps shared with you</h3>
                <ul class="m-0 flex list-none flex-col p-0">
                    {#each shared as app (app.id)}
                        <li
                            class="flex min-h-11 items-center gap-3 border-t border-border text-[13.5px] first:border-t-0"
                        >
                            <Link href={app.href} class="focus-ring rounded-sm font-mono font-medium text-foreground">
                                {app.name}
                            </Link>
                            {#if app.server}
                                <span class="text-[12.5px] text-muted-foreground">on {app.server}</span>
                            {/if}
                        </li>
                    {/each}
                </ul>
            </section>
        {/if}

        {@render checkIns()}

        <section
            class="rounded-xl border border-border bg-card px-5.5 py-5 max-sm:hidden"
            aria-labelledby="recent-activity"
        >
            <h3 id="recent-activity" class="type-label mb-3.5 text-muted-foreground">Recent activity</h3>
            {#if activity.length === 0}
                <p class="py-2 text-[13px] text-muted-foreground">
                    Nothing has happened yet. Deploys, rollbacks and hardening changes show up here.
                </p>
            {:else}
                <div class="flex flex-col">
                    {#each activity as item, index (index)}
                        <ActivityRow {item} arrow />
                    {/each}
                </div>
            {/if}
        </section>
    {/if}
</div>

<Dialog.Root open={deployFrom !== null} onOpenChange={(open) => !open && (deployFrom = null)}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Deploy on {deployFrom?.name}</Dialog.Title>
            <Dialog.Description>
                Each app builds into a new release while the current one keeps serving.
            </Dialog.Description>
        </Dialog.Header>
        <div class="-mx-1 mt-4 flex max-h-[min(24rem,50dvh)] flex-col overflow-y-auto p-1">
            {#each deployFrom?.applications ?? [] as application (application.id)}
                <div
                    class="flex min-h-11 items-center gap-3 border-t border-border first:border-t-0"
                    data-testid="deploy-option"
                >
                    <span class="font-mono text-[13.5px] font-medium">{application.name}</span>
                    <span class="flex-1 text-[12.5px] text-muted-foreground">{application.kind}</span>
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={deploying !== null}
                        onclick={() => deploy(application.deploy_href)}
                    >
                        Deploy
                    </Button>
                </div>
            {/each}
        </div>
        <Dialog.Footer>
            <Button variant="ghost" onclick={() => (deployFrom = null)}>Cancel</Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
