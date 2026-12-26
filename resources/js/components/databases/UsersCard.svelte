<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import FieldError from '@/components/FieldError.svelte'
    import { Button, buttonVariants } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import * as DropdownMenu from '@/components/ui/dropdown-menu'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import * as RadioGroup from '@/components/ui/radio-group'
    import type { Connectable, DatabaseTunnel, DatabaseUsers } from '@/lib/databases'
    import { databaseUrl } from '@/lib/databases'
    import { cn } from '@/lib/utils'
    import { page, router } from '@inertiajs/svelte'
    import { EllipsisVertical } from '@lucide/svelte'

    let {
        users,
        server,
        database,
        tunnel = null,
        stopped = false
    }: {
        users: DatabaseUsers
        server: { id: string; name: string }
        database: Connectable & { id: string }
        tunnel?: DatabaseTunnel | null
        stopped?: boolean
    } = $props()

    type Row = DatabaseUsers['rows'][number]

    let adding = $state(false)
    let name = $state('')
    let access = $state('read')
    let errors = $state<Record<string, string>>({})
    let working = $state(false)
    let asking = $state<{ what: 'password' | 'remove'; user: Row } | null>(null)
    let shown = $state<{ name: string; password: string } | null>(null)
    let copied = $state<'server' | 'computer' | null>(null)
    let blocked = $state(false)

    $effect(() => {
        const user = page.flash?.databaseUser
        const password = page.flash?.databaseUserPassword

        if (user && password) {
            shown = { name: user, password }
        }
    })

    const address = $derived(
        shown === null ? '' : databaseUrl({ ...database, db_user: shown.name }, shown.password, database)
    )

    function open() {
        name = ''
        access = 'read'
        errors = {}
        adding = true
    }

    function add(event: SubmitEvent) {
        event.preventDefault()
        router.post(
            route('servers.databases.users.store', [server.id, database.id]),
            { name, access },
            {
                preserveScroll: true,
                onStart: () => (working = true),
                onError: (failed: Record<string, string>) => (errors = failed),
                onSuccess: () => (adding = false),
                onFinish: () => (working = false)
            }
        )
    }

    function confirm() {
        if (asking === null) {
            return
        }

        const { what, user } = asking
        const options = {
            preserveScroll: true,
            onStart: () => (working = true),
            onSuccess: () => {
                asking = null

                if (what === 'remove' && shown?.name === user.name) {
                    shown = null
                }
            },
            onFinish: () => (working = false)
        }

        if (what === 'remove') {
            router.delete(route('servers.databases.users.destroy', [server.id, database.id, user.id]), options)
        } else {
            router.put(route('servers.databases.users.update', [server.id, database.id, user.id]), {}, options)
        }
    }

    async function copy(where: 'server' | 'computer') {
        if (shown === null) {
            return
        }

        try {
            await navigator.clipboard.writeText(
                where === 'server' || tunnel === null
                    ? address
                    : databaseUrl({ ...database, db_user: shown.name }, shown.password, {
                          host: '127.0.0.1',
                          port: tunnel.local_port
                      })
            )
            blocked = false
            copied = where
            setTimeout(() => (copied = null), 2000)
        } catch {
            copied = null
            blocked = true
        }
    }
</script>

