<script module lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    export type RuntimeVersion = {
        runtime: string
        name: string
        version: string
        label: string
        status: { label: string; tone: 'success' | 'warning' | 'destructive' | 'default' }
        apps: { name: string; href: string }[]
        hidden: number
        kept: string[]
        remove_href: string | null
        newest: string | null
        moving: string[]
        staying: { name: string; source: string | null }[]
        update_href: string | null
    }

    export type Runtimes = {
        rows: RuntimeVersion[]
        update: { label: string; state: 'installing' | 'failed'; reason: string | null } | null
    }
</script>

<script lang="ts">
    import { Badge } from '@/components/ui/badge'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Link, router } from '@inertiajs/svelte'

    let { server, runtimes }: { server: string; runtimes: Runtimes } = $props()

    let confirming = $state<RuntimeVersion | null>(null)
    let updating = $state<RuntimeVersion | null>(null)
    let sending = $state(false)

    const installing = $derived(runtimes.update?.state === 'installing')

    $effect(() => {
        if (!installing) {
            return
        }

        const timer = setInterval(() => router.reload({ only: ['runtimes'] }), 5000)

        return () => clearInterval(timer)
    })

    function held(row: RuntimeVersion): string {
        if (row.staying.length === 0 || row.staying.length !== row.apps.length || row.hidden !== 0) {
            return `${row.newest} is out.`
        }

        return row.staying.every((app) => app.source !== null)
            ? `${row.newest} is out, but every app on it asks for exactly ${row.version}.`
            : `${row.newest} is out, but every app on it stays on ${row.version}.`
    }

    function unseen(count: number): string {
        return count === 1 ? "an app you can't see" : `${count} apps you can't see`
    }

    function list(names: string[]): string {
        return names.length <= 1 ? (names[0] ?? '') : `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`
    }

    function remove() {
        const row = confirming

        if (!row?.remove_href) {
            return
        }

        router.delete(row.remove_href, {
            preserveScroll: true,
            onStart: () => (sending = true),
            onFinish: () => ((sending = false), (confirming = null))
        })
    }

    function update() {
        const row = updating

        if (!row?.update_href) {
            return
        }

        router.post(
            row.update_href,
            {},
            {
                preserveScroll: true,
                onStart: () => (sending = true),
                onFinish: () => ((sending = false), (updating = null))
            }
        )
    }
</script>

<section
    class="mt-6 overflow-hidden rounded-xl border border-border bg-card"
    aria-labelledby="runtimes-heading"
    data-testid="runtimes-card"
