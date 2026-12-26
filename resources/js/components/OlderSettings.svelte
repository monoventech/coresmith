<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { Button } from '@/components/ui/button'
    import type { AppSettings } from '@/lib/databases'
    import { some } from '@/lib/databases'
    import { cn } from '@/lib/utils'
    import { router } from '@inertiajs/svelte'

    let {
        apps,
        href,
        reload,
        what = 'settings',
        class: className
    }: {
        apps: { name: string; settings?: AppSettings | null; can_restart?: boolean }[]
        href: string | null
        reload: string[]
        what?: string
        class?: string
    } = $props()

    const SHOWN = 3

    let working = $state(false)

    const inState = (state: AppSettings['state']) => apps.filter((app) => app.settings?.state === state)
    const restarting = $derived(inState('restarting'))
    const older = $derived(inState('older'))
    const unsure = $derived(inState('unsure'))
    const failed = $derived(inState('failed'))
    const away = $derived.by(() => {
        const groups: { server: string; follows: boolean; names: string[] }[] = []

        for (const { name, settings } of inState('away')) {
            const server = settings?.server ?? ''
            const follows = settings?.follows === true
            const group = groups.find((each) => each.server === server && each.follows === follows)

            if (group) {
                group.names.push(name)
            } else {
                groups.push({ server, follows, names: [name] })
            }
        }

        return groups
    })
    const waiting = $derived([...older, ...unsure, ...failed])
    const busy = $derived(restarting.length > 0)
    const canRestart = $derived(href !== null && waiting.some((app) => app.can_restart !== false))

    $effect(() => {
        if (!busy) {
            return
        }

        const timer = setInterval(() => router.reload({ only: reload }), 3000)

        return () => clearInterval(timer)
    })

    function restart() {
        if (href !== null) {
            router.post(
                href,
                {},
                { preserveScroll: true, onStart: () => (working = true), onFinish: () => (working = false) }
            )
        }
    }
</script>

{#if busy}
    <p
        class={cn('tint-primary m-0 rounded-lg border px-3.5 py-2.5 text-[12.5px]', className)}
        role="status"
        data-testid="restarting-apps"
    >
        Restarting {some(restarting.map((app) => app.name))} with the new {what}.
    </p>
{/if}
{#if away.length > 0}
    <div
        class={cn(
            'tint-warning flex flex-col gap-1 rounded-lg border px-3.5 py-2.5 text-[12.5px] wrap-anywhere',
            className
        )}
        role="status"
        data-testid="away-settings"
    >
        {#each away as { server, follows, names } (`${server}:${follows}`)}
            <p class="m-0">
                {#if follows}
                    {server} isn't answering. {some(names)}
                    {names.length === 1 ? 'gets' : 'get'} the new {what} once it does, or when you move {names.length ===
                    1
                        ? 'it'
                        : 'them'} to another server.
                {:else}
                    {server} isn't answering, so {some(names)} can't have the new {what} yet.
                {/if}
            </p>
        {/each}
    </div>
{/if}
{#if waiting.length > 0}
    <div
        class={cn(
            'tint-warning flex flex-wrap items-center gap-x-4 gap-y-2.5 rounded-lg border px-3.5 py-2.5 text-[12.5px]',
            className
        )}
        role="status"
        data-testid="older-settings"
    >
        <div class="flex min-w-0 flex-1 basis-64 flex-col gap-1">
            {#if older.length > 0}
                <p class="m-0">
                    {some(older.map((app) => app.name))} still {older.length === 1 ? 'runs' : 'run'} with the older {what}.
                </p>
            {/if}
            {#if unsure.length > 0}
                <p class="m-0">
                    {some(unsure.map((app) => app.name))} may run with other {what}, because
                    {unsure.length === 1 ? 'its' : 'their'} last deploy or restart stopped partway.
                </p>
            {/if}
            {#each failed.slice(0, SHOWN) as app (app.name)}
                <p class="m-0 wrap-anywhere">{app.name} couldn't restart with the new {what}. {app.settings?.error}</p>
            {/each}
            {#if failed.length > SHOWN}
                <p class="m-0">{failed.length - SHOWN} more couldn't either.</p>
            {/if}
        </div>
        {#if canRestart}
            <Button
                variant="outline"
                size="sm"
                class="text-foreground max-sm:h-11"
                disabled={working}
                onclick={restart}
            >
                {failed.length === waiting.length ? 'Try again' : waiting.length === 1 ? 'Restart it' : 'Restart them'}
            </Button>
        {/if}
    </div>
{/if}
