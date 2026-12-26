<script lang="ts">
    import StopApps from '@/components/databases/StopApps.svelte'
    import TypeToConfirm from '@/components/TypeToConfirm.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import type { BackupRow, RestoreApp } from '@/lib/databases'
    import { appsToStop } from '@/lib/databases'
    import { router } from '@inertiajs/svelte'
    import { untrack } from 'svelte'

    let {
        backup = $bindable(null),
        serverId,
        databaseId,
        databaseName,
        stops = null,
        apps
    }: {
        backup: BackupRow | null
        serverId: string
        databaseId: string
        databaseName: string
        stops?: string | null
        apps: RestoreApp[]
    } = $props()

    let step = $state<'what' | 'sure'>('what')
    let stop = $state<string[]>([])
    let typed = $state('')
    let processing = $state(false)
    let errors = $state<Record<string, string>>({})

    $effect.pre(() => {
        if (backup) {
            step = 'what'
            typed = ''
            errors = {}
            stop = untrack(() => appsToStop(apps))
        }
    })

    function close() {
        backup = null
    }

    function restore() {
        if (!backup) {
            return
        }

        processing = true
        router.post(
            route('servers.databases.restore', [serverId, databaseId]),
            { stamp: backup.stamp, name: typed, stop },
            {
                preserveScroll: true,
                onError: (failed) => {
                    errors = failed
                    step = failed.name || failed.stamp ? 'sure' : 'what'
                },
                onSuccess: close,
                onFinish: () => (processing = false)
            }
        )
    }
</script>

<Dialog.Root open={backup !== null} onOpenChange={(open) => !open && close()}>
    <Dialog.Content>
        {#if backup && step === 'what'}
            <Dialog.Header>
                <Dialog.Title>Restore {databaseName} from {backup.when}?</Dialog.Title>
                <Dialog.Description>
                    Everything in {databaseName} is replaced with the backup from {backup.when}. Changes since then are
                    lost.
                </Dialog.Description>
            </Dialog.Header>
            <p class="mt-3 mb-0 text-[13px] text-muted-foreground">
                Coresmith backs up {databaseName} as it is now first, so you can go back.
            </p>
            {#if stops}
                <p class="mt-3 mb-0 text-[13px] text-muted-foreground" data-testid="restore-stops">
                    {stops} stops until it's done, and visitors see the maintenance page.
                </p>
            {/if}
            <StopApps id="restore" {apps} bind:stop {errors} />
            <Dialog.Footer>
                <Button variant="ghost" type="button" onclick={close}>Cancel</Button>
                <Button type="button" onclick={() => (step = 'sure')}>Continue</Button>
            </Dialog.Footer>
        {:else if backup}
            <Dialog.Header>
                <Dialog.Title>Type {databaseName} to restore it.</Dialog.Title>
                <Dialog.Description>There's no undo once it starts.</Dialog.Description>
            </Dialog.Header>
            <div class="mt-4">
                <TypeToConfirm
                    id="restore-confirm"
                    expected={databaseName}
                    label="Type {databaseName} to restore it"
                    hideLabel
                    error={errors.name ?? errors.stamp}
                    bind:value={typed}
                />
            </div>
            <Dialog.Footer>
                <Button variant="ghost" type="button" onclick={close}>Cancel</Button>
                <Button
                    variant="destructive"
                    type="button"
                    disabled={processing || typed !== databaseName}
                    onclick={restore}
                >
                    Restore {databaseName}
                </Button>
            </Dialog.Footer>
        {/if}
    </Dialog.Content>
</Dialog.Root>
