<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { Button } from '@/components/ui/button'
    import type { AiDeployAnswer, AiErrorsAnswer, AiState } from '@/lib/ai'
    import { rate } from '@/lib/ai'
    import { cn } from '@/lib/utils'
    import { onDestroy, tick } from 'svelte'

    let {
        state: current,
        kind = 'deploy',
        timezone = 'UTC',
        onAgain,
        onLine
    }: {
        state: AiState
        kind?: 'deploy' | 'errors'
        timezone?: string
        onAgain: () => void
        onLine?: (line: number) => void
    } = $props()

    let heading = $state<HTMLHeadingElement | null>(null)
    let slow = $state(false)
    let rating = $state<'up' | 'down' | null>(null)
    let thanked = $state(false)
    let timer: ReturnType<typeof setTimeout> | null = null
    let seen = ''

    const waiting = $derived(current.status === 'pending')
    const deploy = $derived(current.status === 'done' && kind === 'deploy' ? (current.answer as AiDeployAnswer) : null)
    const errors = $derived(current.status === 'done' && kind === 'errors' ? (current.answer as AiErrorsAnswer) : null)
    const title = $derived(current.status === 'done' && current.model ? `AI answer · ${current.model}` : 'AI answer')
    const reading = $derived(kind === 'deploy' ? 'Reading the log and asking AI.' : 'Reading the errors and asking AI.')
    const clock = $derived(new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: timezone }))

    $effect(() => {
        const key = `${current.id}:${current.status}`

        if (key === seen) {
            return
        }

        seen = key
        rating = current.rating
        thanked = false
        slow = false

        if (timer) {
            clearTimeout(timer)
        }

        if (current.status === 'pending') {
            timer = setTimeout(() => (slow = true), 20_000)
        } else if (current.status === 'done' || current.status === 'failed' || current.status === 'refused') {
            void tick().then(() => heading?.focus())
        }
    })

    onDestroy(() => {
        if (timer) {
            clearTimeout(timer)
        }
    })

    function pieces(text: string): Array<{ code: boolean; text: string }> {
        return text
            .split('`')
            .map((part, index) => ({ code: index % 2 === 1, text: part }))
            .filter((part) => part.text !== '')
    }

    async function choose(value: 'up' | 'down') {
        if (!current.id || rating !== null) {
            return
        }

        rating = value
        const saved = await rate(current.id, value)

        rating = saved
        thanked = saved !== null
    }
</script>

