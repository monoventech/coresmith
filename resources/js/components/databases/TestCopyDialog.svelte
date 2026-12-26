<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import FieldError from '@/components/FieldError.svelte'
    import RestorePlaceSelect from '@/components/databases/RestorePlaceSelect.svelte'
    import TestCopyColumns from '@/components/databases/TestCopyColumns.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import * as RadioGroup from '@/components/ui/radio-group'
    import type { HiddenColumn, RestorePlace, TestCopySource } from '@/lib/databases'
    import { firstPlace } from '@/lib/databases'
    import { cn } from '@/lib/utils'
    import { router } from '@inertiajs/svelte'
    import { untrack } from 'svelte'

    let {
        open = $bindable(false),
        database,
        copies,
        places
    }: {
        open?: boolean
        database: string
        copies: TestCopySource
        places: RestorePlace[]
    } = $props()

    let on = $state('')
    let from = $state('newest')
    let moment = $state('')
    let hides = $state<HiddenColumn[]>([])
    let ready = $state(false)
    let working = $state(false)
    let errors = $state<Record<string, string>>({})

    const elsewhere = $derived(on !== '' && on !== copies.server)
    const newest = $derived(elsewhere ? copies.newest.bucket : copies.newest.here)
    const sources = $derived([
        {
            value: 'newest',
            label: 'The newest backup',
            note:
                newest ??
                (elsewhere ? `${database} has no backup in your bucket yet.` : `${database} has no backup yet.`),
            disabled: newest === null
        },
        { value: 'now', label: 'A backup made now', note: `Coresmith backs up ${database} first.`, disabled: false },
        ...(copies.moment
            ? [{ value: 'moment', label: 'A moment', note: 'Any minute Coresmith has kept.', disabled: false }]
            : [])
    ])

    const hidesError = $derived(errors.hides ?? Object.entries(errors).find(([key]) => key.startsWith('hides.'))?.[1])

    $effect(() => {
        if (!open) {
            return
        }

        untrack(() => {
            on = firstPlace(places)
            from = newest === null ? 'now' : 'newest'
            moment = ''
            errors = {}
        })
    })

    $effect(() => {
        if (newest === null && untrack(() => from) === 'newest') {
            from = 'now'
        }
    })

    function send(event: SubmitEvent) {
        event.preventDefault()
        router.post(
            copies.store_href,
            { on: on === '' ? null : on, from, moment: from === 'moment' ? moment : null, hides },
            {
                onStart: () => (working = true),
                onError: (failed: Record<string, string>) => (errors = failed),
                onSuccess: () => (open = false),
                onFinish: () => (working = false)
            }
        )
    }
</script>

<Dialog.Root bind:open>
    <Dialog.Content class="max-h-[90dvh] overflow-y-auto" data-testid="test-copy-dialog">
        <form onsubmit={send}>
            <Dialog.Header>
                <Dialog.Title>Make a test copy of <span class="wrap-break-word">{database}</span></Dialog.Title>
                <Dialog.Description>
                    Coresmith copies {database} into a new database and hides the columns you pick before anyone can sign
                    in. Refresh it from {database} later to bring it up to date.
                </Dialog.Description>
            </Dialog.Header>

            <RestorePlaceSelect id="test-copy-on" {places} bind:value={on} error={errors.on} class="mt-4" />

            <fieldset class="m-0 mt-4 border-0 p-0">
                <legend class="mb-1.5 p-0 text-[13px] font-medium">From</legend>
                <RadioGroup.Root bind:value={from} aria-label="From" class="gap-2">
                    {#each sources as source (source.value)}
                        <label
                            class={cn(
                                'flex items-center gap-3 rounded-md border px-3.5 py-2.5',
                                source.disabled ? 'cursor-not-allowed opacity-70' : 'cursor-pointer hover:bg-muted',
                                from === source.value ? 'option-selected' : 'border-border'
                            )}
                        >
                            <RadioGroup.Item
                                value={source.value}
                                disabled={source.disabled}
                                aria-labelledby="test-copy-from-{source.value}"
                                aria-describedby="test-copy-from-{source.value}-note"
                            />
                            <span class="flex min-w-0 flex-col">
                                <span id="test-copy-from-{source.value}" class="text-[13.5px] font-medium">
                                    {source.label}
                                </span>
                                <span id="test-copy-from-{source.value}-note" class="text-[12px] text-muted-foreground">
                                    {source.note}
                                </span>
                            </span>
                        </label>
                    {/each}
                </RadioGroup.Root>
                <FieldError message={errors.from} />
            </fieldset>

            {#if from === 'moment'}
                <div class="mt-3">
                    <Label for="test-copy-moment" class="mb-1.5">Moment, in UTC</Label>
                    <Input
                        id="test-copy-moment"
                        type="datetime-local"
                        step="60"
                        bind:value={moment}
                        aria-invalid={errors.moment ? true : undefined}
                        class="w-56"
                    />
                    <FieldError message={errors.moment} />
                </div>
            {/if}

            {#if open}
                <TestCopyColumns
                    id="test-copy"
                    href={copies.columns_href}
                    {database}
                    onchange={(next) => (hides = next)}
                    onready={(next) => (ready = next)}
                    error={hidesError}
                />
            {/if}

            <Dialog.Footer class="mt-5">
                <Button type="button" variant="outline" onclick={() => (open = false)}>Cancel</Button>
                <Button type="submit" disabled={working || !ready || (from === 'moment' && moment === '')}>
                    Make the copy
                </Button>
            </Dialog.Footer>
        </form>
    </Dialog.Content>
</Dialog.Root>
