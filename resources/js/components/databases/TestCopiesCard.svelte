<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import TestCopyDialog from '@/components/databases/TestCopyDialog.svelte'
    import { Button } from '@/components/ui/button'
    import type { RestorePlace, TestCopySource } from '@/lib/databases'
    import { Link } from '@inertiajs/svelte'

    let {
        copies,
        database,
        places,
        newest,
        busy = false
    }: {
        copies: TestCopySource
        database: string
        places: RestorePlace[]
        newest: string | null
        busy?: boolean
    } = $props()

    let making = $state(false)

    function meta(copy: TestCopySource['copies'][number]): string {
        const hidden =
            copy.hides === 0 ? 'Hides nothing' : `Hides ${copy.hides} ${copy.hides === 1 ? 'column' : 'columns'}`
        const state = copy.state === 'running' ? 'Filling' : copy.state === 'failed' ? 'Failed' : copy.when

        return [copy.server === null ? null : `on ${copy.server}`, hidden, state].filter(Boolean).join(' · ')
    }
</script>

<div class="rounded-xl border border-border bg-card px-5.5 py-5" data-testid="test-copies-card">
    <h3 class="type-h3 m-0 mb-1">Test copies</h3>
    <p class="m-0 text-[12.5px] text-muted-foreground">
        A copy of {database} to test with, with personal data hidden. Refresh it from {database} whenever you need newer data.
    </p>

    {#if copies.copies.length > 0}
        <ul class="m-0 mt-3 flex list-none flex-col gap-2 p-0" data-testid="test-copies">
            {#each copies.copies as copy (copy.id)}
                <li class="flex min-w-0 flex-col">
                    <Link
                        href={copy.href}
                        class="focus-ring self-start rounded-sm font-mono text-[13px] text-primary-strong underline-offset-4 hover:underline max-sm:py-2"
                        >{copy.name}</Link
                    >
                    <span class="text-[12px] text-muted-foreground">{meta(copy)}</span>
                </li>
            {/each}
        </ul>
    {/if}

    {#if copies.refusal}
        <p class="m-0 mt-3 text-[12.5px] text-muted-foreground" data-testid="test-copies-refusal">{copies.refusal}</p>
    {:else}
        <Button variant="outline" size="sm" class="mt-3" disabled={busy} onclick={() => (making = true)}
            >Make a test copy</Button
        >
    {/if}
</div>

<TestCopyDialog bind:open={making} {database} {copies} {places} {newest} />