{#snippet text(value: string)}
    {#each pieces(value) as piece, index (index)}{#if piece.code}<code
                class="rounded-sm bg-muted px-1 py-px font-mono text-[12.5px] wrap-anywhere">{piece.text}</code
            >{:else}{piece.text}{/if}{/each}
{/snippet}

<section
    class={cn(
        'mb-5 flex flex-col gap-3.5 rounded-xl border border-border bg-card px-5.5 py-4.5 max-sm:mb-3.5 max-sm:px-4 max-sm:py-4',
        waiting && 'min-h-40'
    )}
    aria-labelledby="ai-answer-heading"
    aria-busy={waiting}
    data-testid="ai-answer"
>
    <div class="flex flex-wrap items-baseline gap-x-2.5 gap-y-1">
        <h2
            id="ai-answer-heading"
            bind:this={heading}
            tabindex="-1"
            class="type-h3 m-0 flex items-center gap-2 outline-none"
        >
            {#if waiting}
                <span class="status-dot-working size-2 rounded-full bg-primary" aria-hidden="true"></span>
            {/if}
            {title}
        </h2>
        {#if current.seconds !== null && current.status === 'done'}
            <span class="ml-auto font-mono text-[12px] text-muted-foreground">{current.seconds} s</span>
        {/if}
    </div>

    {#if waiting}
        <p class="m-0 text-[13.5px] text-muted-foreground" role="status" aria-atomic="true">
            {slow ? 'Still working. Long logs take a little longer.' : reading}
        </p>
        <div class="flex flex-col gap-2.5" aria-hidden="true">
            <span class="h-2.5 w-[78%] rounded-sm bg-muted"></span>
            <span class="h-2.5 w-[64%] rounded-sm bg-muted"></span>
            <span class="h-2.5 w-[41%] rounded-sm bg-muted"></span>
        </div>
    {:else if current.status === 'done' && deploy}
        <p class="m-0 max-w-[72ch] text-[14px] leading-[1.6] max-sm:text-[13.5px]" data-testid="ai-cause">
            {@render text(deploy.cause)}
        </p>
        <div>
            <h3 class="m-0 mb-1.5 text-[13px] font-semibold">To fix it</h3>
            <ol class="m-0 flex list-decimal flex-col gap-1 pl-5 text-[13.5px] leading-[1.6]" data-testid="ai-steps">
                {#each deploy.steps as step, index (index)}
                    <li>{@render text(step)}</li>
                {/each}
            </ol>
        </div>
        {#if deploy.evidence.length > 0}
            <div>
                <h3 class="m-0 mb-1.5 text-[13px] font-semibold">From the log</h3>
                <ul class="m-0 flex list-none flex-col gap-1 p-0">
                    {#each deploy.evidence as item (item.line)}
                        <li class="flex items-baseline gap-3 text-[12.5px] max-sm:flex-col max-sm:gap-0">
                            {#if onLine}
                                <button
                                    type="button"
                                    class="focus-ring min-h-11 cursor-pointer rounded-sm bg-transparent p-0 font-mono font-medium whitespace-nowrap text-primary-strong underline-offset-2 hover:underline sm:min-h-0"
                                    onclick={() => onLine?.(item.line)}
                                    data-testid="ai-evidence-line">line {item.line}</button
                                >
                            {:else}
                                <span class="font-mono whitespace-nowrap">line {item.line}</span>
                            {/if}
                            <span class="font-mono wrap-anywhere text-muted-foreground">{item.text}</span>
                        </li>
                    {/each}
                </ul>
            </div>
        {/if}
    {:else if current.status === 'done' && errors}
        {#if errors.range}
            <p class="m-0 text-[12.5px] text-muted-foreground" data-testid="ai-range">
                Errors from {clock.format(errors.range.from)} to {clock.format(errors.range.to)}
            </p>
        {/if}
        <ol class="m-0 flex list-none flex-col gap-4 p-0" data-testid="ai-issues">
            {#each errors.issues as issue (issue.group)}
                <li class="flex flex-col gap-1.5">
                    <h3 class="m-0 text-[13.5px] font-semibold">
                        {issue.title}
                        <span class="ml-1.5 font-mono text-[12px] font-normal text-muted-foreground"
                            >{issue.count === 1 ? 'once' : `${issue.count} times`}</span
                        >
                    </h3>
                    <p class="m-0 max-w-[72ch] text-[13.5px] leading-[1.6]">{@render text(issue.explanation)}</p>
                    <ol class="m-0 flex list-decimal flex-col gap-1 pl-5 text-[13.5px] leading-[1.6]">
                        {#each issue.steps as step, index (index)}
                            <li>{@render text(step)}</li>
                        {/each}
                    </ol>
                    {#if issue.setting}
                        <span
                            ><Button variant="outline" size="sm" href={issue.setting.href} class="max-sm:w-full"
                                >{issue.setting.label}</Button
                            ></span
                        >
                    {/if}
                </li>
            {/each}
        </ol>
    {:else}
        <p class="m-0 text-[13.5px]" role="status" data-testid="ai-error">{current.error}</p>
    {/if}

    {#if !waiting}
        <div class="flex flex-wrap items-center gap-2.5 border-t border-border pt-3 text-[12.5px]">
            {#if current.status === 'done'}
                <p class="m-0 basis-full text-muted-foreground">Written by AI. Check it before you act on it.</p>
                {#if thanked}
                    <p class="m-0" role="status">Thanks.</p>
                {:else}
                    <span id="ai-helped">Did this help?</span>
                    <div class="flex gap-1.5" role="group" aria-labelledby="ai-helped">
                        <Button
                            variant="outline"
                            size="sm"
                            aria-pressed={rating === 'up'}
                            disabled={rating !== null}
                            onclick={() => choose('up')}>Yes</Button
                        >
                        <Button
                            variant="outline"
                            size="sm"
                            aria-pressed={rating === 'down'}
                            disabled={rating !== null}
                            onclick={() => choose('down')}>No</Button
                        >
                    </div>
                {/if}
            {/if}
            <span class="ml-auto flex gap-2 max-sm:ml-0 max-sm:basis-full max-sm:flex-col">
                {#if deploy?.setting}
                    <Button variant="outline" size="sm" href={deploy.setting.href} class="max-sm:w-full"
                        >{deploy.setting.label}</Button
                    >
                {/if}
                <Button variant="ghost" size="sm" onclick={onAgain} class="max-sm:w-full">Ask again</Button>
            </span>
        </div>
    {/if}
</section>
