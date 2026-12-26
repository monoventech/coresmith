<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { Button } from '@/components/ui/button'
    import type { RedisKey } from '@/lib/redisKeys'
    import { expiry, kindLabel } from '@/lib/redisKeys'
    import { cn } from '@/lib/utils'

    let {
        keys,
        chosen,
        page,
        more,
        reading,
        onchoose,
        onprevious,
        onnext
    }: {
        keys: RedisKey[]
        chosen: string | null
        page: number
        more: boolean
        reading: boolean
        onchoose: (key: RedisKey) => void
        onprevious: () => void
        onnext: () => void
    } = $props()
</script>

<div class="rounded-xl border border-border bg-card p-3" data-testid="key-list">
    <ul class={cn('m-0 list-none p-0 transition-opacity duration-(--dur-fast)', reading && 'opacity-60')}>
        {#each keys as key (key.id)}
            <li>
                <button
                    type="button"
                    aria-current={key.id === chosen ? 'true' : undefined}
                    class={cn(
                        'focus-ring flex min-h-11 w-full cursor-pointer flex-col justify-center rounded-md px-2.5 py-1.5 text-left transition-colors duration-(--dur-fast)',
                        key.id === chosen ? 'bg-accent text-accent-foreground' : 'hover:bg-accent/60'
                    )}
                    onclick={() => onchoose(key)}
                >
                    <span class="block w-full truncate font-mono text-[12.5px]" title={key.name}>{key.name}</span>
                    <span class="block w-full truncate text-[12px] text-muted-foreground">
                        {[kindLabel(key.kind), key.size, expiry(key.expires)].filter(Boolean).join(' · ')}
                    </span>
                </button>
            </li>
        {/each}
    </ul>
    {#if page > 1 || more}
        <div class="mt-2 flex items-center justify-between gap-2 border-t border-border pt-2 pl-2.5">
            <span class="text-[12px] text-muted-foreground tabular-nums">Page {page}</span>
            <div class="flex gap-1.5">
                <Button
                    variant="outline"
                    size="sm"
                    class="max-lg:h-11"
                    disabled={page === 1}
                    onclick={() => !reading && onprevious()}
                >
                    Previous
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    class="max-lg:h-11"
                    disabled={!more}
                    onclick={() => !reading && onnext()}
                >
                    Next
                </Button>
            </div>
        </div>
    {/if}
</div>