>
    <div class="border-b border-border px-5.5 py-4 max-sm:px-4">
        <h2 id="runtimes-heading" class="type-h3 m-0">Runtimes on {server}</h2>
        <p class="m-0 mt-1 text-[12.5px] text-muted-foreground">
            Update a version here for all its apps at once, or from an app's page for just that app. A version stays
            while an app runs on it or keeps a release built on it.
        </p>
    </div>
    {#if runtimes.update}
        <p
            class="m-0 border-b border-border px-5.5 py-3 text-[13px] max-sm:px-4 {runtimes.update.state === 'failed'
                ? 'text-destructive-strong'
                : 'text-muted-foreground'}"
            role="status"
        >
            {runtimes.update.state === 'failed'
                ? `${runtimes.update.label} couldn't be installed${runtimes.update.reason ? `: ${runtimes.update.reason}` : '.'}`
                : `Installing ${runtimes.update.label}.`}
        </p>
    {/if}
    {#each runtimes.rows as row (`${row.runtime}@${row.version}`)}
        <div
            class="flex flex-wrap items-center gap-x-4 gap-y-2 border-b border-border px-5.5 py-3.5 last:border-b-0 max-sm:px-4"
            data-testid="runtime-version"
        >
            <span class="min-w-32 font-mono text-[13.5px] font-semibold">{row.label}</span>
            {#if row.status.label}
                <Badge variant={row.status.tone} dot>{row.status.label}</Badge>
            {/if}
            <span class="min-w-0 flex-1 basis-64 text-[13px] text-muted-foreground">
                {#if row.apps.length > 0}
                    Used by {#each row.apps as app, index (app.href)}{index === 0
                            ? ''
                            : index === row.apps.length - 1 && row.hidden === 0
                              ? ' and '
                              : ', '}<Link
                            href={app.href}
                            class="focus-ring rounded-sm font-mono text-foreground underline-offset-4 hover:underline"
                        >
                            {app.name}
                        </Link>{/each}{row.hidden > 0 ? ` and ${unseen(row.hidden)}` : ''}
                {:else if row.hidden > 0}
                    Used by {unseen(row.hidden)}
                {:else if row.kept.length > 0}
                    No app runs on it, but {row.kept.length === 1 ? 'a kept release of' : 'kept releases of'}
                    <span class="font-mono text-foreground">{list(row.kept)}</span>
                    {row.kept.length === 1 ? 'was' : 'were'} built on it, so it stays until
                    {row.kept.length === 1 ? 'that release is' : 'those releases are'} gone.
                {:else}
                    No app uses it.
                {/if}
            </span>
            {#if row.update_href}
                <Button
                    variant="outline"
                    size="sm"
                    class="max-sm:min-h-11"
                    disabled={installing}
                    aria-label="Update to {row.newest}, from {row.label}"
                    onclick={() => (updating = row)}
                >
                    Update to {row.newest}
                </Button>
            {:else if row.newest}
                <span class="text-[12.5px] text-muted-foreground" data-testid="runtime-held">{held(row)}</span>
            {/if}
            {#if row.remove_href}
                <Button variant="outline" size="sm" class="max-sm:min-h-11" onclick={() => (confirming = row)}>
                    Remove<span class="sr-only"> {row.label}</span>
                </Button>
            {/if}
        </div>
    {/each}
</section>

<Dialog.Root open={updating !== null} onOpenChange={(open) => !open && !sending && (updating = null)}>
    <Dialog.Content>
        {#if updating}
            <Dialog.Header>
                <Dialog.Title>Update {updating.label} to {updating.newest}?</Dialog.Title>
                <Dialog.Description>
                    Coresmith installs {updating.name}
                    {updating.newest} on <span class="whitespace-nowrap">{server}</span>, beside {updating.version},
                    then deploys {#each updating.moving as name, index (index)}{index === 0
                            ? ''
                            : index === updating.moving.length - 1
                              ? ' and '
                              : ', '}<span class="whitespace-nowrap">{name}</span>{/each} on it. If a deploy fails, that app
                    keeps serving the release that's live now.
                </Dialog.Description>
            </Dialog.Header>
            <div class="mt-4 flex flex-col gap-3 text-[13px] text-muted-foreground">
                {#each updating.staying as app, index (index)}
                    <p class="m-0">
                        {#if app.source}
                            <span class="whitespace-nowrap">{app.name}</span> stays on {updating.version}, because its
                            <span class="font-mono whitespace-nowrap">{app.source}</span> asks for exactly that version.
                        {:else}
                            <span class="whitespace-nowrap">{app.name}</span> stays on {updating.version}, which was
                            picked for it on its own page.
                        {/if}
                    </p>
                {/each}
                <p class="m-0">
                    Each app deploys the latest commit on its branch, so anything not live yet goes out too.
                </p>
            </div>
            <Dialog.Footer>
                <Button variant="ghost" type="button" disabled={sending} onclick={() => (updating = null)}>
                    Cancel
                </Button>
                <Button type="button" disabled={sending} onclick={update}>Update and deploy</Button>
            </Dialog.Footer>
        {/if}
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root open={confirming !== null} onOpenChange={(open) => !open && !sending && (confirming = null)}>
    <Dialog.Content>
        {#if confirming}
            <Dialog.Header>
                <Dialog.Title>Remove {confirming.label} from {server}?</Dialog.Title>
                <Dialog.Description>
                    No app runs on it and no kept release needs it, so Coresmith deletes its files from {server}. If an
                    app asks for it again, the next deploy installs it again.
                </Dialog.Description>
            </Dialog.Header>
            <Dialog.Footer>
                <Button variant="ghost" type="button" disabled={sending} onclick={() => (confirming = null)}>
                    Cancel
                </Button>
                <Button variant="destructive" type="button" disabled={sending} onclick={remove}>Remove</Button>
            </Dialog.Footer>
        {/if}
    </Dialog.Content>
</Dialog.Root>
