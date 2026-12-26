<script lang="ts" module>
    import type { DnsRecord } from '@/lib/dns'

    export type DefaultDomain = {
        domain: string | null
        example: string
        can_update: boolean
        cloudflare: boolean
        checking: boolean
        checked: string | null
        servers: {
            name: string
            usable: boolean
            lines: string[]
            records: DnsRecord[]
            network: { text: string; action: string; href: string } | null
        }[]
        update_href: string
        check_href: string
    }
</script>

<script lang="ts">
    import DnsRecords from '@/components/DnsRecords.svelte'
    import FieldError from '@/components/FieldError.svelte'
    import TextLink from '@/components/TextLink.svelte'
    import { Badge } from '@/components/ui/badge'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import { Form, router } from '@inertiajs/svelte'

    let { settings }: { settings: DefaultDomain } = $props()

    let editing = $state(false)
    let turningOff = $state(false)
    let working = $state(false)

    function check() {
        working = true
        router.post(settings.check_href, {}, { preserveScroll: true, onFinish: () => (working = false) })
    }

    function turnOff() {
        working = true
        router.put(
            settings.update_href,
            { domain: '' },
            { preserveScroll: true, onFinish: () => ((working = false), (turningOff = false)) }
        )
    }

    $effect(() => {
        if (!settings.checking) {
            return
        }

        const timer = setInterval(() => router.reload({ only: ['default_domain'] }), 3000)

        return () => clearInterval(timer)
    })
</script>

<div
    id="default-domain"
    class="flex h-full scroll-mt-24 flex-col rounded-xl border border-border bg-card px-5.5 py-5"
    data-testid="default-domain-card"
>
    <div class="mb-1 flex flex-wrap items-center gap-2.5">
        <h3 class="type-h3 m-0">Default domain for apps</h3>
        {#if settings.checking}
            <Badge variant="accent" dot pulse>Checking</Badge>
        {/if}
    </div>

    {#if !settings.domain}
        <p class="mb-3 text-[12.5px] text-muted-foreground">
            Give every app a web address as soon as it's added: its name under a domain you own, like
            <span class="font-mono text-[12px]">{settings.example}</span>. Coresmith gets each certificate.
        </p>
        {#if settings.can_update}
            <div class="mt-auto self-start pt-2">
                <Button variant="outline" size="sm" onclick={() => (editing = true)}>Set a domain</Button>
            </div>
        {:else}
            <p class="mt-auto text-[12.5px] text-muted-foreground">An owner or admin can set one.</p>
        {/if}
    {:else}
        <p class="mb-3 text-[12.5px] text-muted-foreground">
            New apps answer at their name under this domain, like
            <span class="font-mono text-[12px]">{settings.example}</span>. Apps you added before get theirs at their
            next deploy.
        </p>
        <div class="flex min-h-10 items-center gap-2.5 border-t border-border">
            <span class="min-w-0 flex-1 truncate font-mono text-[12.5px]" data-testid="default-domain-value">
                {settings.domain}
            </span>
        </div>

        {#if settings.servers.length > 0}
            <ul class="m-0 list-none p-0" aria-label="Servers" data-testid="default-domain-servers">
                {#each settings.servers as server (server.name)}
                    <li class="border-t border-border py-2.5" data-testid="default-domain-server">
                        <div class="flex min-w-0 items-center gap-2.5">
                            <span class="min-w-0 flex-1 truncate font-mono text-[12.5px]">{server.name}</span>
                            <Badge variant={server.usable ? 'success' : 'warning'}>
                                {server.usable ? 'Ready' : 'Not ready'}
                            </Badge>
                        </div>
                        {#each server.lines as line (line)}
                            <p class="m-0 mt-1 text-[12px] text-muted-foreground">{line}</p>
                        {/each}
                        {#if server.network}
                            <p class="m-0 mt-1 text-[12px] text-warning-strong">
                                {server.network.text}
                                <TextLink href={server.network.href}>{server.network.action}</TextLink>
                            </p>
                        {/if}
                        {#if server.records.length > 0}
                            <div class="mt-1.5">
                                <DnsRecords records={server.records} testid="default-domain-records" />
                            </div>
                        {/if}
                    </li>
                {/each}
            </ul>
        {:else if !settings.checking}
            <p class="m-0 border-t border-border pt-2.5 text-[12px] text-muted-foreground">
                Add a server, and Coresmith checks it here.
            </p>
        {/if}

        {#if settings.checked && !settings.checking}
            <p class="m-0 mt-2 text-[12px] text-muted-foreground" data-testid="default-domain-checked">
                Checked {settings.checked}.
            </p>
        {/if}

        {#if settings.can_update}
            <div class="mt-auto flex flex-wrap gap-2 pt-3">
                <Button variant="outline" size="sm" onclick={() => (editing = true)}>Change</Button>
                <Button variant="ghost" size="sm" disabled={working || settings.checking} onclick={check}>
                    Check again
                </Button>
                <Button variant="ghost" size="sm" class="text-destructive-strong" onclick={() => (turningOff = true)}>
                    Turn off
                </Button>
            </div>
        {/if}
    {/if}
</div>

<Dialog.Root bind:open={editing}>
    <Dialog.Content>
        <Form
            method="put"
            action={settings.update_href}
            options={{ preserveScroll: true }}
            onSuccess={() => (editing = false)}
        >
            {#snippet children({ errors, processing })}
                <Dialog.Header>
                    <Dialog.Title>
                        {settings.domain ? 'Change the default domain' : 'Set a default domain'}
                    </Dialog.Title>
                    <Dialog.Description>
                        Apps get their name under it, like <span class="font-mono text-[12px]">
                            blog.apps.example.com
                        </span>. Use a domain you own.
                    </Dialog.Description>
                </Dialog.Header>
                <div class="mt-4">
                    <Label for="default-domain-input" class="mb-1.5">Domain</Label>
                    <Input
                        id="default-domain-input"
                        name="domain"
                        required
                        value={settings.domain ?? ''}
                        placeholder="apps.example.com"
                        autocomplete="off"
                        spellcheck="false"
                        autocapitalize="off"
                        class="font-mono text-[13px]"
                        aria-invalid={errors.domain ? true : undefined}
                        aria-describedby="default-domain-hint"
                    />
                    <FieldError message={errors.domain} />
                    <p id="default-domain-hint" class="m-0 mt-2 text-[12px] text-muted-foreground">
                        {#if settings.cloudflare}
                            When Coresmith's Cloudflare token covers this domain, Coresmith adds each app's record
                            itself. Otherwise, point a wildcard record, like *.apps.example.com, at your server.
                        {:else}
                            Point a wildcard record, like *.apps.example.com, at your server. Or connect Cloudflare
                            under Address, and Coresmith adds each app's record itself.
                        {/if}
                    </p>
                </div>
                <Dialog.Footer>
                    <Button variant="ghost" type="button" onclick={() => (editing = false)}>Cancel</Button>
                    <Button type="submit" disabled={processing}>Save</Button>
                </Dialog.Footer>
            {/snippet}
        </Form>
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root bind:open={turningOff}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Turn off the default domain?</Dialog.Title>
            <Dialog.Description>
                New apps won't get an address on {settings.domain}. Apps that have one keep it until their next deploy.
            </Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" onclick={() => (turningOff = false)}>Keep it</Button>
            <Button variant="destructive" disabled={working} onclick={turnOff}>Turn off</Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
