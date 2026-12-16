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
    import { hideValues, showInWords, showValues } from '@/lib/hiddenValues'
    import { onDestroy } from 'svelte'

    let {
        ai,
        engine,
        limits,
        allowed,
        sql,
        answer,
        onwrite,
        onback
    }: {
        ai: AiButton
        engine: string
        limits: DataLimits
        allowed: boolean
        sql: string
        answer: AiSqlAnswer | null
        onwrite: (answer: AiSqlAnswer) => void
        onback: ((byKeyboard: boolean) => void) | null
    } = $props()

    const SILENT = "AI couldn't answer this time. Ask again in a minute."

    let words = $state('')
    let writing = $state(false)
    let error = $state<string | null>(null)
    let last = ''
    const left = new AbortController()

    const hidden = $derived(hideValues(sql, engine))
    const tooLong = $derived(hidden.sql.length > limits.written)

    async function write(event: SubmitEvent) {
        event.preventDefault()

        if (!ai.href || writing || words.trim() === '') {
            return
        }

        const { values, sql: shown } = tooLong ? { values: [], sql: '' } : hidden
        const asked = JSON.stringify([words.trim(), shown])

        writing = true
        error = null

        const reply = await answerTo(ai.href, { words: words.trim(), sql: shown, again: asked === last }, left.signal)

        if (left.signal.aborted) {
            return
        }

        writing = false

        if (reply.status !== 'done' || reply.answer === null) {
            error = reply.off?.message ?? reply.error ?? SILENT

            return
        }

        const written = reply.answer as AiSqlAnswer
        const whole = written.sql === null ? null : showValues(written.sql, values)

        last = asked

        if (written.sql !== null && whole === null) {
            error = SILENT

            return
        }

        onwrite({ ...written, sql: whole, says: showInWords(written.says, values) })
    }

    onDestroy(() => left.abort())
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
            The SQL below is too long for AI to read. It sees your words and your tables' names, columns and sizes,
            never their rows.
        {:else}
            For example: customers who ordered twice this month. AI sees your words, the SQL below, and your tables'
            names, columns and sizes, never their rows.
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
    {#if onback}
        <Button
            type="button"
            variant="outline"
            size="sm"
            class="mt-2 max-sm:h-11"
            onclick={(event) => onback(event.detail === 0)}>Put my SQL back</Button
        >
    {/if}
    <FieldError message={error} />
</form>
