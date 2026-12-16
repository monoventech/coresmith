<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import AiUpgradeLink from '@/components/ai/AiUpgradeLink.svelte'
    import CodeText from '@/components/CodeText.svelte'
    import FieldError from '@/components/FieldError.svelte'
    import { Button } from '@/components/ui/button'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import type { AiButton, AiSqlAnswer } from '@/lib/ai'
    import { answerTo } from '@/lib/ai'
    import type { DataLimits } from '@/lib/databaseData'

    let {
        ai,
        limits,
        allowed,
        sql = $bindable('')
    }: {
        ai: AiButton
        limits: DataLimits
        allowed: boolean
        sql?: string
    } = $props()

    let words = $state('')
    let writing = $state(false)
    let answer = $state<AiSqlAnswer | null>(null)
    let replaced = $state<string | null>(null)
    let error = $state<string | null>(null)

    const tooLong = $derived(sql.trim().length > limits.written)

    async function write(event: SubmitEvent) {
        event.preventDefault()

        if (!ai.href || writing || words.trim() === '') {
            return
        }

        writing = true
        answer = null
        replaced = null
        error = null

        const reply = await answerTo(ai.href, { words: words.trim(), sql: tooLong ? '' : sql.trim() })
        writing = false

        if (reply.status !== 'done' || reply.answer === null) {
            error = reply.off?.message ?? reply.error ?? "AI couldn't answer this time. Ask again in a minute."

            return
        }

        answer = reply.answer as AiSqlAnswer

        if (answer.sql !== null) {
            replaced = sql.trim() === '' ? null : sql
            sql = answer.sql
        }
    }

    function putBack() {
        sql = replaced ?? sql
        replaced = null
        answer = null
    }
</script>

<form class="mb-4" onsubmit={write} data-testid="sql-words">
    <Label for="sql-words-input" class="mb-1.5">Describe what you want</Label>
    <div class="flex gap-2 max-sm:flex-col">
        <Input
            id="sql-words-input"
            class="max-sm:h-11"
            bind:value={words}
            maxlength={limits.words}
            autocomplete="off"
            disabled={!ai.href}
            aria-describedby="sql-words-help"
            aria-invalid={error ? true : undefined}
        />
        <Button
            type="submit"
            variant="outline"
            class="shrink-0 max-sm:h-11"
            disabled={!ai.href || writing || words.trim() === ''}
            aria-describedby={ai.href ? undefined : 'sql-words-help'}>{writing ? 'Writing…' : 'Write the SQL'}</Button
        >
    </div>
    <p id="sql-words-help" class="mt-1.5 mb-0 text-[12.5px] text-pretty text-muted-foreground">
        {#if !ai.href}
            {ai.off}
            {#if ai.upgrade}<AiUpgradeLink upgrade={ai.upgrade} />.{/if}
        {:else if tooLong}
            The SQL below is too long for AI to read. It sees your words and the names of your tables and columns, never
            your rows.
        {:else}
            For example: customers who ordered twice this month. AI sees your words, the SQL below and the names of your
            tables and columns, never your rows.
        {/if}
    </p>
    <div role="status">
        {#if writing}
            <p class="sr-only">Writing the SQL…</p>
        {:else if answer}
            <div class="mt-3 text-[13.5px] leading-[1.6]" data-testid="sql-says">
                <p class="m-0 max-w-[80ch]">
                    <CodeText text={answer.says} />
                    {answer.changes && !allowed ? 'It changes data, so tick Allow changes before you run it.' : ''}
                </p>
                {#if answer.sql !== null}
                    <p class="m-0 mt-0.5 text-[12.5px] text-muted-foreground">
                        Written by AI. Check it before you run it.
                    </p>
                {/if}
            </div>
        {/if}
    </div>
    {#if replaced !== null}
        <Button type="button" variant="outline" size="sm" class="mt-2 max-sm:h-11" onclick={putBack}
            >Put my SQL back</Button
        >
    {/if}
    <FieldError message={error} />
</form>
