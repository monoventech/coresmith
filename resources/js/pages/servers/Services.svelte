<script module lang="ts">
    export const layout = { detail: true }
</script>

<script lang="ts">
    import AppHead from '@/components/AppHead.svelte'
    import EmptyState from '@/components/EmptyState.svelte'
    import Pager from '@/components/Pager.svelte'
    import ServerHeaderView from '@/components/servers/ServerHeader.svelte'
    import StateDot from '@/components/StateDot.svelte'
    import { Button } from '@/components/ui/button'
    import { toneText } from '@/lib/fleet'
    import { follow } from '@/lib/live.svelte'
    import type { Pages } from '@/lib/paging'
    import type { ServerHeader } from '@/lib/servers'
    import type { ServiceRow } from '@/lib/services'
    import { upFor } from '@/lib/services'
    import { cn } from '@/lib/utils'
    import { Link } from '@inertiajs/svelte'
    import { onMount } from 'svelte'

    let {
        server,
        services = [],
        pages = null,
        can
    }: {
        server: ServerHeader
        services: ServiceRow[]
        pages?: Pages | null
        can: { create: boolean }
    } = $props()

    const columns = 'grid grid-cols-[1.4fr_1fr_1fr_0.8fr_0.9fr] gap-3 max-sm:grid-cols-[1fr_auto]'

    let now = $state(Date.now())

    onMount(() => follow({ only: ['services'] }))

    onMount(() => {
        const clock = setInterval(() => (now = Date.now()), 30_000)

        return () => clearInterval(clock)
    })
</script>

<AppHead title="{server.name} services" />

<ServerHeaderView
    {server}
    primary={services.length > 0 && can.create && server.active
        ? { label: 'Add a service', href: route('servers.services.create', server.key) }
        : null}
    offersService={false}
/>

{#if services.length === 0}
    <EmptyState
        title="No services on this server."
        description="A service is a program Coresmith keeps running: a bot, a worker or an AI agent. It needs no domain and no Git repo."
    >
        {#snippet action()}
            {#if can.create && server.active}
                <Button href={route('servers.services.create', server.key)}>Add a service</Button>
            {/if}
        {/snippet}
    </EmptyState>
{:else}
    <div
        id="services"
        tabindex="-1"
        role="region"
        aria-label="Services"
        class="scroll-mt-6 overflow-hidden rounded-xl border border-border bg-card outline-none"
        data-testid="services-table"
    >
        <div class={cn(columns, 'border-b border-border px-5.5 py-3 max-sm:px-4')}>
            <span class="type-caption text-muted-foreground">Service</span>
            <span class="type-caption text-muted-foreground max-sm:hidden">Runs</span>
            <span class="type-caption text-muted-foreground max-sm:hidden">Memory</span>
            <span class="type-caption text-muted-foreground max-sm:hidden">Up for</span>
            <span class="type-caption text-muted-foreground">Status</span>
        </div>
        {#each services as service (service.id)}
            <Link
                href={service.href}
                class={cn(
                    columns,
                    'focus-ring min-h-13 w-full items-center border-b border-border px-5.5 py-2 text-left text-[13.5px] text-foreground no-underline transition-colors duration-(--dur-fast) hover:bg-muted max-sm:px-4'
                )}
            >
                <span class="truncate font-mono text-[14px] font-medium">{service.name}</span>
                <span class="truncate text-[12.5px] text-muted-foreground max-sm:hidden">{service.kind}</span>
                <span class="font-mono text-[12.5px] text-muted-foreground max-sm:hidden"
                    >{service.memory === null
                        ? service.memory_limit
                        : `${service.memory} of ${service.memory_limit}`}</span
                >
                <span class="text-[12.5px] text-muted-foreground max-sm:hidden">{upFor(service.since, now) ?? ''}</span>
                <span
                    class={cn(
                        'inline-flex items-center gap-1.5 text-[12.5px] font-medium',
                        toneText(service.state.tone)
                    )}
                >
                    <StateDot tone={service.state.tone} state={service.state.key} size="sm" />{service.state.label}
                </span>
            </Link>
        {/each}
        {#if pages}
            <Pager
                {pages}
                label="Service pages"
                noun="services"
                order="name"
                class="border-b border-border px-5.5 py-3 max-sm:px-4"
            />
        {/if}
        <p class="m-0 px-5.5 py-3 text-[12.5px] text-muted-foreground max-sm:px-4">
            Each one has a user and a home folder of its own. It starts again if it stops, and after a reboot.
        </p>
    </div>
{/if}
