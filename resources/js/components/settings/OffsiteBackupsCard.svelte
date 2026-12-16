<script module lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import type { S3Destination } from '@/components/settings/S3DestinationFields.svelte'

    export type OffsiteDestination = S3Destination & {
        frequency: 'daily' | 'hourly'
        last_run: string | null
        failing: number
    }
</script>

<script lang="ts">
    import FieldError from '@/components/FieldError.svelte'
    import PlanNote from '@/components/settings/PlanNote.svelte'
    import S3DestinationFields, { ALWAYS_KEPT, KEPT } from '@/components/settings/S3DestinationFields.svelte'
    import { Badge } from '@/components/ui/badge'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Label } from '@/components/ui/label'
    import { NativeSelect } from '@/components/ui/native-select'
    import { Form, router } from '@inertiajs/svelte'

    let {
        offsite = null,
        planNote = null,
        hourlyNote = null
    }: { offsite?: OffsiteDestination | null; planNote?: string | null; hourlyNote?: string | null } = $props()

    let editing = $state(false)
    let removing = $state(false)
    let working = $state(false)
    let pathStyle = $state(false)
    let frequency = $state<'daily' | 'hourly'>('daily')

    const endpointHost = $derived.by(() => {
        try {
            return offsite?.endpoint ? new URL(offsite.endpoint).host : null
        } catch {
            return offsite?.endpoint ?? null
        }
    })

    function edit() {
        pathStyle = offsite?.path_style ?? false
        frequency = offsite?.frequency ?? 'daily'
        editing = true
    }

    function remove() {
        working = true
        router.delete(route('settings.offsite-backups.destroy'), {
            preserveScroll: true,
            onFinish: () => ((working = false), (removing = false))
        })
    }
</script>

<div
    class="flex h-full flex-col rounded-xl border border-border bg-card px-5.5 py-5"
    data-testid="offsite-backups-card"
>
    <div class="mb-1 flex flex-wrap items-center gap-2.5">
        <h3 class="type-h3 m-0">Database backups to S3</h3>
        {#if offsite && !planNote}
            {#if offsite.failing > 0}
                <Badge variant="destructive">Failing</Badge>
            {:else}
                <Badge variant="success" dot>On</Badge>
            {/if}
        {/if}
    </div>
    <p class="mb-3 text-[12.5px] text-muted-foreground">
        {offsite?.frequency === 'hourly' ? 'Every hour' : 'Every night at 02:30'}, each MySQL, PostgreSQL and SQLite
        database goes from its server straight to your bucket. Coresmith never holds the dump.
    </p>
    {#if offsite}
        {#if planNote}
            <div class="mb-3"><PlanNote note={planNote} /></div>
        {/if}
        <div class="flex flex-col gap-1 border-t border-border pt-3">
            <span class="truncate font-mono text-[12.5px]">s3://{offsite.bucket}/{offsite.prefix ?? ''}</span>
            <span class="truncate font-mono text-[12.5px] text-muted-foreground"
                >{offsite.region}{endpointHost ? ` · ${endpointHost}` : ''}</span
            >
            <span class="text-[12.5px] text-muted-foreground"
                >{offsite.last_run ? `last run ${offsite.last_run}` : 'not run yet'}</span
            >
        </div>
        {#if !planNote}
            <p class="mt-3 mb-0 text-[12.5px] text-muted-foreground" data-testid="offsite-kept">
                {offsite.keep_days === null
                    ? 'Every backup stays in the bucket.'
                    : `Backups stay in the bucket for ${KEPT[offsite.keep_days] ?? `${offsite.keep_days} days`}. ${ALWAYS_KEPT}`}
            </p>
            {#if offsite.keep_days !== null && offsite.cleanup_error}
                <p
                    class="tint-warning mt-3 mb-0 rounded-lg border px-3.5 py-2.5 text-[12.5px] wrap-anywhere"
                    data-testid="offsite-cleanup-error"
                >
                    {offsite.cleanup_error}
                </p>
            {/if}
        {/if}
        <div class="mt-auto flex gap-2 pt-3">
            {#if !planNote}
                <Button variant="ghost" size="sm" onclick={edit}>Change</Button>
            {/if}
            <Button variant="ghost" size="sm" onclick={() => (removing = true)}>Remove</Button>
        </div>
    {:else if planNote}
        <PlanNote note={planNote} />
    {:else}
        <div class="mt-auto">
            <Button variant="outline" size="sm" onclick={edit}>Set up</Button>
        </div>
    {/if}
</div>

<Dialog.Root bind:open={editing}>
    <Dialog.Content class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
        <Form
            method="put"
            action={route('settings.offsite-backups.update')}
            options={{ preserveScroll: true }}
            onSuccess={() => (editing = false)}
        >
            {#snippet children({ errors, processing })}
                <Dialog.Header>
                    <Dialog.Title>Send databases to S3</Dialog.Title>
                    <Dialog.Description
                        >Use a bucket of its own, and an access key that reaches only that bucket. The key is sealed and
                        never shown again.</Dialog.Description
                    >
                </Dialog.Header>
                <div class="mt-4 flex flex-col gap-3">
                    {#if hourlyNote}
                        <div data-testid="offsite-nightly">
                            <p class="m-0 mb-1 text-[13px] font-medium">How often</p>
                            <p class="m-0 text-[13px]">Every night at 02:30</p>
                            <input type="hidden" name="frequency" value="daily" />
                            <div class="mt-1.5"><PlanNote note={hourlyNote} /></div>
                        </div>
                    {:else}
                        <div>
                            <Label for="offsite-frequency" class="mb-1.5">How often</Label>
                            <NativeSelect
                                id="offsite-frequency"
                                name="frequency"
                                bind:value={frequency}
                                aria-describedby="offsite-frequency-hint"
                                aria-invalid={errors.frequency ? true : undefined}
                                options={[
                                    { value: 'daily', label: 'Every night at 02:30' },
                                    { value: 'hourly', label: 'Every hour' }
                                ]}
                            />
                            <FieldError message={errors.frequency} />
                            <p id="offsite-frequency-hint" class="m-0 mt-1.5 text-[12px] text-muted-foreground">
                                Hourly backups fill the bucket fast, so choose how long to keep them below.
                            </p>
                        </div>
                    {/if}
                    <S3DestinationFields id="offsite" destination={offsite} {errors} bind:pathStyle />
                </div>
                <Dialog.Footer>
                    <Button variant="ghost" type="button" onclick={() => (editing = false)}>Cancel</Button>
                    <Button type="submit" disabled={processing}>Save</Button>
                </Dialog.Footer>
            {/snippet}
        </Form>
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root bind:open={removing}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Stop sending databases to S3?</Dialog.Title>
            <Dialog.Description>The backups already in the bucket stay there.</Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" onclick={() => (removing = false)}>Keep it</Button>
            <Button variant="destructive" disabled={working} onclick={remove}>Remove destination</Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
