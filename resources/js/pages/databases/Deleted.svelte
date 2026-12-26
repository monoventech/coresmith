<script module lang="ts">
    export const layout = { detail: true }
</script>

<script lang="ts">
    import AppHead from '@/components/AppHead.svelte'
    import BackLink from '@/components/BackLink.svelte'
    import BackupsCard from '@/components/databases/BackupsCard.svelte'
    import RestorePlaceSelect from '@/components/databases/RestorePlaceSelect.svelte'
    import SectionCard from '@/components/SectionCard.svelte'
    import TypeToConfirm from '@/components/TypeToConfirm.svelte'
    import { Badge } from '@/components/ui/badge'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import type { BackupList, BackupRow, RestorePlace } from '@/lib/databases'
    import { firstPlace, placesForBackup } from '@/lib/databases'
    import { ENGINES } from '@/lib/projects'
    import { Form, router } from '@inertiajs/svelte'
    import { untrack } from 'svelte'

    type DeletedDatabase = {
        id: string
        name: string
        type: string
        deleted_on: string
        deleted_by: string | null
        kept_until: string
        s3: boolean
    }

    let {
        server,
        database,
        backups = null,
        moment = null,
        restore_places = [],
        moment_places = [],
        can
    }: {
        server: { id: string; key: string; name: string; href: string }
        database: DeletedDatabase
        backups?: BackupList | null
        moment?: { at: string; when: string } | { soon: true } | null
        restore_places?: RestorePlace[]
        moment_places?: RestorePlace[]
        can: { forget: boolean; download: boolean }
    } = $props()

    const LISTING_POLLS = 15
    let polls = $state(0)
    let copying = $state<BackupRow | null>(null)
    let copyOn = $state('')
    let copyError = $state<string | undefined>()
    let momentOn = $state(untrack(() => firstPlace(moment_places)))
    let momentError = $state<string | undefined>()
    let working = $state(false)
    let forgetting = $state(false)
    let typed = $state('')

    const engine = $derived(ENGINES[database.type] ?? database.type)
    const ready = $derived(moment && 'at' in moment ? moment : null)
    const soon = $derived(moment !== null && 'soon' in moment)

    $effect(() => {
        if (backups || polls >= LISTING_POLLS) {
            return
        }

        const timer = setInterval(() => {
            polls += 1
            router.reload({ only: ['backups'] })
        }, 2000)

        return () => clearInterval(timer)
    })

    function askCopy(row: BackupRow) {
        copying = row
        copyError = undefined
        copyOn = firstPlace(placesForBackup(restore_places, server.id, row))
    }

    function copyBackup() {
        if (!copying) {
            return
        }

        working = true
        copyError = undefined
        router.post(
            route('servers.databases.copy', [server.id, database.id]),
            { stamp: copying.stamp, on: copyOn },
            {
                onSuccess: () => (copying = null),
                onError: (errors) => (copyError = errors.on ?? errors.stamp ?? 'Pick a server from the list.'),
                onFinish: () => (working = false)
            }
        )
    }

    function stopForgetting() {
        typed = ''
        forgetting = false
    }

    function bringBackMoment() {
        if (!ready) {
            return
        }

        working = true
        momentError = undefined
        router.post(
            route('servers.databases.back', [server.id, database.id]),
            { moment: ready.at, on: momentOn },
            {
                onError: (errors) => (momentError = errors.on ?? errors.moment ?? 'Pick a server from the list.'),
                onFinish: () => (working = false)
            }
        )
    }
</script>

<AppHead title="{database.name} (deleted)" />

<BackLink href={server.href} label={server.name} />

<div class="mb-6 min-w-0">
    <div class="flex flex-wrap items-center gap-3">
        <h1 class="type-h1 m-0 font-mono font-medium">{database.name}</h1>
        <Badge dot>Deleted</Badge>
    </div>
    <p class="type-body-sm mt-1.5 text-muted-foreground" data-testid="deleted-summary">
        {engine} · on {server.name} · deleted {database.deleted_on}{database.deleted_by
            ? ` by ${database.deleted_by}`
            : ''}
    </p>
</div>

<p class="tint-warning m-0 mb-4 rounded-xl border px-5.5 py-4 text-[13.5px]" data-testid="deleted-notice">
    Coresmith keeps its backups on {server.name} until {database.kept_until}, then deletes them there.{database.s3
        ? ' Copies in your bucket stay.'
        : ''}
</p>

