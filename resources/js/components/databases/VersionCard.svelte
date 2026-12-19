<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import StopApps from '@/components/databases/StopApps.svelte'
    import FieldError from '@/components/FieldError.svelte'
    import TypeToConfirm from '@/components/TypeToConfirm.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Label } from '@/components/ui/label'
    import { NativeSelect } from '@/components/ui/native-select'
    import type { EngineVersion } from '@/lib/databases'
    import { appsToStop } from '@/lib/databases'
    import { router } from '@inertiajs/svelte'

    let {
        version,
        server,
        databaseId,
        busy = false
    }: { version: EngineVersion; server: { id: string; name: string }; databaseId: string; busy?: boolean } = $props()

    let asking = $state<'upgrade' | 'back' | null>(null)
    let to = $state('')
    let stop = $state<string[]>([])
    let typed = $state('')
    let working = $state(false)
    let errors = $state<Record<string, string>>({})

    const named = (major: number | null) => (major === null ? '' : (version.labels[major] ?? String(major)))
    const mysql = $derived(version.type === 'mysql')
    const running = $derived(version.state === 'running')
    const goesBack = $derived(!running && version.kept !== null && (!version.back || version.state === 'failed'))
    const step = $derived(
        {
            checking: 'Checking the server first.',
            installing: `Installing ${version.name} ${named(version.to)} beside ${named(version.from)}.`,
            backing_up: `Backing up every ${version.name} database.`,
            stopping: 'Stopping apps.',
            switching: mysql
                ? version.back
                    ? 'Putting the data from before the upgrade back.'
                    : `Keeping a copy of the data and starting ${version.name} ${named(version.to)}.`
                : version.back
                  ? 'Switching over.'
                  : 'Copying the data and switching over.',
            starting: 'Starting apps again.'
        }[version.step ?? ''] ?? 'Waiting to start.'
    )

    function ask(what: 'upgrade' | 'back') {
        to = String(version.newer[0] ?? '')
        stop = appsToStop(version.apps)
        typed = ''
        errors = {}
        asking = what
    }

    function send(event: SubmitEvent) {
        event.preventDefault()
        const options = {
            preserveScroll: true,
            onStart: () => (working = true),
            onError: (failed: Record<string, string>) => (errors = failed),
            onSuccess: () => (asking = null),
            onFinish: () => (working = false)
        }

        if (asking === 'back') {
            router.post(
                route('servers.databases.engine.version.back', [server.id, databaseId]),
                { name: typed, stop },
                options
            )
        } else {
            router.put(
                route('servers.databases.engine.version.update', [server.id, databaseId]),
                { to: Number(to), stop },
                options
            )
        }
    }
</script>

<div class="rounded-xl border border-border bg-card px-5.5 py-5" data-testid="version-card">
    <h3 class="type-h3 m-0 mb-1">Version</h3>
    <p class="m-0 text-[12.5px] text-muted-foreground">
        {server.name} runs {version.name}
        {version.current}.{version.newer.length > 0
            ? ` The newest is ${named(version.newer[0])}.`
            : version.note
              ? ` ${version.note}`
              : " That's the newest."}
    </p>

    {#if running}
        <p class="tint-primary m-0 mt-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="status">
            <span class="font-medium">{version.back ? 'Going back' : 'Upgrading'} to {named(version.to)}.</span>
            {step}
        </p>
    {:else if version.state === 'failed'}
        <p class="tint-destructive m-0 mt-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="alert">
            {version.error ?? `The change to ${named(version.to)} stopped before it finished.`}
        </p>
    {/if}

    {#if goesBack}
        <p class="m-0 mt-3 text-[12.5px] text-muted-foreground" data-testid="version-kept">
            Upgraded from {named(version.kept)}{version.when && !version.back ? ` ${version.when}` : ''}.
            {mysql
                ? `A copy of the data from ${version.name} ${named(version.kept)}`
                : `${version.name} ${named(version.kept)}`} stays on {server.name} until {version.kept_until}, in case
            you need to go back.
        </p>
    {/if}

    {#if version.can_change && !running}
        <div class="mt-3 flex flex-wrap gap-2 empty:hidden">
            {#if version.newer.length > 0}
                <Button variant="outline" size="sm" disabled={busy} onclick={() => ask('upgrade')}>Upgrade</Button>
            {/if}
            {#if goesBack}
                <Button variant="outline" size="sm" disabled={busy} onclick={() => ask('back')}
                    >Go back to {named(version.kept)}</Button
                >
            {/if}
        </div>
    {/if}
</div>

<Dialog.Root open={asking !== null} onOpenChange={(open) => !open && (asking = null)}>
    <Dialog.Content>
        <form onsubmit={send}>
            <Dialog.Header>
                <Dialog.Title
                    >{#if asking === 'back'}Go back to {version.name} {named(version.kept)}?{:else}Upgrade {version.name}
                        on
                        <span class="inline-block max-w-full wrap-break-word">{server.name}</span>{/if}</Dialog.Title
                >
                <Dialog.Description
                    >{asking === 'back'
                        ? `Every ${version.name} database on ${server.name} goes back to what it held before the upgrade. Anything written since then is lost.`
                        : mysql
                          ? `Every ${version.name} database on ${server.name} moves together. Coresmith backs them up, keeps a copy of the data, then starts the new version on it. Apps can't reach their databases while ${version.name} is stopped, and more data takes longer.`
                          : `Every ${version.name} database on ${server.name} moves together. Coresmith backs them up, copies the data into the new version, then switches over. Apps can't reach their databases during the switch, and more data takes longer.`}</Dialog.Description
                >
            </Dialog.Header>
            {#if asking === 'upgrade'}
                <div class="mt-4">
                    <Label for="engine-version" class="mb-1.5">Upgrade to</Label>
                    <div class="w-44">
                        <NativeSelect id="engine-version" bind:value={to}>
                            {#each version.newer as newer (newer)}
                                <option value={String(newer)}>{version.name} {named(newer)}</option>
                            {/each}
                        </NativeSelect>
                    </div>
                    <FieldError message={errors.to} />
                </div>
            {/if}
            <StopApps id="version" legend="Stop during the switch:" apps={version.apps} bind:stop {errors} />
            {#if asking === 'back'}
                <div class="mt-4">
                    <TypeToConfirm
                        id="version-confirm"
                        expected={server.name}
                        label="Type {server.name} to confirm"
                        error={errors.name}
                        bind:value={typed}
                    />
                </div>
            {:else}
                <p class="m-0 mt-4 text-[12.5px] text-muted-foreground">
                    {mysql ? 'A copy of the data as it is now' : 'The version it runs now'} stays on {server.name} for a week,
                    so you can go back.
                </p>
            {/if}
            <Dialog.Footer>
                <Button variant="ghost" type="button" onclick={() => (asking = null)}>Cancel</Button>
                {#if asking === 'back'}
                    <Button type="submit" variant="destructive" disabled={working || typed !== server.name}
                        >Go back to {named(version.kept)}</Button
                    >
                {:else}
                    <Button type="submit" disabled={working || to === ''}>Upgrade to {named(Number(to))}</Button>
                {/if}
            </Dialog.Footer>
        </form>
    </Dialog.Content>
</Dialog.Root>
