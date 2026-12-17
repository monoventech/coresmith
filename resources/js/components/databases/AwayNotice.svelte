<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { OctagonAlert } from '@lucide/svelte'

    let {
        server,
        database,
        from
    }: {
        server: { name: string }
        database: { name: string }
        from: 'minute' | 'backup' | null
    } = $props()
</script>

<div
    class="tint-destructive mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 max-sm:items-start max-sm:px-3.5"
    role="alert"
    data-testid="server-away"
>
    <OctagonAlert class="size-4.5 shrink-0 text-destructive max-sm:size-4" />
    <span class="min-w-0 flex-1 text-[13.5px] max-sm:basis-[calc(100%-1.75rem)] max-sm:text-[12.5px]">
        <span class="font-semibold"><span class="whitespace-nowrap">{server.name}</span> isn't answering.</span>
        {#if from !== null}
            If it's gone, make {database.name} again on another server, from {from === 'minute'
                ? 'one of its last minutes'
                : 'its newest backup'}.
        {/if}
    </span>
    {#if from !== null}
        <a href="#backups" class="focus-ring quick-action h-8! px-3! text-[12.5px]! max-sm:ml-7 max-sm:h-11!"
            >Go to its backups</a
        >
    {/if}
</div>
