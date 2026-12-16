<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import StayLink from '@/components/StayLink.svelte'
    import { cn } from '@/lib/utils'
    import { Link, page } from '@inertiajs/svelte'

    type Tab = { label: string; href: string; current?: boolean }

    let {
        tabs = [],
        label = 'Sections',
        stay = null,
        class: className
    }: { tabs: Tab[]; label?: string; stay?: string[] | null; class?: string } = $props()

    let nav = $state<HTMLElement | null>(null)
    let more = $state({ start: false, end: false })

    const path = $derived(new URL(page.url, 'http://localhost').pathname)

    function measure() {
        if (!nav) {
            return
        }

        const hidden = nav.scrollWidth - nav.clientWidth

        more = { start: nav.scrollLeft > 1, end: hidden - nav.scrollLeft > 1 }
    }

    function showActiveTab() {
        const active = nav?.querySelector<HTMLElement>('[aria-current="page"]')

        if (!nav || !active) {
            measure()

            return
        }

        const strip = nav.getBoundingClientRect()
        const tab = active.getBoundingClientRect()

        if (tab.right > strip.right) {
            nav.scrollLeft += tab.right - strip.right
        } else if (tab.left < strip.left) {
            nav.scrollLeft -= strip.left - tab.left
        }

        measure()
    }

    $effect(() => {
        void path

        if (!nav) {
            return
        }

        const resized = new ResizeObserver(showActiveTab)

        resized.observe(nav)

        for (const tab of nav.children) {
            resized.observe(tab)
        }

        return () => resized.disconnect()
    })

    function pathOf(href: string): string {
        return new URL(href, 'http://localhost').pathname
    }
</script>

<nav
    bind:this={nav}
    onscroll={measure}
    class={cn(
        'flex gap-5 overflow-x-auto border-b border-border max-sm:gap-4',
        more.start && 'tabs-more-start',
        more.end && 'tabs-more-end',
        className
    )}
    aria-label={label}
>
    {#each tabs as tab (tab.label)}
        {@const current = tab.current ?? path === pathOf(tab.href)}
        {@const look = cn(
            'focus-ring relative -mb-px shrink-0 rounded-sm bg-transparent px-0.5 py-2.5 text-[14px] font-medium no-underline transition-colors duration-(--dur-fast) ease-(--ease-out-soft)',
            current ? 'text-foreground' : 'text-muted-foreground hover:text-foreground'
        )}
        {#snippet words()}
            {tab.label}
            <span
                aria-hidden="true"
                class={cn(
                    'absolute inset-x-0 bottom-0 h-0.5 bg-primary transition-opacity duration-(--dur-fast)',
                    current ? 'opacity-100' : 'opacity-0'
                )}
            ></span>
        {/snippet}
        {#if stay}
            <StayLink href={tab.href} only={stay} aria-current={current ? 'page' : undefined} class={look}
                >{@render words()}</StayLink
            >
        {:else}
            <Link href={tab.href} preserveScroll aria-current={current ? 'page' : undefined} class={look}
                >{@render words()}</Link
            >
        {/if}
    {/each}
</nav>
