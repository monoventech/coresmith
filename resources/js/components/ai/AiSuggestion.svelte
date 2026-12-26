<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import AiUpgradeLink from '@/components/ai/AiUpgradeLink.svelte'
    import { Button } from '@/components/ui/button'
    import type { AiState, AiSuggestion, AiUpgrade } from '@/lib/ai'
    import { ask, follow } from '@/lib/ai'
    import { onDestroy } from 'svelte'

    let {
        url,
        off = null,
        upgrade = null,
        detection,
        field,
        onUse
    }: {
        url: string | null
        off?: string | null
        upgrade?: AiUpgrade | null
        detection: string
        field: string
        onUse: (value: string) => void
    } = $props()

    let current = $state<AiState | null>(null)
    let dismissed = $state(false)
    let stop: (() => void) | null = null

    const suggestion = $derived(
        current?.status === 'done'
            ? (((current.answer?.suggestions ?? []) as AiSuggestion[]).find((item) => item.field === field) ?? null)
            : null
    )

    async function suggest() {
        if (url === null) {
            return
        }

        current = {
            id: null,
            status: 'pending',
            answer: null,
            model: null,
            seconds: null,
            error: null,
            rating: null,
            off: null
        }
        const state = await ask(url, { detection, fields: [field] })

        current =
            state.status === 'off' ? { ...state, status: 'failed', error: state.off?.message ?? state.error } : state
        stop?.()
        stop = state.status === 'pending' && state.id ? follow(state.id, (next) => (current = next)) : null
    }

    onDestroy(() => stop?.())
</script>

{#if !dismissed}
    <div class="mt-2 text-[12.5px]" data-testid="ai-suggestion">
        {#if url === null}
            <button
                type="button"
                class="m-0 cursor-not-allowed rounded-sm bg-transparent p-0 font-medium text-primary-strong opacity-50"
                disabled
                aria-describedby="ai-off-{field}"
            >
                Ask AI to suggest one
            </button>
            <p id="ai-off-{field}" class="mt-0.5 mb-0 text-pretty text-muted-foreground">
                {off}
                {#if upgrade}<AiUpgradeLink {upgrade} />.{/if}
            </p>
        {:else if current === null}
            <button
                type="button"
                class="focus-ring min-h-11 cursor-pointer rounded-sm bg-transparent p-0 font-medium text-primary-strong underline-offset-2 hover:underline sm:min-h-0"
                onclick={suggest}
            >
                Ask AI to suggest one
            </button>
        {:else if current.status === 'pending'}
            <p class="m-0 text-muted-foreground" role="status">Asking AI…</p>
        {:else if suggestion}
            <p class="m-0" role="status">
                AI suggests <code class="rounded-sm bg-muted px-1 py-px font-mono text-[12px] wrap-anywhere">
                    {suggestion.value}
                </code>, from {suggestion.file}{suggestion.line ? `, line ${suggestion.line}` : ''}.
                <span class="text-muted-foreground">{suggestion.why}</span>
            </p>
            <div class="mt-1.5 flex gap-2">
                <Button size="sm" variant="outline" onclick={() => onUse(suggestion.value)}>Use it</Button>
                <Button size="sm" variant="ghost" onclick={() => (dismissed = true)}>Dismiss</Button>
            </div>
        {:else}
            <p class="m-0 text-muted-foreground" role="status">
                {current.status === 'done' ? "AI couldn't find a value for this in the repository." : current.error}
            </p>
        {/if}
    </div>
{/if}
