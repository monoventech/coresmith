<script lang="ts">
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import type { AppMove } from '@/lib/app-moves'
    import { cn } from '@/lib/utils'
    import { Link, router } from '@inertiajs/svelte'
    import { ArrowRightLeft, OctagonAlert, TriangleAlert } from '@lucide/svelte'

    let { move, name }: { move: AppMove; name: string } = $props()

    let working = $state(false)
    let confirming = $state(false)

    const action =
        'focus-ring quick-action h-8! px-3! text-[12.5px]! disabled:cursor-not-allowed disabled:opacity-50 max-sm:h-11!'
    const tone = $derived(
        move.state === 'failed' ? 'tint-destructive' : move.state === 'finished' ? 'tint-warning' : 'tint-primary'
    )

    function labels(host: string): string[] {
        return host.split('.').map((label, index, all) => (index < all.length - 1 ? `${label}.` : label))
    }

    function cancel() {
        if (move.cancel_href === null) {
            return
        }

        working = true
        router.delete(move.cancel_href, { preserveScroll: true, onFinish: () => (working = false) })
    }

    function finish() {
        if (move.finish_href === null) {
            return
        }

        working = true
        router.post(
            move.finish_href,
            {},
            { preserveScroll: true, onSuccess: () => (confirming = false), onFinish: () => (working = false) }
        )
    }
</script>

{#snippet server(value: string | null)}<span class="whitespace-nowrap">{value}</span>{/snippet}

<div
    class={cn(
        tone,
        'mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 max-sm:mb-3 max-sm:items-start max-sm:px-3.5'
    )}
    data-testid="move-banner"
>
    {#if move.state === 'failed'}
        <OctagonAlert class="size-4.5 shrink-0 text-destructive max-sm:size-4" aria-hidden="true" />
    {:else if move.state === 'finished'}
        <TriangleAlert class="size-4.5 shrink-0 text-warning max-sm:size-4" aria-hidden="true" />
    {:else}
        <ArrowRightLeft class="size-4.5 shrink-0 text-primary max-sm:size-4" aria-hidden="true" />
    {/if}
    <span
        class="min-w-0 flex-1 text-[13.5px] max-sm:basis-[calc(100%-1.75rem)] max-sm:text-[12.5px]"
        role="status"
        aria-atomic="true"
    >
        {#if move.away && (move.state === 'copying' || move.state === 'deploying')}
            <span class="font-semibold">Moving to {@render server(move.to)}.</span>
            {name} answers there once it's deployed.
            {#if move.cancelling}
                Cancelling once the current step ends.
            {/if}
        {:else if move.state === 'copying'}
            <span class="font-semibold">Copying {name}'s data to {@render server(move.to)}.</span>
            {#if move.release}
                Visitors see the maintenance page on {@render server(move.from)} until the new copy is live.
            {:else}
                {name} moves there once its data is copied.
            {/if}
            {#if move.cancelling}
                Cancelling once the current step ends.
            {/if}
        {:else if move.state === 'deploying'}
            <span class="font-semibold">Moving to {@render server(move.to)}.</span>
            {#if move.paused}
                Visitors see the maintenance page on {@render server(move.from)} until the new copy is live.
            {:else}
                {name} keeps answering on {@render server(move.from)} until the new copy is live.
            {/if}
        {:else if move.state === 'cut_over'}
            <span class="font-semibold">{name} answers on {@render server(move.to)} now.</span>
            {@render server(move.from)} keeps its copy until every domain points at {@render server(move.to)}, or for 24
            hours.
            {#if move.waiting.length > 0}
                Still pointing at {@render server(move.from)}:
                {#each move.waiting as host, index (host)}<span class="font-mono wrap-break-word">
                        {#each labels(host) as label, at (at)}{label}<wbr />{/each}
                    </span>{index < move.waiting.length - 1 ? ', ' : '.'}{/each}
            {/if}
        {:else if move.state === 'failed'}
            <span class="font-semibold">
                The move to {@render server(move.to)} failed, so {name} stays on {@render server(move.from)}.
            </span>
            {move.failure ?? ''}
        {/if}
        {#each move.notes as note (note)}
            <span class={['mt-1 block text-muted-foreground', move.state === 'finished' && 'font-semibold']}>
                {note}
            </span>
        {/each}
    </span>
    {#if move.deploy_href || move.cancel_href || move.finish_href}
        <div class="flex flex-wrap items-center gap-2 max-sm:ml-7 max-sm:w-[calc(100%-1.75rem)]">
            {#if move.deploy_href && move.state !== 'cut_over'}
                <Link href={move.deploy_href} class={action}>
                    {move.state === 'failed' ? 'Read the log' : 'View the deploy'}
                </Link>
            {/if}
            {#if move.cancel_href && !move.cancelling}
                <button type="button" class={action} disabled={working} onclick={cancel}>Cancel the move</button>
            {/if}
            {#if move.finish_href}
                <button type="button" class={action} disabled={working} onclick={() => (confirming = true)}>
                    Remove the old copy
                </button>
            {/if}
        </div>
    {/if}
</div>

<Dialog.Root open={confirming} onOpenChange={(open) => (confirming = open)}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Remove the old copy from {move.from}?</Dialog.Title>
            <Dialog.Description>
                {#if move.waiting.length > 0}
                    Visitors whose DNS still points at {move.from} get an error once it's gone.
                {:else}
                    Every domain points at {move.to} now, so visitors won't notice.
                {/if}
            </Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" onclick={() => (confirming = false)}>Keep it</Button>
            <Button variant="destructive" disabled={working} onclick={finish}>Remove it</Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
