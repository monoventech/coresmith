<script module lang="ts">
    export const layout = {
        title: 'Reset your password',
        mark: 'password',
        description: 'Enter the email you sign in with to get a link for choosing a new password.'
    }
</script>

<script lang="ts">
    import AppHead from '@/components/AppHead.svelte'
    import InputError from '@/components/InputError.svelte'
    import TextLink from '@/components/TextLink.svelte'
    import { Button } from '@/components/ui/button'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import { Form } from '@inertiajs/svelte'

    let {
        status = '',
        canEmail = true,
        linkMinutes = 60
    }: { status?: string; canEmail?: boolean; linkMinutes?: number } = $props()
</script>

<AppHead title="Forgot password" />

{#if !canEmail}
    <p class="tint-warning mb-4 rounded-md border px-3.5 py-2.5 text-[13px]" role="status" data-testid="cannot-email">
        {#if status}
            Your link is ready, but this Coresmith can't send email yet. Ask an owner to pass it on. It works for {linkMinutes}
            minutes.
        {:else}
            This Coresmith can't send email yet. Create a link here, then ask an owner to pass it on to you.
        {/if}
    </p>
{:else if status}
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
            <Button type="submit" class="w-full" disabled={processing} data-test="email-password-reset-link-button"
                >{canEmail ? 'Send the reset link' : 'Create the reset link'}</Button
            >
            <p class="m-0 text-[13px] text-muted-foreground">
                Remembered it? <TextLink href={route('login')}>Sign in</TextLink>
            </p>
        </div>
    {/snippet}
</Form>
