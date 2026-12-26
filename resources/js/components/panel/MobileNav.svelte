<script lang="ts">
    import type { ExplorerProps, PanelProps } from '@/lib/panel'
    import { appPath, sectionFor } from '@/lib/panel'
    import { cn } from '@/lib/utils'
    import { Link, page } from '@inertiajs/svelte'
    import { FileClock, Layers, LayoutGrid, Rocket, Settings } from '@lucide/svelte'

    const panel = $derived(page.props.panel as PanelProps | null)
    const section = $derived(sectionFor(appPath(page.url, panel?.base)))
    const running = $derived.by(() => {
        const deploy = (page.props.explorer as ExplorerProps | null)?.running ?? null

        return deploy ? deploy.more + 1 : 0
    })

    const items = $derived([
        { id: 'fleet', label: 'Fleet', href: route('dashboard'), icon: LayoutGrid },
        { id: 'deployments', label: 'Deploys', href: route('deployments.index'), icon: Rocket },
        { id: 'releases', label: 'Releases', href: route('releases.index'), icon: Layers },
        ...(panel?.can.auditLog
            ? [{ id: 'audit-log', label: 'Audit log', href: route('audit-log.index'), icon: FileClock }]
            : []),
        { id: 'settings', label: 'Settings', href: route('settings.general'), icon: Settings }
    ])
</script>

<nav
    class="panel fixed inset-x-0 bottom-0 z-40 flex justify-around gap-2 border-t border-border bg-background px-4.5 pt-2 pb-[max(env(safe-area-inset-bottom),0.5rem)] sm:hidden"
    aria-label="Main"
    data-testid="mobile-nav"
>
    {#each items as item (item.id)}
        {const active = $derived(section === item.id)}
        <Link
            href={item.href}
            aria-current={active ? 'page' : undefined}
            aria-describedby={item.id === 'deployments' && running > 0 ? 'tabs-deploys-running' : undefined}
            class={cn(
                'focus-ring relative flex min-h-11 min-w-14 flex-col items-center justify-center gap-1 rounded-md py-1.5 text-xs font-medium no-underline',
                active ? 'text-primary-strong' : 'text-muted-foreground'
            )}
        >
            {#if active}
                <span class="absolute -top-2 left-1/4 h-0.5 w-1/2 rounded-b-sm bg-primary" aria-hidden="true"></span>
            {/if}
            <span class="relative">
                <item.icon class="size-5" aria-hidden="true" />
                {#if item.id === 'deployments' && running > 0}
                    <span
                        class="absolute -top-1.5 -right-2.5 inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-primary px-1 font-mono text-xs leading-none font-semibold text-primary-foreground ring-2 ring-background"
                        aria-hidden="true"
                        data-testid="deploys-live"
                    >
                        {running}
                    </span>
                    <span id="tabs-deploys-running" hidden>{running} running</span>
                {/if}
            </span>
            {item.label}
        </Link>
    {/each}
</nav>
