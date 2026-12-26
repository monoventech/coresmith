<script lang="ts">
    import AppHead from '@/components/AppHead.svelte'
    import InputError from '@/components/InputError.svelte'
    import TextLink from '@/components/TextLink.svelte'
    import { Button } from '@/components/ui/button'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import { Form, setLayoutProps } from '@inertiajs/svelte'

    let { status = '', serverCommand = null }: { status?: string; serverCommand?: string | null } = $props()

    $effect(() => {
        setLayoutProps({
            title: 'Reset your password',
            mark: 'password',
            description: serverCommand
                ? "This Coresmith can't send email yet, so ask an owner for a reset link."
                : 'Enter the email you sign in with to get a link for choosing a new password.'
        })
    })
</script>

<AppHead title="Forgot password" />

{#if serverCommand}
    <div class="flex flex-col gap-4 text-[13.5px]" data-testid="cannot-email">
        <p class="m-0">
            They open <span class="font-medium">Settings, Team</span> and choose the key next to your name. The link lets
            you choose a new password.
        </p>
        <div>
            <p class="m-0 mb-1.5">The only owner? Create the link on Coresmith's server, with your own address:</p>
            <code
                class="block rounded-md bg-muted px-3 py-2 font-mono text-[12px] wrap-anywhere select-all"
                data-testid="server-command"
            >
                {serverCommand}
            </code>
        </div>
        <p class="m-0 text-[13px] text-muted-foreground">
            Remembered it? <TextLink href={route('login')}>Sign in</TextLink>
        </p>
    </div>
{:else}
    {#if status}
        <p class="tint-success mb-4 rounded-md border px-3.5 py-2.5 text-[13px]">{status}</p>
    {/if}

    <Form method="post" action={route('password.email')}>
        {#snippet children({ errors, processing })}
            <div class="flex flex-col gap-4">
                <div>
                    <Label for="email" class="mb-1.5">Email address</Label>
                    <Input
                        id="email"
                        type="email"
                        name="email"
                        autocomplete="email"
                        placeholder="you@example.com"
                        aria-invalid={errors.email ? true : undefined}
                    />
                    <InputError message={errors.email} />
                </div>
                <Button type="submit" class="w-full" disabled={processing} data-test="email-password-reset-link-button">
                    Send the reset link
                </Button>
                <p class="m-0 text-[13px] text-muted-foreground">
                    Remembered it? <TextLink href={route('login')}>Sign in</TextLink>
                </p>
            </div>
        {/snippet}
    </Form>
{/if}
