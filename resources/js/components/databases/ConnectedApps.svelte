<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import ConnectAppDialog from '@/components/databases/ConnectAppDialog.svelte'
    import OlderSettings from '@/components/OlderSettings.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import type { ConnectedApp } from '@/lib/databases'
    import { Link, router } from '@inertiajs/svelte'

    let {
        connected,
        hidden,
        connectHref,
        restartHref,
        database,
        password,
        tablesHref,
        unavailable
    }: {
        connected: ConnectedApp[]
        hidden: number
        connectHref: string | null
        restartHref: string
        database: string
        password: boolean
        tablesHref: string | null
        unavailable: boolean
    } = $props()

    const SHOWN = 5

    let all = $state(false)
    let connecting = $state(false)
    let leaving = $state<ConnectedApp | null>(null)
    let working = $state(false)
    let heading = $state<HTMLElement | null>(null)

    const shown = $derived(all ? connected : connected.slice(0, SHOWN))
    const unlinked = $derived(connected.filter((app) => app.link?.state === 'failed'))

    const running = { onStart: () => (working = true), onFinish: () => (working = false) }

    function relink(href: string) {
        router.post(href, {}, { preserveScroll: true, ...running })
    }

    function disconnect() {
        if (leaving?.disconnect_href) {
            router.delete(leaving.disconnect_href, {
                preserveScroll: true,
                onStart: () => (working = true),
                onFinish: () => ((working = false), (leaving = null)),
                onSuccess: () => heading?.focus()
            })
        }
    }
</script>

<div class="mt-4 border-t border-border pt-3.5" data-testid="connected-apps">
    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
        <h4 bind:this={heading} tabindex="-1" class="focus-ring type-caption m-0 rounded-sm text-muted-foreground">
            Connected apps
        </h4>
        {#if connectHref}
            <Button
                variant="outline"
                size="sm"
                class="max-sm:h-11"
                disabled={unavailable}
                onclick={() => (connecting = true)}
            >
                Connect an app
            </Button>
        {/if}
    </div>
    {#if connected.length === 0}
        <p class="m-0 mt-1.5 text-[12.5px] text-muted-foreground">
            {hidden === 0
                ? 'None yet. Coresmith fills in the variables of the app you connect.'
                : hidden === 1
                  ? "An app you can't see uses it."
                  : `${hidden} apps you can't see use it.`}
        </p>
    {:else}
        <ul class="m-0 mt-1.5 flex list-none flex-col p-0">
            {#each shown as app (app.href)}
                <li class="flex min-h-9 items-center justify-between gap-3 max-sm:min-h-11">
                    <span class="min-w-0 truncate text-[12.5px]">
                        <Link
                            href={app.href}
                            class="focus-ring rounded-sm font-mono text-primary-strong underline-offset-4 hover:underline max-sm:py-3.5"
                        >
                            {app.name}
                        </Link>{#if app.server}<span class="text-muted-foreground">
                                &nbsp;on {app.server}{app.link?.state === 'linking' ? ', linking…' : ''}
                            </span>{/if}{#if app.left}<span class="text-muted-foreground">
                                &nbsp;runs with it until it restarts or deploys
                            </span>{/if}
                    </span>
                    {#if app.disconnect_href}
                        <Button
                            variant="ghost"
                            size="sm"
                            class="-mr-3 text-muted-foreground max-sm:h-11"
                            aria-label="Disconnect {app.name}"
                            disabled={working}
                            onclick={() => (leaving = app)}
                        >
                            Disconnect
                        </Button>
                    {/if}
                </li>
            {/each}
        </ul>
        {#if connected.length > SHOWN}
            <Button variant="ghost" size="sm" class="-ml-3 max-sm:h-11" onclick={() => (all = !all)}>
                {all ? 'Show fewer' : `Show all ${connected.length}`}
            </Button>
        {/if}
        <OlderSettings apps={connected} href={restartHref} reload={['connected', 'pool']} class="mt-2.5" />
        {#each unlinked as app (app.href)}
            <div
                class="tint-warning mt-2.5 rounded-lg border px-3.5 py-3 text-[12.5px]"
                role="status"
                data-testid="link-failed"
            >
                <p class="m-0">{app.link?.error}</p>
                {#if app.link?.retry}
                    {const retryHref = $derived(app.link.retry)}
                    <Button
                        variant="outline"
                        size="sm"
                        class="mt-2.5 max-sm:h-11"
                        disabled={working}
                        onclick={() => relink(retryHref)}
                    >
                        Try again
                    </Button>
                {/if}
            </div>
        {/each}
        {#if hidden > 0}
            <p class="m-0 mt-1.5 text-[12px] text-muted-foreground">
                {hidden === 1 ? "An app you can't see uses it too." : `${hidden} apps you can't see use it too.`}
            </p>
        {/if}
        {#if password}
            <p class="mt-1.5 text-[12px] text-muted-foreground">
                Their variables hold its password, so anyone who can edit their variables can read it.
            </p>
        {/if}
    {/if}
</div>

{#if connectHref}
    <ConnectAppDialog bind:open={connecting} href={connectHref} {database} {password} {tablesHref} />
{/if}

<Dialog.Root open={leaving !== null} onOpenChange={(open) => !open && (leaving = null)}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Disconnect {leaving?.name}?</Dialog.Title>
            <Dialog.Description>
                Its variables stay as they are, so it keeps using {database} until you change them. Coresmith stops updating
                them when the password or port changes.
            </Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" type="button" onclick={() => (leaving = null)}>Keep it</Button>
            <Button type="button" disabled={working} onclick={disconnect}>Disconnect</Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
