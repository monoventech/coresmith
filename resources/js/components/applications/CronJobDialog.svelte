<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import AiUpgradeLink from '@/components/ai/AiUpgradeLink.svelte'
    import FieldError from '@/components/FieldError.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import { NativeSelect } from '@/components/ui/native-select'
    import { Textarea } from '@/components/ui/textarea'
    import type { AiCronAnswer, AiUpgrade } from '@/lib/ai'
    import { ask, follow } from '@/lib/ai'
    import type { CronJob, CronPresetKind, CronSend } from '@/lib/cron'
    import { clock, cronExpression, readClock, readMinute, RUNS, WEEKDAYS } from '@/lib/cron'
    import { router } from '@inertiajs/svelte'
    import { untrack } from 'svelte'

    type Errors = { command?: string; schedule?: string; minute?: string; time?: string; description?: string }

    let {
        open = $bindable(false),
        job,
        storeHref,
        example,
        zone = 'UTC',
        busy,
        send,
        aiHref = null,
        aiOff = null,
        aiUpgrade = null
    }: {
        open: boolean
        job: CronJob | null
        storeHref: string
        example: string
        zone?: string
        busy: boolean
        send: CronSend
        aiHref?: string | null
        aiOff?: string | null
        aiUpgrade?: AiUpgrade | null
    } = $props()

    let command = $state('')
    let kind = $state<CronPresetKind>('daily')
    let minute = $state<string | number | null>('0')
    let time = $state('03:00')
    let weekday = $state('1')
    let expression = $state('')
    let description = $state('')
    let errors = $state<Errors>({})
    let words = $state('')
    let writing = $state(false)
    let written = $state<string | null>(null)
    let wordsError = $state<string | null>(null)

    $effect(() => {
        if (open) {
            untrack(reset)
        }
    })

    function reset() {
        const preset = job?.preset ?? { kind: 'daily', minute: 0, hour: 3, weekday: 1 }

        command = job?.command ?? ''
        kind = preset.kind
        minute = String(preset.minute)
        time = clock(preset.hour, preset.minute)
        weekday = String(preset.weekday)
        expression = preset.kind === 'custom' ? (job?.schedule ?? '') : ''
        description = job?.description ?? ''
        errors = {}
        words = ''
        written = null
        wordsError = null
    }

    function runs(answer: AiCronAnswer): string {
        const format = new Intl.DateTimeFormat('en-GB', {
            weekday: 'short',
            day: 'numeric',
            month: 'short',
            hour: '2-digit',
            minute: '2-digit',
            hourCycle: 'h23',
            timeZone: answer.timezone
        })
        const times = answer.next.map((moment) => {
            const parts = Object.fromEntries(
                format.formatToParts(new Date(moment)).map((part) => [part.type, part.value])
            )

            return `${parts.weekday} ${parts.day} ${parts.month} ${parts.hour}:${parts.minute}`
        })

        return `Next runs: ${times.join(', ')} (${answer.timezone})`
    }

    async function write() {
        if (!aiHref || words.trim() === '' || writing) {
            return
        }

        writing = true
        written = null
        wordsError = null

        let state = await ask(aiHref, { words: words.trim() })

        if (state.status === 'pending' && state.id) {
            state = await new Promise((resolve) => {
                const stop = follow(state.id as string, (next) => {
                    if (next.status !== 'pending') {
                        stop()
                        resolve(next)
                    }
                })
            })
        }

        writing = false

        if (state.status === 'done' && state.answer) {
            const answer = state.answer as AiCronAnswer

            kind = 'custom'
            expression = answer.expression
            written = runs(answer)
            clear('schedule')
        } else {
            wordsError = state.off?.message ?? state.error ?? "AI couldn't answer this time. Ask again in a minute."
        }
    }

    function schedule(target: CronPresetKind): string | null {
        if (target === 'hourly') {
            const past = readMinute(minute)

            return past === null ? null : cronExpression('hourly', past, 0, 0, '')
        }

        if (target === 'daily' || target === 'weekly') {
            const at = readClock(time)

            return at === null ? null : cronExpression(target, at.minute, at.hour, Number(weekday), '')
        }

        return cronExpression(target, 0, 0, 0, expression)
    }

    function choose(event: Event) {
        const next = (event.currentTarget as HTMLSelectElement).value as CronPresetKind

        if (next === 'custom' && expression.trim() === '') {
            expression = schedule(kind) ?? ''
        }

        kind = next
        errors = { ...errors, schedule: undefined, minute: undefined, time: undefined }
    }

    function clear(field: keyof Errors) {
        errors = { ...errors, [field]: undefined }
    }

    function submit(event: SubmitEvent) {
        event.preventDefault()

        if (kind === 'hourly' && readMinute(minute) === null) {
            errors = { ...errors, minute: 'Pick a minute from 0 to 59.' }

            return
        }

        if ((kind === 'daily' || kind === 'weekly') && readClock(time) === null) {
            errors = { ...errors, time: 'Pick a time, like 03:00.' }

            return
        }

        const data = { schedule: schedule(kind) ?? '', command, description }
        const target = job

        send((finish) => {
            const options = {
                preserveScroll: true,
                onSuccess: () => (open = false),
                onError: (failed: Record<string, string>) =>
                    (errors = { command: failed.command, schedule: failed.schedule, description: failed.description }),
                onFinish: finish
            }

            if (target) {
                router.put(target.href, data, options)
            } else {
                router.post(storeHref, data, options)
            }
        })
    }
</script>

