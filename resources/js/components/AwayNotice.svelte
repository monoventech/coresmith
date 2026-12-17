<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { OctagonAlert } from '@lucide/svelte'
    import type { Snippet } from 'svelte'

    let { server, advice = null, action }: { server: string; advice?: string | null; action?: Snippet } = $props()
</script>

<div
    class="tint-destructive mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 max-sm:items-start max-sm:px-3.5"
    role="alert"
    data-testid="server-away"
>
    <OctagonAlert class="size-4.5 shrink-0 text-destructive max-sm:size-4" />
    <span class="min-w-0 flex-1 text-[13.5px] max-sm:basis-[calc(100%-1.75rem)] max-sm:text-[12.5px]">
        <span class="font-semibold"><span class="whitespace-nowrap">{server}</span> isn't answering.</span>
        {advice}
    </span>
    {@render action?.()}
</div>
