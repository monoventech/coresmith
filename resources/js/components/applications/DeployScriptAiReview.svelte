<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import AiUpgradeLink from '@/components/ai/AiUpgradeLink.svelte'
    import CodeText from '@/components/CodeText.svelte'
    import { Button } from '@/components/ui/button'
    import type { AiDeployScriptAnswer, AiState, AiUpgrade } from '@/lib/ai'
    import { ask, follow, rate } from '@/lib/ai'
    import { lineDiff } from '@/lib/lineDiff'
    import { onDestroy } from 'svelte'

    let {
        href,
        off = null,
        upgrade = null,
        draft,
        onUse
    }: {
        href: string | null
        off?: string | null
        upgrade?: AiUpgrade | null
        draft: string
        onUse: (script: string) => void
    } = $props()

    let asked = $state<string | null>(null)
    let current = $state<AiState | null>(null)
    let working = $state(false)
    let used = $state(false)
    let rating = $state<'up' | 'down' | null>(null)
    let stop: (() => void) | null = null

    const answer = $derived(
        current?.status === 'done' && asked === draft ? (current.answer as AiDeployScriptAnswer | null) : null
    )
    const failure = $derived(
        current !== null && current.status !== 'done' && current.status !== 'pending'
            ? (current.off?.message ?? current.error ?? "AI couldn't answer this time. Ask again in a minute.")
            : null
    )
    const diff = $derived(answer?.script && asked !== null ? lineDiff(asked, answer.script) : [])

    onDestroy(() => stop?.())

    async function improve() {
        if (href === null || working || draft.trim() === '') {
            return
        }

        stop?.()
        working = true
        used = false
        rating = null
        asked = draft
        current = null

        let state = await ask(href, { script: draft })

        if (state.status === 'pending' && state.id) {
            state = await new Promise<AiState>((resolve) => {
                stop = follow(state.id as string, (next) => {
                    if (next.status !== 'pending') {
                        stop?.()
                        stop = null
                        resolve(next)
                    }
                })
            })
        }

        current = state
        working = false
    }

    function use() {
        if (answer?.script) {
            onUse(answer.script)
            used = true
        }
    }

    async function choose(value: 'up' | 'down') {
        if (current?.id && rating === null) {
            rating = value
            rating = await rate(current.id, value)
        }
    }
</script>

<div class="mt-4 text-[12.5px]" data-testid="deploy-script-ai">
    {#if href}
        <Button
            variant="outline"
            size="sm"
            type="button"
            class="max-sm:w-full"
            disabled={working || draft.trim() === ''}
            onclick={improve}
        >
            Ask AI to improve it
        </Button>
    {:else if off}
        <Button
            variant="outline"
            size="sm"
            type="button"
            class="max-sm:w-full"
            disabled
            aria-describedby="deploy-script-ai-off"
        >
            Ask AI to improve it
        </Button>
        <p id="deploy-script-ai-off" class="m-0 mt-1.5 text-pretty text-muted-foreground">
            {off}
            {#if upgrade}<AiUpgradeLink {upgrade} />.{/if}
        </p>
    {/if}

    {#if working}
        <p class="m-0 mt-2 text-muted-foreground" role="status">AI is reading the script…</p>
    {:else if used}
        <p class="m-0 mt-2" role="status">The AI's script is in the editor. Check it, then save it.</p>
    {:else if failure}
        <p class="m-0 mt-2 text-destructive-strong" role="alert">{failure}</p>
    {:else if answer}
        <section
            class="mt-3 flex flex-col gap-3 rounded-lg border border-border bg-card px-4 py-3.5"
            aria-label="AI suggestion"
            data-testid="deploy-script-ai-answer"
        >
            <p class="m-0 text-[12px] font-medium text-muted-foreground">
                AI suggestion{current?.model ? ` · ${current.model}` : ''}
            </p>
            <p class="m-0 text-[13px] text-pretty"><CodeText text={answer.summary} /></p>
            {#if answer.same}
                <p class="m-0 text-muted-foreground">AI found nothing to change in this script.</p>
            {:else if answer.changes.length > 0}
                <ul class="m-0 flex list-none flex-col gap-1.5 p-0">
                    {#each answer.changes as change, index (index)}
                        <li>
                            <span class="font-medium">{change.line > 0 ? `Line ${change.line}:` : 'New line:'}</span>
                            <CodeText text={change.why} />
                        </li>
                    {/each}
                </ul>
            {/if}
            {#if answer.held}
                <p class="tint-warning m-0 rounded-md border px-3 py-2 text-pretty" role="status">{answer.held}</p>
            {/if}
            {#if answer.script}
                <!-- svelte-ignore a11y_no_noninteractive_tabindex -->
                <div
                    class="focus-ring max-h-[40vh] overflow-auto rounded-md border border-border py-2"
                    tabindex="0"
                    role="region"
                    aria-label="Changes AI suggests"
                    data-testid="deploy-script-ai-diff"
                >
                    <ol class="m-0 min-w-max list-none p-0 font-mono text-[12px] leading-[1.7]">
                        {#each diff as line, index (index)}
                            <li
                                class={line.kind === 'added'
                                    ? 'tint-success flex'
                                    : line.kind === 'removed'
                                      ? 'tint-destructive flex'
                                      : 'flex'}
                            >
                                <span
                                    class="w-7 shrink-0 text-center text-muted-foreground select-none"
                                    aria-hidden="true"
                                >
                                    {line.kind === 'added' ? '+' : line.kind === 'removed' ? '−' : ''}
                                </span>
                                {#if line.kind !== 'same'}<span class="sr-only">
                                        {line.kind === 'added' ? 'Added: ' : 'Removed: '}
                                    </span>{/if}<code class="pr-4 whitespace-pre">{line.text}</code>
                            </li>
                        {/each}
                    </ol>
                </div>
                <div>
                    <Button size="sm" type="button" class="max-sm:w-full" onclick={use}>Use this script</Button>
                </div>
            {/if}
            <div class="flex flex-wrap items-center gap-2.5 border-t border-border pt-3">
                <p class="m-0 basis-full text-muted-foreground">Written by AI. Check it before you use it.</p>
                {#if rating !== null}
                    <p class="m-0" role="status">Thanks.</p>
                {:else}
                    <span id="deploy-script-ai-helped">Did this help?</span>
                    <div class="flex gap-1.5" role="group" aria-labelledby="deploy-script-ai-helped">
                        <Button variant="outline" size="sm" type="button" onclick={() => choose('up')}>Yes</Button>
                        <Button variant="outline" size="sm" type="button" onclick={() => choose('down')}>No</Button>
                    </div>
                {/if}
            </div>
        </section>
    {/if}
</div>