<Dialog.Root bind:open>
    <Dialog.Content>
        <form onsubmit={submit} novalidate>
            <Dialog.Header>
                <Dialog.Title>{job ? 'Edit cron job' : 'Add a cron job'}</Dialog.Title>
                <Dialog.Description
                    >It runs in the current release with the app's permissions and environment variables. Keep secrets
                    in those variables, not in the command.</Dialog.Description
                >
            </Dialog.Header>

            <div class="mt-4 flex flex-col gap-4">
                <div>
                    <Label for="cron-command" class="mb-1.5">Command</Label>
                    <Textarea
                        id="cron-command"
                        bind:value={command}
                        oninput={() => clear('command')}
                        rows={3}
                        class="font-mono text-[12.5px] leading-[1.7]"
                        placeholder={example}
                        aria-invalid={errors.command ? true : undefined}
                        spellcheck="false"
                    />
                    <FieldError message={errors.command} />
                </div>

                <div class="flex flex-col gap-3">
                    {#if aiHref || aiOff}
                        <div data-testid="cron-words">
                            <Label for="cron-words-input" class="mb-1.5">Describe when it runs</Label>
                            <div class="flex gap-2 max-sm:flex-col">
                                <Input
                                    id="cron-words-input"
                                    bind:value={words}
                                    maxlength={200}
                                    autocomplete="off"
                                    disabled={!aiHref}
                                    aria-describedby="cron-words-help"
                                    aria-invalid={wordsError ? true : undefined}
                                    onkeydown={(event) => {
                                        if (event.key === 'Enter') {
                                            event.preventDefault()
                                            void write()
                                        }
                                    }}
                                />
                                <Button
                                    type="button"
                                    variant="outline"
                                    class="shrink-0"
                                    disabled={!aiHref || writing || words.trim() === ''}
                                    aria-describedby={aiHref ? undefined : 'cron-words-help'}
                                    onclick={write}>{writing ? 'Writing…' : 'Write the schedule'}</Button
                                >
                            </div>
                            <p id="cron-words-help" class="mt-1.5 mb-0 text-[12px] text-pretty text-muted-foreground">
                                {aiHref ? 'For example: every weekday at 6am' : aiOff}
                                {#if !aiHref && aiUpgrade}<AiUpgradeLink upgrade={aiUpgrade} />.{/if}
                            </p>
                            {#if written}
                                <p class="mt-1.5 mb-0 text-[12px]" role="status" data-testid="cron-next-runs">
                                    {written}
                                </p>
                            {/if}
                            <FieldError message={wordsError} />
                        </div>
                    {/if}
                    <div>
                        <Label for="cron-runs" class="mb-1.5">Runs</Label>
                        <NativeSelect
                            id="cron-runs"
                            value={kind}
                            options={RUNS}
                            onchange={choose}
                            aria-invalid={errors.schedule && kind !== 'custom' ? true : undefined}
                        />
                    </div>

                    {#if kind === 'hourly'}
                        <div>
                            <Label for="cron-minute" class="mb-1.5">Minute past the hour</Label>
                            <Input
                                id="cron-minute"
                                type="number"
                                min="0"
                                max="59"
                                bind:value={minute}
                                oninput={() => clear('minute')}
                                aria-invalid={errors.minute ? true : undefined}
                            />
                            <FieldError message={errors.minute} />
                        </div>
                    {:else if kind === 'daily' || kind === 'weekly'}
                        <div class="grid grid-cols-2 gap-3 max-sm:grid-cols-1">
                            {#if kind === 'weekly'}
                                <div>
                                    <Label for="cron-day" class="mb-1.5">Day</Label>
                                    <NativeSelect id="cron-day" bind:value={weekday} options={WEEKDAYS} />
                                </div>
                            {/if}
                            <div>
                                <Label for="cron-time" class="mb-1.5">Time, {zone}</Label>
                                <Input
                                    id="cron-time"
                                    type="time"
                                    bind:value={time}
                                    oninput={() => clear('time')}
                                    aria-invalid={errors.time ? true : undefined}
                                />
                            </div>
                        </div>
                        <FieldError message={errors.time} />
                    {:else if kind === 'custom'}
                        <div>
                            <Label for="cron-expression" class="mb-1.5">Expression</Label>
                            <Input
                                id="cron-expression"
                                bind:value={expression}
                                oninput={() => clear('schedule')}
                                class="font-mono text-[13px]"
                                placeholder="*/5 * * * *"
                                autocomplete="off"
                                spellcheck="false"
                                aria-describedby="cron-expression-help"
                                aria-invalid={errors.schedule ? true : undefined}
                            />
                            <p id="cron-expression-help" class="mt-1.5 text-[12px] text-muted-foreground">
                                Minute, hour, day of the month, month and day of the week. <span class="font-mono"
                                    >*/5 * * * *</span
                                > runs every 5 minutes.
                            </p>
                        </div>
                    {/if}

                    <FieldError message={errors.schedule} />
                </div>

                <div>
                    <Label for="cron-description" class="mb-1.5">Description</Label>
                    <Input
                        id="cron-description"
                        bind:value={description}
                        oninput={() => clear('description')}
                        maxlength={80}
                        placeholder="Nightly backup"
                        autocomplete="off"
                        aria-describedby="cron-description-help"
                        aria-invalid={errors.description ? true : undefined}
                    />
                    <p id="cron-description-help" class="mt-1.5 text-[12px] text-muted-foreground">
                        Optional. Shown in the list instead of the command.
                    </p>
                    <FieldError message={errors.description} />
                </div>
            </div>

            <Dialog.Footer>
                <Button variant="ghost" type="button" onclick={() => (open = false)}>Cancel</Button>
                <Button type="submit" disabled={busy}>{job ? 'Save' : 'Add job'}</Button>
            </Dialog.Footer>
        </form>
    </Dialog.Content>
</Dialog.Root>
