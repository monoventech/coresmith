<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { Spinner } from '@/components/ui/spinner'
    import type { DatabaseReplica } from '@/lib/databases'
    import { Link, router } from '@inertiajs/svelte'
    import { OctagonAlert } from '@lucide/svelte'

    let {
        replica,
        server,
        database,
        stopped = false,
        onSwitch
    }: {
        replica: DatabaseReplica
        server: { id: string; name: string }
        database: { id: string; name: string }
        stopped?: boolean
        onSwitch: () => void
    } = $props()

    let working = $state(false)

    const other = $derived(replica.on?.name ?? '')
    const step = $derived(
        {
            stopping: `Stopping ${replica.engine} on ${server.name}.`,
            switching: `${other} takes over.`,
            returning: `${other} becomes the replica.`,
            apps: 'Giving your apps the new address.'
        }[replica.switch?.step ?? ''] ?? 'Getting ready.'
    )
    const waiting = $derived(replica.apps.filter((app) => app.error === null))
    const failed = $derived(replica.apps.filter((app) => app.error !== null))

    function renew() {
        router.post(
            route('servers.databases.replica.apps', [server.id, database.id]),
            {},
            { preserveScroll: true, onStart: () => (working = true), onFinish: () => (working = false) }
        )
    }
</script>

{#if replica.state === 'switching'}
    <p
        class="tint-primary mb-4 flex items-center gap-3 rounded-xl border px-4.5 py-3 text-[13.5px] max-sm:px-3.5 max-sm:text-[12.5px]"
        role="status"
        data-testid="replica-switching"
    >
        <Spinner role="presentation" aria-hidden="true" />
        <span><span class="font-semibold">Switching to {other}.</span> {step}</span>
    </p>
{:else if replica.down}
    <div
        class="tint-destructive mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 max-sm:items-start max-sm:px-3.5"
        role="alert"
        data-testid="replica-down"
    >
        <OctagonAlert class="size-4.5 shrink-0 text-destructive max-sm:size-4" />
        <span class="min-w-0 flex-1 text-[13.5px] max-sm:basis-[calc(100%-1.75rem)] max-sm:text-[12.5px]">
            <span class="font-semibold">
                {stopped ? `The replica on ${other} can take over.` : `${server.name} isn't answering.`}
            </span>
            {stopped ? 'It' : other} has every change up to {replica.current_until ?? 'the last one it got'}.
        </span>
        {#if replica.can_change}
            <button
                type="button"
                class="focus-ring quick-action h-8! px-3! text-[12.5px]! max-sm:ml-7 max-sm:h-11!"
                onclick={onSwitch}
            >
                Switch to {other}
            </button>
        {/if}
    </div>
{/if}

{#if replica.switch?.error}
    <p
        class="tint-destructive mb-4 rounded-xl border px-4.5 py-3 text-[13.5px] max-sm:px-3.5 max-sm:text-[12.5px]"
        role="alert"
        data-testid="replica-not-switched"
    >
        <span class="font-semibold">The switch didn't go through.</span>
        {replica.switch.error}
    </p>
{/if}

{#if replica.apps.length > 0 && replica.state !== 'switching'}
    <div
        class={[
            'mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 text-[13.5px] max-sm:px-3.5 max-sm:text-[12.5px]',
            failed.length > 0 ? 'tint-warning' : 'tint-primary'
        ]}
        role="status"
        data-testid="replica-apps"
    >
        <div class="min-w-0 flex-1">
            <p class="m-0">
                <span class="font-semibold">{server.name} holds the live databases now.</span>
                {#if failed.length === 0}
                    {waiting.map((app) => app.name).join(', ')}
                    {waiting.length === 1 ? 'restarts' : 'restart'} with the new address.
                {/if}
            </p>
            {#each failed as app (app.href)}
                <p class="m-0 mt-1">
                    <Link
                        href={app.href}
                        class="focus-ring rounded-sm font-mono text-primary-strong underline-offset-4 hover:underline"
                    >
                        {app.name}
                    </Link> still has the old address. {app.error}
                </p>
            {/each}
        </div>
        {#if failed.length > 0 && replica.can_change}
            <button
                type="button"
                class="focus-ring quick-action h-8! px-3! text-[12.5px]! disabled:cursor-not-allowed disabled:opacity-50 max-sm:h-11!"
                disabled={working}
                onclick={renew}
            >
                Try again
            </button>
        {/if}
    </div>
{/if}
