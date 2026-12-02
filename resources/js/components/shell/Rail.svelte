<script lang="ts">
    import CoresmithLogo from '@/components/brand/CoresmithLogo.svelte'
    import { getInitials } from '@/lib/initials'
    import { livePaused, pauseLive } from '@/lib/live.svelte'
    import type { ExplorerProps, PanelProps, Section } from '@/lib/panel'
    import { appPath, sectionFor } from '@/lib/panel'
    import { themeState } from '@/lib/theme.svelte'
    import { cn } from '@/lib/utils'
    import { Link, page } from '@inertiajs/svelte'
    import { FileClock, Layers, LayoutGrid, ListChecks, Moon, Pause, Rocket, Settings, Sun } from '@lucide/svelte'

    let { onAccount }: { onAccount: () => void } = $props()

    const theme = themeState()

    const panel = $derived(page.props.panel as PanelProps | null)
    const explorer = $derived(page.props.explorer as ExplorerProps | null)
    const user = $derived(page.props.auth.user)
    const section = $derived(sectionFor(appPath(page.url, panel?.base)))
    const dark = $derived(theme.resolvedAppearance() === 'dark')
    const running = $derived(explorer?.running ? explorer.running.more + 1 : 0)
    const paused = $derived(livePaused())

    type Item = {
        id: Section
        label: string
        href: string
        icon: typeof LayoutGrid
        name?: string
        badge?: string
    }

    const items = $derived.by((): Item[] => {
        const setup: Item[] =
            panel?.setup && !panel.setup.complete
                ? [
                      {
                          id: 'setup',
                          label: 'Setup',
                          name: `Finish setup, step ${panel.setup.current + 1} of ${panel.setup.total}`,
                          href: route('setup.show'),
                          icon: ListChecks,
                          badge: `${panel.setup.current + 1}/${panel.setup.total}`
                      }
                  ]
                : []

        return [
            ...setup,
            { id: 'fleet', label: 'Fleet', href: route('dashboard'), icon: LayoutGrid },
            { id: 'deployments', label: 'Deploys', href: route('deployments.index'), icon: Rocket },
            { id: 'releases', label: 'Releases', href: route('releases.index'), icon: Layers },
            ...(panel?.can.auditLog
                ? [{ id: 'audit-log' as const, label: 'Audit log', href: route('audit-log.index'), icon: FileClock }]
                : []),
            { id: 'settings', label: 'Settings', href: route('settings.general'), icon: Settings }
        ]
    })
</script>

<nav
    aria-label="Main"
    class="panel hidden w-18 shrink-0 flex-col items-center gap-1.5 overflow-y-auto border-r border-border bg-card pt-3.5 pb-4 sm:flex"
    data-testid="rail"
>
    <Link
        href={route('dashboard')}
        aria-label="Coresmith, back to your fleet"
        title="Coresmith, back to your fleet"
        class="focus-ring mb-3.5 inline-flex size-10 shrink-0 items-center justify-center rounded-lg text-foreground no-underline"
    >
        <CoresmithLogo variant="mark" label={null} class="size-6" />
    </Link>

    {#each items as item (item.id)}
        {@const active = section === item.id}
        <Link
            href={item.href}
            aria-current={active ? 'page' : undefined}
            aria-label={item.name}
            aria-describedby={item.id === 'deployments' && running > 0 ? 'rail-deploys-running' : undefined}
            title={item.name ?? item.label}
            class={cn(
                'focus-ring relative flex w-14 shrink-0 flex-col items-center gap-1 rounded-lg pt-2 pb-1.5 no-underline transition-colors duration-(--dur-fast)',
                active ? 'bg-accent text-foreground' : 'text-muted-foreground hover:bg-muted hover:text-foreground'
            )}
        >
            {#if active}
                <span class="absolute top-3 -left-2 h-5 w-0.75 rounded-r-sm bg-primary" aria-hidden="true"></span>
            {/if}
            <span class="relative">
                <item.icon class="size-5" aria-hidden="true" />
                {#if item.id === 'deployments' && running > 0}
                    <span
                        class="absolute -top-1.5 -right-2.5 inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-primary px-1 font-mono text-xs leading-none font-semibold text-primary-foreground ring-2 ring-card"
                        aria-hidden="true"
                        data-testid="deploys-live">{running}</span
                    >
                    <span id="rail-deploys-running" class="sr-only">{running} running</span>
                {/if}
            </span>
            <span class="text-xs font-medium">{item.label}</span>
            {#if item.badge}
                <span class="font-mono text-xs text-primary-strong">{item.badge}</span>
            {/if}
        </Link>
    {/each}

    <div class="mt-auto flex flex-col items-center gap-2 pt-3">
        <button
            type="button"
            class={cn(
                'focus-ring flex w-14 cursor-pointer flex-col items-center gap-1 rounded-lg bg-transparent pt-2 pb-1.5 text-xs font-medium transition-colors duration-(--dur-fast) hover:bg-muted',
                paused ? 'text-warning-strong' : 'text-muted-foreground hover:text-foreground'
            )}
            aria-label={paused ? 'Paused, resume live updates' : 'Live, pause updates'}
            title={paused ? 'Resume live updates' : 'Pause live updates'}
            onclick={() => pauseLive(!paused)}
            data-testid="live-toggle"
        >
            <span class="inline-flex size-5 items-center justify-center" aria-hidden="true">
                {#if paused}
                    <Pause class="size-4" />
                {:else}
                    <span class="size-2 rounded-full bg-success"></span>
                {/if}
            </span>
            {paused ? 'Paused' : 'Live'}
        </button>
        <button
            type="button"
            class="focus-ring inline-flex size-10 cursor-pointer items-center justify-center rounded-lg bg-transparent text-muted-foreground transition-colors duration-(--dur-fast) hover:bg-muted hover:text-foreground"
            aria-label={dark ? 'Light mode' : 'Dark mode'}
            title={dark ? 'Light mode' : 'Dark mode'}
            onclick={() => theme.updateAppearance(dark ? 'light' : 'dark')}
        >
            {#if dark}
                <Sun class="size-4.5" />
            {:else}
                <Moon class="size-4.5" />
            {/if}
        </button>
        <button
            type="button"
            class="focus-ring inline-flex size-9 cursor-pointer items-center justify-center rounded-full border border-border bg-muted text-xs font-semibold text-muted-foreground"
            aria-label="Account"
            title={user.name}
            onclick={onAccount}
        >
            {getInitials(user.name)}
        </button>
    </div>
</nav>
