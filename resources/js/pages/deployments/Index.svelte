<script lang="ts">
    import AppHead from '@/components/AppHead.svelte'
    import BackLink from '@/components/BackLink.svelte'
    import EmptyState from '@/components/EmptyState.svelte'
    import Pager from '@/components/Pager.svelte'
    import ProjectScopeSelect from '@/components/projects/ProjectScopeSelect.svelte'
    import { Badge } from '@/components/ui/badge'
    import { Button } from '@/components/ui/button'
    import type { EntityState } from '@/lib/fleet'
    import type { Pages } from '@/lib/paging'
    import { cn } from '@/lib/utils'
    import { Link, router } from '@inertiajs/svelte'

    type Row = {
        id: string
        application: string
        server: string
        release: string | null
        branch: string | null
        when: string | null
        full: string | null
        duration: string | null
        state: EntityState & { live: boolean }
        href: string | null
    }

    let {
        filter,
        filters = [],
        deployments = [],
        pages,
        scope = '',
        scopes = [],
        application = null
    }: {
        filter: string
        filters: { key: string; label: string; count: number; href: string }[]
        deployments: Row[]
        pages: Pages
        scope?: string
        scopes?: { value: string; label: string }[]
        application?: { name: string; href: string; deploy_href: string; can_deploy: boolean } | null
    } = $props()

    const columns = $derived(
        application
            ? 'grid grid-cols-[1.3fr_0.6fr_0.9fr_0.7fr_1fr] gap-3 max-[900px]:grid-cols-[1fr_auto]'
            : 'grid grid-cols-[1fr_0.9fr_1.3fr_0.6fr_0.9fr_0.7fr_1fr] gap-3 max-[900px]:grid-cols-[1fr_auto]'
    )
    const from = $derived(application ? 'app-deployments' : 'deployments')
    let working = $state(false)

    function deploy() {
        if (!application) {
            return
        }

        working = true
        router.post(application.deploy_href, { from: 'app-deployments' }, { onFinish: () => (working = false) })
    }
</script>

<AppHead title={application ? `Deployments · ${application.name}` : 'Deployments'} />

{#if application}
    <BackLink href={application.href} label={application.name} />
{/if}

<div class="mb-6 flex flex-wrap items-end justify-between gap-6">
    <div class="min-w-0">
        <h1 class="type-h1 m-0 min-w-0 wrap-break-word">
            {application ? 'Deployments · ' : 'Deployments'}{#if application}<span class="font-mono font-medium">
                    {application.name}
                </span>{/if}
        </h1>
        <p class="type-body-sm mt-1.5 text-muted-foreground">
            {application
                ? `Every deploy of ${application.name}, newest first. A running one is pinned on top.`
                : 'Every deploy across the fleet. The running one is pinned on top.'}
        </p>
    </div>
    {#if application?.can_deploy}
        <Button disabled={working} onclick={deploy} class="sm:hidden">Deploy</Button>
    {/if}
</div>

<div class="mb-4 flex flex-wrap items-center gap-2">
    <nav class="flex flex-wrap gap-2" aria-label="Filter deployments">
        {#each filters as chip (chip.key)}
            {const selected = $derived(chip.key === filter)}
            <Link
                href={chip.href}
                preserveScroll
                aria-current={selected ? 'page' : undefined}
                class={cn(
                    'focus-ring inline-flex h-8 items-center gap-1.5 rounded-md border px-3 text-[12.5px] font-medium no-underline transition-colors duration-(--dur-fast)',
                    selected ? 'chip-selected text-foreground' : 'border-border bg-transparent text-muted-foreground'
                )}
            >
                {chip.label}<span class="font-mono text-[11.5px] text-muted-foreground">{chip.count}</span>
            </Link>
        {/each}
    </nav>
    {#if !application}
        <ProjectScopeSelect
            {scopes}
            {scope}
            href={route('deployments.index')}
            keep={filter === 'all' ? {} : { status: filter }}
            class="ml-auto w-56 max-sm:ml-0 max-sm:w-full"
        />
    {/if}
</div>

{#if deployments.length === 0}
    <EmptyState
        title={filter !== 'all'
            ? `No ${filter} deploys.`
            : application
              ? `${application.name} hasn't been deployed yet.`
              : 'Nothing has been deployed yet.'}
        description="Each deploy builds a new release while the current one keeps serving, then switches over when every phase passes."
    />
{:else}
    <div class="overflow-hidden rounded-xl border border-border bg-card" data-testid="deployments-table">
        <div class={cn(columns, 'border-b border-border px-5.5 py-3')}>
            {#if application}
                <span class="type-caption text-muted-foreground">Release</span>
            {:else}
                <span class="type-caption text-muted-foreground">App</span>
                <span class="type-caption text-muted-foreground max-[900px]:hidden">Server</span>
                <span class="type-caption text-muted-foreground max-[900px]:hidden">Release</span>
            {/if}
            <span class="type-caption text-muted-foreground max-[900px]:hidden">Branch</span>
            <span class="type-caption text-muted-foreground max-[900px]:hidden">When</span>
            <span class="type-caption text-muted-foreground max-[900px]:hidden">Duration</span>
            <span class="type-caption text-muted-foreground"><span class="sr-only">Status</span></span>
        </div>
        {#each deployments as row (row.id)}
            <Link
                href={row.href ? `${row.href}?from=${from}` : '#'}
                class={cn(
                    columns,
                    'focus-ring min-h-13 w-full items-center border-b border-border px-5.5 py-2 text-left text-[13.5px] text-foreground no-underline transition-colors duration-(--dur-fast) hover:bg-muted'
                )}
                data-testid="deployment-row"
            >
                {#if application}
                    <span class="truncate font-mono text-[13.5px] font-medium">{row.release ?? '—'}</span>
                {:else}
                    <span class="truncate font-mono text-[13.5px] font-medium">{row.application}</span>
                    <span class="truncate font-mono text-[12.5px] text-muted-foreground max-[900px]:hidden">
                        {row.server}
                    </span>
                    <span class="truncate font-mono text-[12.5px] text-muted-foreground max-[900px]:hidden">
                        {row.release ?? '—'}
                    </span>
                {/if}
                <span class="truncate font-mono text-[12.5px] text-muted-foreground max-[900px]:hidden">
                    {row.branch ?? '—'}
                </span>
                <span class="text-muted-foreground max-[900px]:hidden" title={row.full ?? undefined}>
                    {row.when ?? '—'}
                </span>
                <span class="font-mono text-[12.5px] text-muted-foreground max-[900px]:hidden">
                    {row.duration ?? '—'}
                </span>
                <span class="flex items-center justify-end gap-2.5">
                    <Badge
                        variant={row.state.tone}
                        dot={row.state.live || row.state.key === 'cancelling'}
                        pulse={row.state.live}
                    >
                        {row.state.label}
                    </Badge>
                    {#if row.state.live || row.state.key === 'cancelling'}
                        <span class="text-[12.5px] font-medium text-primary-strong">Watch</span>
                    {/if}
                </span>
            </Link>
        {/each}
        <Pager {pages} label="Deploy pages" noun="deploys" class="border-b border-border px-5.5 py-3 max-sm:px-4" />
        <p class="m-0 px-5.5 py-3 text-[12.5px] text-muted-foreground">
            A failed deploy never reaches visitors. The old release keeps serving until every phase passes.
        </p>
    </div>
{/if}
