<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    let { text }: { text: string } = $props()

    const pieces = $derived(
        text
            .split('`')
            .map((part, index) => ({ code: index % 2 === 1, text: part }))
            .filter((part) => part.text !== '')
    )
</script>

{#each pieces as piece, index (index)}{#if piece.code}<code
            class="rounded-sm bg-muted px-1 py-px font-mono text-[12.5px] wrap-anywhere"
        >
            {piece.text}
        </code>{:else}{piece.text}{/if}{/each}
