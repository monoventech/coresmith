<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import StopApps from '@/components/databases/StopApps.svelte'
    import TestCopyColumns from '@/components/databases/TestCopyColumns.svelte'
    import FieldError from '@/components/FieldError.svelte'
    import TypeToConfirm from '@/components/TypeToConfirm.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import * as RadioGroup from '@/components/ui/radio-group'
    import { Spinner } from '@/components/ui/spinner'
    import type { HiddenColumn, RestoreApp, RestoreState, TestCopyOf } from '@/lib/databases'
    import { appsToStop, restoreStep, some } from '@/lib/databases'
    import { cn } from '@/lib/utils'
    import { Link, router } from '@inertiajs/svelte'
    import { untrack } from 'svelte'

    let {
        copy,
        restore = null,
        database,
        apps = []
    }: {
        copy: TestCopyOf
        restore?: RestoreState | null
        database: string
        apps?: RestoreApp[]
    } = $props()

    let asking = $state(false)
    let from = $state('newest')
    let changing = $state(false)
    let hides = $state<HiddenColumn[]>([])
    let ready = $state(false)
    let stop = $state<string[]>([])
    let typed = $state('')
    let working = $state(false)
    let errors = $state<Record<string, string>>({})

    const source = $derived(copy.source?.name ?? copy.source_name)
    const running = $derived(restore?.state === 'running')
    const hidden = $derived(
        copy.hides.length === 0
            ? `It hides nothing, so it holds the same data as ${source}.`
            : `It hides ${some(copy.hides.map((hide) => hide.label))}.`
    )
    const hidesError = $derived(errors.hides ?? Object.entries(errors).find(([key]) => key.startsWith('hides.'))?.[1])

    $effect(() => {
        if (!asking) {
            return
        }

        untrack(() => {
            from = 'newest'
            changing = false
            stop = appsToStop(apps)
            typed = ''
            errors = {}
        })
    })

    function send(event: SubmitEvent) {
        event.preventDefault()

        if (copy.refresh_href === null) {
            return
        }

        router.post(
            copy.refresh_href,
            { from, name: typed, stop, ...(changing ? { hides } : {}) },
            {
                preserveScroll: true,
                onStart: () => (working = true),
                onError: (failed: Record<string, string>) => (errors = failed),
                onSuccess: () => (asking = false),
                onFinish: () => (working = false)
            }
        )
    }
</script>

<div class="mb-4 rounded-xl border border-border bg-card px-4.5 py-3.5 text-[13.5px]" data-testid="test-copy-notice">
    {#if running && restore}
        <p class="m-0 flex items-start gap-2" role="status">
            <Spinner role="presentation" aria-hidden="true" class="mt-0.5 size-4 shrink-0" />
            <span>
                <span class="font-medium">
                    {restore.step === 'queued' ? 'Waiting to start.' : `Filling ${database} from ${source}.`}
                </span>
                {restoreStep(restore.step, source, true)}
            </span>
        </p>
    {:else}
        {#if restore?.state === 'failed' && restore.error}
            <p class="tint-destructive m-0 mb-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="alert">
                {restore.error}
            </p>
        {/if}
        <p class="m-0">
            {#if copy.source?.href}
                A test copy of <Link
                    href={copy.source.href}
                    class="focus-ring rounded-sm font-mono text-primary-strong underline-offset-4 hover:underline max-sm:py-2"
                >
                    {source}
                </Link>.
            {:else if copy.source}
                A test copy of <span class="font-mono">{source}</span>.
            {:else}
                A test copy of <span class="font-mono">{source}</span>, which is gone, so it can't be refreshed.
            {/if}
            {copy.when ? `${copy.when}.` : ''}
            {hidden}
        </p>
        {#if copy.refusal}
            <p class="m-0 mt-2 text-[12.5px] text-muted-foreground">{copy.refusal}</p>
        {:else if copy.refresh_href}
            <Button variant="outline" size="sm" class="mt-3" onclick={() => (asking = true)}>
                Refresh from {source}
            </Button>
        {/if}
    {/if}
</div>

<Dialog.Root open={asking} onOpenChange={(open) => !open && (asking = false)}>
    <Dialog.Content class="max-h-[90dvh] overflow-y-auto" data-testid="test-copy-refresh">
        <form onsubmit={send}>
            <Dialog.Header>
                <Dialog.Title>Refresh <span class="wrap-break-word">{database}</span> from {source}?</Dialog.Title>
                <Dialog.Description>
                    Everything in {database} is replaced with {source}'s data, and the hidden columns are hidden again.
                    Its address, users and password stay the same.
                </Dialog.Description>
            </Dialog.Header>

            <fieldset class="m-0 mt-4 border-0 p-0">
                <legend class="mb-1.5 p-0 text-[13px] font-medium">From</legend>
                <RadioGroup.Root bind:value={from} aria-label="From" class="gap-2">
                    {#each [{ value: 'newest', label: `${source}'s newest backup` }, { value: 'now', label: `A backup of ${source} made now` }] as option (option.value)}
                        <label
                            class={cn(
                                'flex cursor-pointer items-center gap-3 rounded-md border px-3.5 py-2.5 hover:bg-muted',
                                from === option.value ? 'option-selected' : 'border-border'
                            )}
                        >
                            <RadioGroup.Item value={option.value} aria-labelledby="test-copy-refresh-{option.value}" />
                            <span id="test-copy-refresh-{option.value}" class="text-[13.5px] font-medium">
                                {option.label}
                            </span>
                        </label>
                    {/each}
                </RadioGroup.Root>
                <FieldError message={errors.from} />
            </fieldset>

            {#if copy.columns_href}
                {#if changing}
                    <TestCopyColumns
                        id="test-copy-refresh"
                        href={copy.columns_href}
                        database={source}
                        initial={copy.hides}
                        onchange={(next) => (hides = next)}
                        onready={(next) => (ready = next)}
                        error={hidesError}
                    />
                {:else}
                    <p class="m-0 mt-4 text-[12.5px]">
                        {hidden}
                        <Button variant="link" class="text-[12.5px] max-sm:min-h-11" onclick={() => (changing = true)}>
                            Change the hidden columns
                        </Button>
                    </p>
                {/if}
            {/if}

            <StopApps id="test-copy-refresh" legend="Stop while it refreshes:" {apps} bind:stop {errors} />

            <div class="mt-4">
                <TypeToConfirm
                    id="test-copy-refresh-confirm"
                    expected={database}
                    label="Type {database} to confirm"
                    error={errors.name}
                    bind:value={typed}
                />
            </div>

            <Dialog.Footer class="mt-5">
                <Button type="button" variant="outline" onclick={() => (asking = false)}>Cancel</Button>
                <Button type="submit" disabled={working || typed !== database || (changing && !ready)}>
                    Refresh {database}
                </Button>
            </Dialog.Footer>
        </form>
    </Dialog.Content>
</Dialog.Root>
