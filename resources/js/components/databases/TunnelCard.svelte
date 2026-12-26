<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { Button } from '@/components/ui/button'
    import type { Connectable, DatabaseTunnel } from '@/lib/databases'
    import { databaseUrl, tablePlusUrl, tunnelCommand } from '@/lib/databases'
    import { Link } from '@inertiajs/svelte'

    let {
        tunnel,
        database,
        serverName,
        password
    }: { tunnel: DatabaseTunnel; database: Connectable; serverName: string; password: string | null } = $props()

    let copied = $state<'command' | 'url' | null>(null)
    let failed = $state(false)

    const command = $derived(tunnelCommand(tunnel, database))
    const url = $derived(databaseUrl(database, password, { host: '127.0.0.1', port: tunnel.local_port }))

    async function copy(what: 'command' | 'url') {
        try {
            await navigator.clipboard.writeText(what === 'command' ? command : url)
            failed = false
            copied = what
            setTimeout(() => (copied = null), 2000)
        } catch {
            copied = null
            failed = true
        }
    }
</script>

<div class="rounded-xl border border-border bg-card px-5.5 py-5" data-testid="tunnel-card">
    <h3 class="type-h3 m-0 mb-1">Connect from your computer</h3>
    {#if !tunnel.allowed}
        <p class="m-0 text-[12.5px] text-muted-foreground">
            {serverName} doesn't allow SSH tunnels yet. Coresmith turns them on within the hour.
        </p>
    {:else}
        <p class="m-0 mb-3 text-[12.5px] text-muted-foreground">
            Run this first and leave it open while you work. It brings {database.name} to your own computer over SSH.
        </p>
        {#if !tunnel.signs_in}
            <p class="tint-warning m-0 mb-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]" data-testid="tunnel-no-key">
                Your SSH key isn't on {serverName}. Owners, admins and whoever added the server can add one in
                <Link href={route('settings.general')} class="text-foreground underline underline-offset-2">
                    Settings
                </Link>.
            </p>
        {/if}
        <pre
            class="terminal m-0 text-[11.5px] wrap-anywhere whitespace-pre-wrap"
            data-testid="tunnel-command">{command}</pre>
        {#if tunnel.own_machine}
            <p class="m-0 mt-2 text-[12px] text-muted-foreground" data-testid="tunnel-own-machine">
                Replace <span class="font-mono text-[11.5px]">{tunnel.user}@{tunnel.host}</span> with how you sign in to this
                machine.
            </p>
        {/if}
        <p class="m-0 mt-4 mb-2 text-[12.5px] text-muted-foreground">
            Then point your database app at this address{password === null && database.db_user
                ? '. It asks for the password'
                : ''}.
        </p>
        <pre class="terminal m-0 text-[11.5px] break-all whitespace-pre-wrap" data-testid="tunnel-url">{url}</pre>
        {#if failed}
            <p class="m-0 mt-2 text-[12px] text-destructive-strong" role="status">
                This browser blocked copying. Select the text above and copy it yourself.
            </p>
        {/if}
        <div class="mt-3 flex flex-wrap gap-2">
            <Button variant="outline" size="sm" onclick={() => copy('command')}>
                {copied === 'command' ? 'Copied' : 'Copy the command'}
            </Button>
            <Button variant="outline" size="sm" onclick={() => copy('url')}>
                {copied === 'url' ? 'Copied' : 'Copy the address'}
            </Button>
            {#if !tunnel.own_machine}
                <Button variant="ghost" size="sm" href={tablePlusUrl(tunnel, database, password)}>
                    Open in TablePlus
                </Button>
            {/if}
        </div>
    {/if}
</div>
