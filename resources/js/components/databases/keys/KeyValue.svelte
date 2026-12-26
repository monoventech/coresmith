<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import DataTrouble from '@/components/databases/data/DataTrouble.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Skeleton } from '@/components/ui/skeleton'
    import type { Trouble } from '@/lib/databaseData'
    import { ask, readable } from '@/lib/databaseData'
    import type { KeyUrls, RedisItem, RedisKey, RedisValue } from '@/lib/redisKeys'
    import { columnsOf, count, expiry, kindLabel } from '@/lib/redisKeys'
    import { cn } from '@/lib/utils'
    import { ArrowLeft } from '@lucide/svelte'
    import { onDestroy, onMount } from 'svelte'

    let {
        key,
        number,
        urls,
        usedBy,
        onclose,
        ondeleted
    }: {
        key: RedisKey
        number: number
        urls: KeyUrls
        usedBy: string
        onclose: () => void
        ondeleted: () => void
    } = $props()

    let value = $state<RedisValue | null>(null)
    let trouble = $state<Trouble | null>(null)
    let gone = $state(false)
    let reading = $state(true)
    let trail = $state<string[]>([''])
    let deleting = $state(false)
    let working = $state(false)
    let copied = $state<'copied' | 'blocked' | null>(null)
    let refused = $state<Trouble | null>(null)
    let heading = $state<HTMLHeadingElement | null>(null)
    let timer: ReturnType<typeof setTimeout> | undefined

    const [nameColumn, valueColumn] = $derived(columnsOf(value?.kind ?? key.kind))
    const facts = $derived(
        value === null
            ? []
            : [
                  kindLabel(value.kind),
                  value.kind === 'string' ? null : `${count(value.total)} ${value.total === 1 ? 'item' : 'items'}`,
                  value.size,
                  expiry(value.expires)
              ].filter((fact) => fact !== null)
    )

    const WIDTHS: Record<string, string> = { list: 'w-20', zset: 'w-28' }

    const rest = (item: RedisItem) => `The first ${count(item.kept)} of ${count(item.length)} bytes.`

    async function read(after: string[]) {
        reading = true
        const reply = await ask<{ value: RedisValue | null }>(urls.read, {
            number,
            key: key.id,
            after: after[after.length - 1]
        })
        reading = false
        trouble = reply.trouble

        if (reply.trouble === null) {
            gone = reply.answer?.value === null
            value = reply.answer?.value ?? null
            trail = after
        }
    }

    async function remove() {
        working = true
        const reply = await ask<{ deleted: boolean }>(urls.delete, { number, key: key.id })
        working = false
        refused = reply.trouble

        if (reply.trouble === null) {
            deleting = false
            ondeleted()
        }
    }

    async function copy(text: string) {
        try {
            await navigator.clipboard.writeText(text)
            copied = 'copied'
        } catch {
            copied = 'blocked'
        }

        clearTimeout(timer)
        timer = setTimeout(() => (copied = null), 3000)
    }

    onMount(() => {
        if (!window.matchMedia('(min-width: 64rem)').matches) {
            heading?.focus({ preventScroll: true })
        }

        void read([''])
    })

    onDestroy(() => clearTimeout(timer))
</script>

