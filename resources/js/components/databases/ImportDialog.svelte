<script lang="ts">
    import StopApps from '@/components/databases/StopApps.svelte'
    import FieldError from '@/components/FieldError.svelte'
    import TypeToConfirm from '@/components/TypeToConfirm.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import type { RestoreApp } from '@/lib/databases'
    import { appsToStop, hasNoTables } from '@/lib/databases'
    import { router } from '@inertiajs/svelte'
    import { untrack } from 'svelte'

    let {
        open = $bindable(false),
        server,
        database,
        tablesHref,
        address = null,
        apps
    }: {
        open: boolean
        server: { id: string; name: string }
        database: { id: string; name: string; type: string }
        tablesHref: string
        address?: string | null
        apps: RestoreApp[]
    } = $props()

    let step = $state<'where' | 'sure'>('where')
    let from = $state('')
    let stop = $state<string[]>([])
    let typed = $state('')
    let processing = $state(false)
    let errors = $state<Record<string, string>>({})
    let checking = $state(true)
    let empty = $state(false)

    const scheme = $derived(database.type === 'mysql' ? 'mysql' : 'postgres')
    const files = $derived(database.type === 'mysql' ? '.sql or .sql.gz file' : '.sql, .sql.gz or pg_dump file')

    $effect.pre(() => {
        if (open) {
            step = 'where'
            from = ''
            typed = ''
            errors = {}
            stop = untrack(() => appsToStop(apps))
            void check()
        }
    })

    async function check() {
        checking = true
        empty = false
        empty = (await hasNoTables(tablesHref)) === true
        checking = false
    }

    function start(confirmed: string) {
        processing = true
        router.post(
            route('servers.databases.import', [server.id, database.id]),
            { data_from: from, name: confirmed, stop },
            {
                preserveScroll: true,
                onError: (failed) => {
                    errors = failed
                    step = failed.name ? 'sure' : 'where'
                },
                onSuccess: () => (open = false),
                onFinish: () => (processing = false)
            }
        )
    }

    function next(event: SubmitEvent) {
        event.preventDefault()

        if (empty) {
            start(database.name)
        } else {
            errors = {}
            step = 'sure'
        }
    }
</script>

<Dialog.Root bind:open>
    <Dialog.Content>
        {#if step === 'where'}
            <Dialog.Header>
                <Dialog.Title>Import data into {database.name}</Dialog.Title>
                <Dialog.Description>
                    {checking
                        ? `Checking what's in ${database.name}…`
                        : empty
                          ? `${database.name} has no tables yet, so nothing is replaced.`
                          : `It replaces everything in ${database.name}. Coresmith backs up what's there first, so you can go back.`}
                </Dialog.Description>
            </Dialog.Header>
            <form class="mt-4" onsubmit={next}>
                <Label for="import-from" class="mb-1.5">Where the data is</Label>
                <Input
                    id="import-from"
                    class="font-mono text-[13px]"
                    bind:value={from}
                    placeholder="{scheme}://user:password@host/name"
                    autocomplete="off"
                    autocapitalize="off"
                    spellcheck={false}
                    aria-describedby="import-from-help"
                    aria-invalid={errors.data_from ? true : undefined}
                    data-testid="import-from"
                />
                <FieldError message={errors.data_from} />
                <p id="import-from-help" class="m-0 mt-1.5 text-[12.5px] text-muted-foreground">
                    The other database's address, or an https:// link to a {files}.
                    {#if address}
                        {server.name} does the copying, so let
                        <span class="font-mono text-[12px]">{address}</span> in at the other host.
                    {/if}
                </p>
                <StopApps id="import" {apps} bind:stop {errors} />
                <Dialog.Footer>
                    <Button variant="ghost" type="button" onclick={() => (open = false)}>Cancel</Button>
                    <Button type="submit" disabled={processing || checking || from.trim() === ''}>
                        {empty ? 'Import data' : 'Continue'}
                    </Button>
                </Dialog.Footer>
            </form>
        {:else}
            <Dialog.Header>
                <Dialog.Title>Type {database.name} to replace its data.</Dialog.Title>
                <Dialog.Description>
                    {database.name} stays as it is until the other data has been copied to {server.name}.
                </Dialog.Description>
            </Dialog.Header>
            <div class="mt-4">
                <TypeToConfirm
                    id="import-confirm"
                    expected={database.name}
                    label="Type {database.name} to replace its data"
                    hideLabel
                    error={errors.name}
                    bind:value={typed}
                />
            </div>
            <Dialog.Footer>
                <Button variant="ghost" type="button" onclick={() => (step = 'where')}>Back</Button>
                <Button
                    variant="destructive"
                    type="button"
                    disabled={processing || typed !== database.name}
                    onclick={() => start(typed)}
                >
                    Replace its data
                </Button>
            </Dialog.Footer>
        {/if}
    </Dialog.Content>
</Dialog.Root>
