<script module lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    export type EmailSettings = {
        state: 'saved' | 'file' | 'off'
        host: string | null
        port: number | null
        username: string | null
        from: string | null
        failure: { reason: string; when: string | null } | null
        in_file: boolean
    }
</script>

<script lang="ts">
    import FieldError from '@/components/FieldError.svelte'
    import PasswordInput from '@/components/PasswordInput.svelte'
    import { Badge } from '@/components/ui/badge'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import { Form, router } from '@inertiajs/svelte'
    import { tick } from 'svelte'

    let { settings, canManage }: { settings: EmailSettings; canManage: boolean } = $props()

    let editing = $state(false)
    let turningOff = $state(false)
    let testing = $state(false)
    let working = $state(false)

    const on = $derived(settings.state !== 'off')
    const keepsPassword = $derived(settings.state === 'saved' && settings.username !== null)

    async function showFirstError() {
        await tick()
        document.querySelector<HTMLElement>('#email-fields [aria-invalid="true"]')?.focus()
    }

    function sendTest() {
        testing = true
        router.post(route('settings.email.test'), {}, { preserveScroll: true, onFinish: () => (testing = false) })
    }

    function turnOff() {
        working = true
        router.delete(route('settings.email.destroy'), {
            preserveScroll: true,
            onFinish: () => ((working = false), (turningOff = false))
        })
    }
</script>

<div
    id="email"
    class="flex h-full scroll-mt-24 flex-col rounded-xl border border-border bg-card px-5.5 py-5"
    data-testid="email-card"
