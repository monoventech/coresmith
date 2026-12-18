<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import AppHead from '@/components/AppHead.svelte'
    import BackLink from '@/components/BackLink.svelte'
    import EmptyState from '@/components/EmptyState.svelte'
    import Pager from '@/components/Pager.svelte'
    import StateDot from '@/components/StateDot.svelte'
    import { Button } from '@/components/ui/button'
    import type { Pages } from '@/lib/paging'
    import type { ServerChoice } from '@/lib/servers'
    import { Link } from '@inertiajs/svelte'
    import { ChevronRight } from '@lucide/svelte'

    let {
        title,
        empty,
        servers,
        pages,
        can
    }: {
        title: string
        empty: { title: string; description: string }
        servers: ServerChoice[]
        pages: Pages
        can: { createServer: boolean }
    } = $props()
</script>

<AppHead {title} />

<BackLink href={route('dashboard')} label="Fleet" />

<div class="mb-6 max-sm:mb-4">
    <h1 class="type-h1 m-0 max-sm:text-[24px]">{title}</h1>
    <p class="type-body-sm mt-1.5 text-muted-foreground">Pick the server that runs it.</p>
</div>

{#if servers.length === 0}
    <EmptyState title={empty.title} description={empty.description}>
        {#snippet action()}
            {#if can.createServer}
                <Button href={route('servers.create')}>Provision a server</Button>
            {:else}
                <p class="m-0 text-[13px] text-muted-foreground">Ask an owner or admin of your team to add one.</p>
            {/if}
        {/snippet}
    </EmptyState>
{:else}
    <div class="max-w-2xl overflow-hidden rounded-xl border border-border bg-card">
        <ul class="m-0 flex list-none flex-col p-0" aria-label="Servers" data-testid="choose-server">
            {#each servers as server (server.id)}
                <li class="border-t border-border first:border-t-0">
                    <Link
                        href={server.href}
                        class="focus-ring flex min-h-14 items-center gap-3 px-5.5 py-3 text-foreground no-underline transition-colors duration-(--dur-fast) hover:bg-muted max-sm:px-4"
                    >
                        <StateDot tone={server.state.tone} state={server.state.key} />
                        <span class="flex min-w-0 flex-1 flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5">
                            <span class="max-w-full truncate font-mono text-[14px] font-medium">{server.name}</span>
                            <span class="text-[12.5px] text-muted-foreground">{server.meta}</span>
                        </span>
                        <ChevronRight class="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
                    </Link>
                </li>
            {/each}
        </ul>
        <Pager
            {pages}
            label="Server pages"
            noun="servers"
            order="name"
            class="border-t border-border px-5.5 py-3 max-sm:px-4"
        />
    </div>
{/if}
