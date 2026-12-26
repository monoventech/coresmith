<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import * as Popover from '@/components/ui/popover'
    import { getInitials } from '@/lib/initials'
    import type { PanelProps } from '@/lib/panel'
    import { cn } from '@/lib/utils'
    import { Link, page, router } from '@inertiajs/svelte'
    import { Check, Settings } from '@lucide/svelte'
    import type { Snippet } from 'svelte'

    let { class: className, children }: { class?: string; children: Snippet } = $props()

    let open = $state(false)
    let switching = $state<string | null>(null)

    const panel = $derived(page.props.panel as PanelProps | null)
    const teams = $derived(panel?.teams ?? [])

    function plural(count: number, one: string, many: string): string {
        return `${count} ${count === 1 ? one : many}`
    }

    function switchTo(teamId: string) {
        switching = teamId
        router.put(
            route('current-team.update'),
            { team: teamId },
            {
                onFinish: () => {
                    switching = null
                    open = false
                }
            }
        )
    }
</script>

<Popover.Root bind:open>
    <Popover.Trigger class={className} data-testid="team-switcher-trigger">
        {@render children()}
    </Popover.Trigger>
    <Popover.Content align="start" class="w-72 p-1.5" role="dialog" aria-label="Teams" data-testid="team-switcher-menu">
        <p class="m-0 px-2.5 pt-1.5 pb-1 text-xs font-semibold tracking-[0.04em] text-muted-foreground">Teams</p>
        <ul class="m-0 flex max-h-[min(20rem,50dvh)] list-none flex-col gap-px overflow-y-auto p-0">
            {#each teams as team (team.id)}
                {const here = $derived(team.id === panel?.team?.id)}
                {#snippet body()}
                    <span
                        class="inline-flex size-7 shrink-0 items-center justify-center rounded-md border border-border bg-muted text-xs font-semibold text-muted-foreground"
                        aria-hidden="true"
                    >
                        {getInitials(team.name)}
                    </span>
                    <span class="flex min-w-0 flex-1 flex-col leading-tight">
                        <span class="truncate text-sm font-medium">{team.name}</span>
                        <span class="truncate text-xs text-muted-foreground">
                            {plural(team.servers, 'server', 'servers')} · {here
                                ? plural(team.members, 'person', 'people')
                                : (team.role ?? '').toLowerCase()}
                        </span>
                    </span>
                {/snippet}
                <li>
                    {#if here}
                        <div class="flex items-center gap-2.5 rounded-md bg-accent px-2.5 py-2" aria-current="true">
                            {@render body()}
                            <Check class="size-4 shrink-0 text-primary-strong" aria-hidden="true" />
                            <span class="sr-only">current team</span>
                        </div>
                    {:else}
                        <button
                            type="button"
                            class={cn(
                                'focus-ring flex w-full cursor-pointer items-center gap-2.5 rounded-md bg-transparent px-2.5 py-2 text-left text-foreground transition-colors duration-(--dur-fast) hover:bg-muted',
                                switching === team.id && 'opacity-60'
                            )}
                            disabled={switching !== null}
                            onclick={() => switchTo(team.id)}
                        >
                            <span class="sr-only">Switch to</span>
                            {@render body()}
                            {#if switching === team.id}
                                <span class="shrink-0 text-xs font-medium text-muted-foreground">Switching…</span>
                            {/if}
                        </button>
                    {/if}
                </li>
            {/each}
        </ul>
        <div class="mt-1.5 border-t border-border pt-1.5">
            <Link
                href={route('teams.index')}
                class="focus-ring flex h-9 items-center gap-2.5 rounded-md px-2.5 text-[13px] font-medium text-foreground no-underline hover:bg-muted pointer-coarse:h-11"
                onclick={() => (open = false)}
            >
                <Settings class="size-4 text-muted-foreground" aria-hidden="true" />
                Team settings
            </Link>
        </div>
    </Popover.Content>
</Popover.Root>