>
    <div class="mb-1 flex flex-wrap items-center gap-2.5">
        <h3 class="type-h3 m-0">Email</h3>
        {#if !on}
            <Badge variant="warning">Not set up</Badge>
        {:else if !settings.failure}
            <Badge variant="success">On</Badge>
        {/if}
    </div>
    <p class="mb-3 text-[12.5px] text-muted-foreground">
        {#if settings.state === 'off'}
            Coresmith can't send email yet. Alerts and password resets go nowhere, and you send invitation links
            yourself.
            {#if !canManage}An owner can set it up.{/if}
        {:else if settings.state === 'file'}
            Alerts, invitations and password resets go out with the settings in Coresmith's
            <span class="font-mono text-[12px]">.env</span> file. Settings you save here are used instead.
        {:else}
            Alerts, invitations and password resets go out through this mail server.
        {/if}
    </p>
    {#if on}
        <div class="font-mono text-[12.5px] leading-[1.9] text-muted-foreground" data-testid="email-server">
            {#if settings.host}
                <div class="wrap-anywhere">server, {settings.host}:{settings.port}</div>
            {/if}
            <div class="wrap-anywhere">from, {settings.from}</div>
        </div>
        {#if settings.failure}
            <p
                class="m-0 mt-1.5 text-[12.5px] wrap-anywhere text-destructive-strong"
                role="alert"
                data-testid="email-failure"
            >
                The last email didn't go through{settings.failure.when ? `, ${settings.failure.when}` : ''}. {settings
                    .failure.reason}
            </p>
        {/if}
    {/if}
    {#if canManage}
        <div class="mt-auto flex flex-wrap gap-2 pt-3">
            <Button variant="outline" size="sm" onclick={() => (editing = true)}
                >{on ? 'Change' : 'Set up email'}</Button
            >
            {#if on}
                <Button variant="ghost" size="sm" disabled={testing} onclick={sendTest}
                    >{testing ? 'Sending…' : 'Send a test'}</Button
                >
            {/if}
            {#if settings.state === 'saved'}
                <Button variant="ghost" size="sm" class="text-destructive-strong" onclick={() => (turningOff = true)}
                    >Turn off</Button
                >
            {/if}
        </div>
    {/if}
</div>

<Dialog.Root bind:open={editing}>
    <Dialog.Content class="max-h-[calc(100dvh-2rem)] overflow-y-auto">
        <Form
            method="put"
            action={route('settings.email.update')}
            options={{ preserveScroll: true }}
            onSuccess={() => (editing = false)}
            onError={showFirstError}
        >
            {#snippet children({ errors, processing })}
                <Dialog.Header>
                    <Dialog.Title>{on ? 'Change email settings' : 'Set up email'}</Dialog.Title>
                    <Dialog.Description
                        >Your email provider lists these under SMTP. Coresmith sends you a test and saves only if it
                        goes through.</Dialog.Description
                    >
                </Dialog.Header>
                <div id="email-fields" class="mt-4 flex flex-col gap-3">
                    <div class="grid grid-cols-[minmax(0,1fr)_4.75rem] items-start gap-3">
                        <div>
                            <Label for="email-host" class="mb-1.5">Mail server</Label>
                            <Input
                                id="email-host"
                                name="host"
                                value={settings.host ?? ''}
                                required
                                placeholder="smtp.example.com"
                                autocomplete="off"
                                autocapitalize="off"
                                spellcheck="false"
                                class="font-mono text-[13px]"
                                aria-invalid={errors.host ? true : undefined}
                                aria-describedby={errors.host ? 'email-server-error' : undefined}
                            />
                        </div>
                        <div>
                            <Label for="email-port" class="mb-1.5">Port</Label>
                            <Input
                                id="email-port"
                                name="port"
                                value={settings.port ?? 587}
                                required
                                inputmode="numeric"
                                autocomplete="off"
                                class="font-mono text-[13px]"
                                aria-invalid={errors.port ? true : undefined}
                                aria-describedby={errors.port ? 'email-server-error' : undefined}
                            />
                        </div>
                        {#if errors.host || errors.port}
                            <div id="email-server-error" class="col-span-2 -mt-3">
                                <FieldError message={errors.host ?? errors.port} />
                            </div>
                        {/if}
                    </div>
                    <div>
                        <Label for="email-username" class="mb-1.5">Username</Label>
                        <Input
                            id="email-username"
                            name="username"
                            value={settings.username ?? ''}
                            autocomplete="off"
                            autocapitalize="off"
                            spellcheck="false"
                            class="font-mono text-[13px]"
                            aria-invalid={errors.username ? true : undefined}
                            aria-describedby={errors.username ? 'email-username-error' : undefined}
                        />
                        <div id="email-username-error"><FieldError message={errors.username} /></div>
                    </div>
                    <div>
                        <Label for="email-password" class="mb-1.5">Password</Label>
                        <PasswordInput
                            id="email-password"
                            name="password"
                            placeholder={keepsPassword ? 'Saved, never shown' : ''}
                            autocomplete="new-password"
                            class="font-mono text-[13px]"
                            aria-invalid={errors.password ? true : undefined}
                            aria-describedby={errors.password ? 'email-password-error' : undefined}
                        />
                        <div id="email-password-error"><FieldError message={errors.password} /></div>
                    </div>
                    <div>
                        <Label for="email-from" class="mb-1.5">Send from</Label>
                        <Input
                            id="email-from"
                            name="from"
                            type="email"
                            value={settings.from ?? ''}
                            required
                            placeholder="coresmith@example.com"
                            autocomplete="off"
                            autocapitalize="off"
                            spellcheck="false"
                            class="font-mono text-[13px]"
                            aria-invalid={errors.from ? true : undefined}
                            aria-describedby={errors.from ? 'email-from-error' : 'email-from-hint'}
                        />
                        {#if errors.from}
                            <div id="email-from-error"><FieldError message={errors.from} /></div>
                        {:else}
                            <p id="email-from-hint" class="m-0 mt-2 text-[12px] text-muted-foreground">
                                Use an address your provider lets you send from.
                            </p>
                        {/if}
                    </div>
                </div>
                <Dialog.Footer>
                    <Button variant="ghost" type="button" onclick={() => (editing = false)}>Cancel</Button>
                    <Button type="submit" disabled={processing}
                        >{processing ? 'Sending a test…' : 'Save and send a test'}</Button
                    >
                </Dialog.Footer>
            {/snippet}
        </Form>
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root bind:open={turningOff}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Turn off email?</Dialog.Title>
            <Dialog.Description
                >{settings.in_file
                    ? 'Coresmith goes back to the email settings in its .env file.'
                    : "Alerts and password resets stop, and you send invitation links yourself. To turn it back on, you'll need the password again."}</Dialog.Description
            >
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" type="button" onclick={() => (turningOff = false)}>Keep it on</Button>
            <Button variant="destructive" disabled={working} onclick={turnOff}
                >{working ? 'Turning off…' : 'Turn off'}</Button
            >
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
