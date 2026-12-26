<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import CodeText from '@/components/CodeText.svelte'
    import { Button } from '@/components/ui/button'
    import type { AiQueryAnswer, AiState } from '@/lib/ai'

    let { state: current, onAgain }: { state: AiState; onAgain: () => void } = $props()

    let copied = $state(false)
    const answer = $derived(current.status === 'done' ? (current.answer as AiQueryAnswer) : null)

    async function copy(index: string) {
        await navigator.clipboard.writeText(index)
        copied = true
    }
</script>

<div
    class="mt-3 border-t border-border pt-3 text-[13px]"
    data-testid="query-answer"
    aria-busy={current.status === 'pending'}
>
    {#if current.status === 'pending'}
        <p class="m-0 text-muted-foreground" role="status">Reading the tables it uses and asking AI…</p>
    {:else if answer}
        <p class="m-0 max-w-[80ch] leading-[1.6]"><CodeText text={answer.cause} /></p>
        <ol class="mt-2 mb-0 flex max-w-[80ch] list-decimal flex-col gap-1 pl-5 leading-[1.6]">
            {#each answer.steps as step, index (index)}
                <li><CodeText text={step} /></li>
            {/each}
        </ol>
        {#if answer.index}
            <pre
                class="terminal mt-3 mb-0 text-[12px] wrap-break-word whitespace-pre-wrap"
                data-testid="query-index">{answer.index}</pre>
            <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1.5">
                <Button variant="outline" size="sm" onclick={() => copy(answer.index ?? '')}>
                    {copied ? 'Copied' : 'Copy the index'}
                </Button>
                <span class="text-[12.5px] text-muted-foreground">
                    Add it in a migration, so every copy of the app gets it.
                </span>
            </div>
        {/if}
        <p class="mt-3 mb-0 text-[12px] text-muted-foreground">
            AI answer{current.model ? ` · ${current.model}` : ''}. Try it on a copy of the database first.
        </p>
    {:else}
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
            <p class="m-0 text-destructive-strong" role="alert">{current.off?.message ?? current.error}</p>
            {#if current.status !== 'off'}
                <Button variant="outline" size="sm" onclick={onAgain}>Ask again</Button>
            {/if}
        </div>
    {/if}
</div>
