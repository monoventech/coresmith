<script module lang="ts">
    let pending: { label: string; control: string; keyboard: boolean; at: number } | null = null
</script>

<script lang="ts">
    import { buttonVariants } from '@/components/ui/button'
    import type { Pages } from '@/lib/paging'
    import { cn } from '@/lib/utils'
    import { Link } from '@inertiajs/svelte'
    import { ChevronLeft, ChevronRight } from '@lucide/svelte'

    let {
        pages,
        label,
        noun,
        order = 'time',
        only = undefined,
        preserveScroll = false,
        class: className = ''
    }: {
        pages: Pages
        label: string
        noun: string
        order?: 'time' | 'name'
        only?: string[]
        preserveScroll?: boolean
        class?: string
    } = $props()

    let nav: HTMLElement | undefined = $state()
    let said = $state('')

    const range = $derived(
        pages.total === null
            ? `Page ${pages.current}`
            : pages.from === pages.to
              ? `${pages.from} of ${pages.total} ${noun}`
              : `${pages.from}–${pages.to} of ${pages.total} ${noun}`
    )
    const step = cn(buttonVariants({ variant: 'outline', size: 'sm' }), 'max-sm:flex-1')
    const steps = $derived(
        order === 'name' ? { previous: 'Previous', next: 'Next' } : { previous: 'Newer', next: 'Older' }
    )

    function remember(control: string) {
        return (event?: MouseEvent) => {
            pending = { label, control, keyboard: event?.detail === 0, at: Date.now() }
        }
    }

    function landing(): HTMLElement | null {
        const id = decodeURIComponent(window.location.hash.slice(1))
        const target = id === '' ? null : document.getElementById(id)

        return target?.hasAttribute('tabindex') ? target : document.getElementById('main')
    }

    $effect(() => {
        const words = range
        const restoring = pending

        if (nav === undefined || restoring === null || restoring.label !== label) {
            return
        }

        pending = null

        if (Date.now() - restoring.at > 10_000) {
            return
        }

        const target = preserveScroll
            ? (nav.querySelector<HTMLElement>(`[data-pager-control="${restoring.control}"]`) ??
              nav.querySelector<HTMLElement>('[data-testid="pager-range"]'))
            : landing()

        target?.focus({ preventScroll: !preserveScroll || !restoring.keyboard })

        const timer = setTimeout(() => (said = words), 150)

        return () => clearTimeout(timer)
    })
</script>

{#if pages.newer || pages.older}
    <nav
        bind:this={nav}
        aria-label={label}
        class={cn('flex flex-wrap items-center justify-between gap-x-4 gap-y-2.5', className)}
        data-testid="pager"
    >
        <p
            tabindex="-1"
            class="focus-ring m-0 -mx-1 rounded-sm px-1 text-[12.5px] text-muted-foreground"
            data-testid="pager-range"
        >
            {range}
        </p>
        <p class="sr-only" role="status" aria-atomic="true" data-testid="pager-said">{said}</p>
        <div class="flex items-center gap-1.5 max-sm:w-full">
            {#if pages.newer}
                <Link
                    href={pages.newer}
                    {only}
                    {preserveScroll}
                    rel="prev"
                    class={step}
                    data-testid="pager-previous"
                    data-pager-control="previous"
                    onclick={remember('previous')}><ChevronLeft aria-hidden="true" />{steps.previous}</Link
                >
            {:else}
                <span aria-hidden="true" class={cn(step, 'pointer-events-none opacity-50')}
                    ><ChevronLeft />{steps.previous}</span
                >
            {/if}
            {#each pages.links as link, index (link ? `page-${link.page}` : `gap-${index}`)}
                {#if link}
                    <Link
                        href={link.href}
                        {only}
                        {preserveScroll}
                        aria-label="Page {link.page}"
                        aria-current={link.page === pages.current ? 'page' : undefined}
                        data-pager-control="page-{link.page}"
                        onclick={remember(`page-${link.page}`)}
                        class={cn(
                            buttonVariants({
                                variant: link.page === pages.current ? 'outline' : 'ghost',
                                size: 'icon-sm'
                            }),
                            'font-mono text-[12.5px] max-sm:hidden'
                        )}>{link.page}</Link
                    >
                {:else}
                    <span aria-hidden="true" class="w-5 text-center text-muted-foreground max-sm:hidden">…</span>
                {/if}
            {/each}
            {#if pages.older}
                <Link
                    href={pages.older}
                    {only}
                    {preserveScroll}
                    rel="next"
                    class={step}
                    data-testid="pager-next"
                    data-pager-control="next"
                    onclick={remember('next')}>{steps.next}<ChevronRight aria-hidden="true" /></Link
                >
            {:else}
                <span aria-hidden="true" class={cn(step, 'pointer-events-none opacity-50')}
                    >{steps.next}<ChevronRight /></span
                >
            {/if}
        </div>
    </nav>
{/if}