<div class="rounded-xl border border-border bg-card px-5.5 py-5" data-testid="users-card">
    <h3 class="type-h3 m-0 mb-1">Other users</h3>
    <p class="m-0 mb-3 text-[12.5px] text-muted-foreground">
        {users.can_change
            ? 'Give a reporting tool, a teammate or an AI agent a user of its own. You can remove it without touching your app.'
            : `Who else can sign in to ${database.name}, besides your app.`}
    </p>

    {#if shown}
        <div class="mb-3 rounded-lg border border-border bg-muted/40 px-3.5 py-3" data-testid="user-address">
            <p class="m-0 mb-2 text-[12.5px]" role="status">
                <span class="font-mono font-medium">{shown.name}</span>'s password shows once, so copy its address now.
            </p>
            <pre class="terminal m-0 text-[11.5px] break-all whitespace-pre-wrap">{address}</pre>
            {#if blocked}
                <p class="m-0 mt-2 text-[12px] text-destructive-strong" role="status">
                    This browser blocked copying. Select the text above and copy it yourself.
                </p>
            {/if}
            <div class="mt-2.5 flex flex-wrap gap-2">
                <Button variant="outline" size="sm" onclick={() => copy('server')}>
                    {copied === 'server' ? 'Copied' : 'Copy the address'}
                </Button>
                {#if tunnel?.allowed}
                    <Button variant="outline" size="sm" onclick={() => copy('computer')}>
                        {copied === 'computer' ? 'Copied' : 'Copy it for your computer'}
                    </Button>
                {/if}
            </div>
            <p class="m-0 mt-2.5 text-[12px] text-muted-foreground">
                The address works on {server.name}.{tunnel?.allowed
                    ? ' On your computer, first run the command under Connect from your computer.'
                    : ''}
            </p>
        </div>
    {/if}

    {#if users.rows.length > 0}
        <ul class="m-0 mb-3 flex list-none flex-col p-0">
            {#each users.rows as user (user.id)}
                <li class="flex min-h-11 items-center gap-3 border-t border-border" data-testid="user-row">
                    <span class="min-w-0 flex-1 text-[12.5px] text-muted-foreground">
                        <span class="font-mono wrap-anywhere text-foreground">{user.name}</span> · {user.access}
                    </span>
                    {#if users.can_change}
                        <DropdownMenu.Root>
                            <DropdownMenu.Trigger
                                class={cn(
                                    buttonVariants({ variant: 'ghost', size: 'icon-sm' }),
                                    'max-sm:size-11 pointer-coarse:size-11'
                                )}
                                aria-label="More for {user.name}"
                            >
                                <EllipsisVertical class="size-4" aria-hidden="true" />
                            </DropdownMenu.Trigger>
                            <DropdownMenu.Content align="end" class="min-w-52">
                                <DropdownMenu.Item onSelect={() => (asking = { what: 'password', user })}>
                                    Rotate password
                                </DropdownMenu.Item>
                                <DropdownMenu.Item
                                    class="text-destructive-strong"
                                    onSelect={() => (asking = { what: 'remove', user })}
                                >
                                    Remove
                                </DropdownMenu.Item>
                            </DropdownMenu.Content>
                        </DropdownMenu.Root>
                    {/if}
                </li>
            {/each}
        </ul>
    {/if}

    {#if users.can_change}
        {#if users.full}
            <p class="m-0 text-[12.5px] text-muted-foreground" data-testid="users-full">
                A database can have {users.rows.length} other users. Remove one to add another.
            </p>
        {:else}
            <Button variant="outline" size="sm" disabled={stopped} onclick={open}>Add a user</Button>
        {/if}
    {/if}
</div>

<Dialog.Root bind:open={adding}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Add a user to {database.name}</Dialog.Title>
            <Dialog.Description>Coresmith makes its password and shows it once.</Dialog.Description>
        </Dialog.Header>
        <form class="mt-4 flex flex-col gap-4" onsubmit={add}>
            <div>
                <Label for="user-name" class="mb-1.5">Name</Label>
                <Input
                    id="user-name"
                    class="font-mono text-[13px]"
                    bind:value={name}
                    placeholder="analytics"
                    maxlength={32}
                    autocomplete="off"
                    autocapitalize="off"
                    spellcheck={false}
                    aria-invalid={errors.name ? true : undefined}
                />
                <FieldError message={errors.name} />
            </div>
            <div class="flex flex-col gap-1.5">
                <p id="user-access-label" class="m-0 text-[13px] font-medium">What it may do</p>
                <RadioGroup.Root bind:value={access} aria-labelledby="user-access-label" class="gap-2">
                    {#each users.accesses as option (option.value)}
                        <label
                            class={cn(
                                'flex cursor-pointer items-start gap-3 rounded-md border px-3.5 py-3 hover:bg-muted',
                                access === option.value ? 'option-selected' : 'border-border'
                            )}
                        >
                            <RadioGroup.Item
                                value={option.value}
                                class="mt-0.5"
                                aria-labelledby="user-access-{option.value}"
                                aria-describedby="user-access-{option.value}-note"
                            />
                            <span class="flex min-w-0 flex-col gap-0.5">
                                <span id="user-access-{option.value}" class="text-[13.5px] font-medium">
                                    {option.label}
                                </span>
                                <span id="user-access-{option.value}-note" class="text-[12px] text-muted-foreground">
                                    {option.description}
                                </span>
                            </span>
                        </label>
                    {/each}
                </RadioGroup.Root>
                <FieldError message={errors.access} />
            </div>
            <Dialog.Footer>
                <Button variant="ghost" type="button" onclick={() => (adding = false)}>Cancel</Button>
                <Button type="submit" disabled={working || name.trim() === ''}>
                    {working ? 'Adding…' : 'Add user'}
                </Button>
            </Dialog.Footer>
        </form>
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root open={asking !== null} onOpenChange={(open) => !open && (asking = null)}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>
                {asking?.what === 'remove'
                    ? `Remove ${asking.user.name} from ${database.name}?`
                    : `Rotate the password of ${asking?.user.name}?`}
            </Dialog.Title>
            <Dialog.Description>
                {asking?.what === 'remove'
                    ? 'Whatever signs in with it loses access right away. The data stays.'
                    : "Whatever uses the old password can't sign in until you give it the new one."}
            </Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" type="button" onclick={() => (asking = null)}>Keep it</Button>
            <Button
                variant={asking?.what === 'remove' ? 'destructive' : 'default'}
                disabled={working}
                onclick={confirm}
            >
                {asking?.what === 'remove' ? 'Remove it' : 'Rotate it'}
            </Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