<div class="flex flex-col gap-4">
    {#if ready}
        <section
            aria-labelledby="deleted-moment-heading"
            class="rounded-xl border border-border bg-card px-5.5 py-5"
            data-testid="deleted-moment"
        >
            <h2 id="deleted-moment-heading" class="type-h3 m-0 mb-1">Just before the delete</h2>
            <p class="m-0 text-[12.5px] text-muted-foreground">
                Coresmith makes a new database as {database.name} was at {ready.when} UTC, a second before it was deleted.
                Then you can switch its apps to it.
            </p>
            <RestorePlaceSelect
                id="moment-on"
                class="mt-4"
                places={moment_places}
                bind:value={momentOn}
                error={momentError}
            />
            <div class="mt-4">
                <Button disabled={working || (moment_places.length > 0 && momentOn === '')} onclick={bringBackMoment}>
                    {working ? 'Bringing it back…' : 'Bring it back'}
                </Button>
            </div>
        </section>
    {:else if soon}
        <p class="m-0 text-[13px] text-muted-foreground" data-testid="deleted-moment-soon">
            The moment just before the delete reaches your bucket in a few minutes. Reload the page then to bring {database.name}
            back as it was.
        </p>
    {/if}

    <BackupsCard
        serverName={server.name}
        databaseName={database.name}
        {backups}
        restore={null}
        s3={database.s3}
        canRestore
        canBackup={false}
        downloadHref={can.download
            ? (row) => route('servers.databases.backups.download', [server.id, database.id, row.stamp])
            : null}
        gaveUp={polls >= LISTING_POLLS}
        description="Bring {database.name} back from one of these. Coresmith makes a new database and leaves the backups as they are."
        emptyText={ready
            ? `${database.name} has no backups left. You can still bring it back as it was just before the delete.`
            : `${database.name} has no backups left, so there's nothing to bring it back from.`}
        action={{ label: 'Bring back', aria: (when) => `Bring back ${database.name} from the backup of ${when}` }}
        onRestore={askCopy}
        onCopy={askCopy}
        onBackup={() => {}}
    />

    {#if can.forget}
        {#snippet forgetIt()}
            <Button
                variant="outline"
                class="text-destructive-strong max-sm:min-h-11"
                onclick={() => (forgetting = true)}
            >
                Delete its backups
            </Button>
        {/snippet}
        <SectionCard
            title="Danger zone"
            level={2}
            description="Deletes the backups of {database.name} from {server.name}{database.s3
                ? ' and its copies in your bucket'
                : ''} now. You can't bring {database.name} back after that."
            actions={forgetIt}
            danger
            testid="deleted-danger-zone"
        />
    {/if}
</div>

<Dialog.Root bind:open={forgetting} onOpenChange={(open) => !open && (typed = '')}>
    <Dialog.Content>
        <Form
            method="delete"
            action={route('servers.databases.backups.destroy', [server.id, database.id])}
            options={{ preserveScroll: true }}
            onSuccess={stopForgetting}
        >
            {#snippet children({ errors, processing })}
                <Dialog.Header>
                    <Dialog.Title>Delete the backups of {database.name}?</Dialog.Title>
                    <Dialog.Description>
                        Coresmith deletes them from {server.name}{database.s3
                            ? ', and the copies in your bucket too'
                            : ''}. You can't bring {database.name} back after that.
                    </Dialog.Description>
                </Dialog.Header>
                <div class="mt-4">
                    <TypeToConfirm
                        id="forget-confirm"
                        name="confirm"
                        expected={database.name}
                        label="Type {database.name} to confirm"
                        error={errors.confirm}
                        bind:value={typed}
                    />
                </div>
                <Dialog.Footer>
                    <Button variant="ghost" type="button" onclick={stopForgetting}>Keep them</Button>
                    <Button variant="destructive" type="submit" disabled={processing || typed !== database.name}>
                        Delete them
                    </Button>
                </Dialog.Footer>
            {/snippet}
        </Form>
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root open={copying !== null} onOpenChange={(open) => !open && (copying = null)}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Bring {database.name} back from {copying?.when}?</Dialog.Title>
            <Dialog.Description>
                Coresmith makes a new database with its own user and password, and fills it with the backup from {copying?.when}.
                Then you can switch the apps that used {database.name} to it.
            </Dialog.Description>
        </Dialog.Header>
        <RestorePlaceSelect
            id="copy-on"
            class="mt-4"
            places={placesForBackup(restore_places, server.id, copying)}
            bind:value={copyOn}
            error={copyError}
        />
        <Dialog.Footer class="mt-6">
            <Button variant="ghost" type="button" onclick={() => (copying = null)}>Cancel</Button>
            <Button disabled={working || (restore_places.length > 0 && copyOn === '')} onclick={copyBackup}>
                {working ? 'Bringing it back…' : 'Bring it back'}
            </Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