{#snippet text(item: RedisItem)}
    {#if item.text === ''}
        <span class="text-[12.5px] text-muted-foreground">Empty text</span>
    {:else}
        <pre
            class="m-0 max-h-96 overflow-auto font-mono text-[12.5px] leading-[1.6] wrap-anywhere whitespace-pre-wrap">{readable(
                item.text
            )}</pre>
    {/if}
    {#if item.kept < item.length}
        <p class="m-0 mt-1.5 text-[12px] text-muted-foreground">{rest(item)}</p>
    {/if}
{/snippet}

<section class="rounded-xl border border-border bg-card" aria-label="Value" data-testid="key-value">
    <div class="border-b border-border px-5 py-4 max-sm:px-4">
        <Button variant="ghost" size="sm" class="mb-2 -ml-3 h-11 lg:hidden" onclick={onclose}>
            <ArrowLeft aria-hidden="true" /> All keys
        </Button>
        <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-3">
            <div class="min-w-0 flex-1 basis-60">
                <h2
                    bind:this={heading}
                    tabindex="-1"
                    class="m-0 font-mono text-[13.5px] font-medium wrap-anywhere whitespace-pre-wrap outline-none"
                >
                    {key.name}
                </h2>
                <p class="m-0 mt-1 text-[12.5px] text-muted-foreground" data-testid="key-facts">
                    {facts.join(' · ')}&nbsp;
                </p>
            </div>
            {#if value !== null}
                <div class="flex gap-1.5">
                    {#if value.kind === 'string' && value.items[0]?.text}
                        {const whole = $derived(value.items[0].text)}
                        <Button variant="outline" size="sm" class="max-sm:h-11" onclick={() => copy(whole)}>
                            {copied === 'copied' ? 'Copied' : copied === 'blocked' ? 'Copying is blocked' : 'Copy'}
                        </Button>
                    {/if}
                    <Button
                        variant="outline"
                        size="sm"
                        class="text-destructive-strong max-sm:h-11"
                        onclick={() => (deleting = true)}
                    >
                        Delete
                    </Button>
                </div>
            {/if}
        </div>
    </div>

    <div class="px-5 py-4 max-sm:px-4">
        {#if trouble}
            <DataTrouble {trouble}>
                {#snippet action()}
                    <Button
                        variant="outline"
                        size="sm"
                        class="max-sm:h-11"
                        disabled={reading}
                        onclick={() => read(trail)}
                    >
                        {reading ? 'Trying…' : 'Try again'}
                    </Button>
                {/snippet}
            </DataTrouble>
        {:else if gone}
            <p class="m-0 text-[13px] text-muted-foreground" role="status" data-testid="key-gone">
                This key is gone. It expired, or an app deleted it.
            </p>
        {:else if value === null}
            <p class="sr-only" role="status">Reading the key…</p>
            <Skeleton class="h-32 rounded-lg" />
        {:else if !value.shown}
            <p class="m-0 text-[13px] text-muted-foreground">
                Coresmith can't show this kind of key. You can still delete it.
            </p>
        {:else if value.kind === 'string'}
            {#each value.items as item, index (index)}
                {@render text(item)}
            {/each}
        {:else}
            <div class={cn('transition-opacity duration-(--dur-fast)', reading && 'opacity-60')}>
                <table class="w-full table-fixed border-collapse text-[12.5px]" data-testid="key-items">
                    <thead>
                        <tr class="text-left text-muted-foreground">
                            {#if nameColumn}
                                <th scope="col" class={cn('pr-4 pb-2 font-normal', WIDTHS[value.kind] ?? 'w-1/3')}>
                                    {nameColumn}
                                </th>
                            {/if}
                            <th scope="col" class="pb-2 font-normal">{valueColumn}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {#each value.items as item, index (index)}
                            <tr class="border-t border-border align-top">
                                {#if nameColumn}
                                    <th
                                        scope="row"
                                        class="py-2 pr-4 text-left font-mono font-normal wrap-anywhere whitespace-pre-wrap text-muted-foreground"
                                    >
                                        {item.name}
                                    </th>
                                {/if}
                                <td class="py-2">{@render text(item)}</td>
                            </tr>
                        {/each}
                    </tbody>
                </table>
                {#if trail.length > 1 || value.after !== null}
                    {const after = $derived(value.after)}
                    <div class="mt-2 flex items-center justify-between gap-2 border-t border-border pt-3">
                        <span class="text-[12px] text-muted-foreground tabular-nums">Page {trail.length}</span>
                        <div class="flex gap-1.5">
                            <Button
                                variant="outline"
                                size="sm"
                                class="max-sm:h-11"
                                disabled={trail.length === 1}
                                onclick={() => !reading && read(trail.slice(0, -1))}
                            >
                                Previous
                            </Button>
                            <Button
                                variant="outline"
                                size="sm"
                                class="max-sm:h-11"
                                disabled={after === null}
                                onclick={() => !reading && after !== null && read([...trail, after])}
                            >
                                Next
                            </Button>
                        </div>
                    </div>
                {/if}
            </div>
        {/if}
    </div>
</section>

<Dialog.Root bind:open={deleting} onOpenChange={() => (refused = null)}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Delete this key?</Dialog.Title>
            <Dialog.Description>
                <span class="font-mono wrap-anywhere text-foreground">{key.name}</span> is gone for good, and {usedBy} can't
                read it any more.
            </Dialog.Description>
        </Dialog.Header>
        {#if refused}
            <DataTrouble trouble={refused} />
        {/if}
        <Dialog.Footer>
            <Button variant="ghost" onclick={() => (deleting = false)}>Keep it</Button>
            <Button variant="destructive" disabled={working} onclick={remove}>
                {working ? 'Deleting…' : 'Delete the key'}
            </Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
