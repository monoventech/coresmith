<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import type { Trouble } from '@/lib/databaseData'
    import { cn } from '@/lib/utils'
    import type { Snippet } from 'svelte'

    let {
        trouble,
        hint = null,
        action,
        class: className
    }: { trouble: Trouble; hint?: string | null; action?: Snippet; class?: string } = $props()
</script>

<div
    class={cn('tint-destructive rounded-xl border px-4.5 py-3.5 max-sm:px-3.5', className)}
    role="alert"
    data-testid="data-trouble"
>
    <p class="m-0 text-[13.5px] font-medium">{trouble.text}</p>
    {#if hint}
        <p class="m-0 mt-1 text-[12.5px] text-muted-foreground">{hint}</p>
    {/if}
    {#if trouble.words}
        <pre
            class="m-0 mt-2 overflow-x-auto font-mono text-[12.5px] leading-[1.6] whitespace-pre-wrap"
            data-testid="data-trouble-words">{trouble.words}</pre>
    {/if}
    {#if action}
        <div class="mt-3">{@render action()}</div>
    {/if}
</div>
