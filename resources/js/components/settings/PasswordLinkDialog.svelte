<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { router } from '@inertiajs/svelte'
    import { untrack } from 'svelte'

    let {
        open = $bindable(false),
        teamId,
        member,
        minutes
    }: {
        open: boolean
        teamId: string
        member: { id: string; name: string; password_command: string | null } | null
        minutes: number
    } = $props()

    const command = $derived(member?.password_command ?? null)

    let link = $state<string | null>(null)
    let creating = $state(false)
    let copied = $state(false)
    let copyFailed = $state(false)

    $effect(() => {
        if (open) {
            untrack(() => {
                link = null
                copied = false
                copyFailed = false
            })
        }
    })

    function create() {
        if (!member) {
            return
        }

        router.post(
            route('teams.members.password-link', [teamId, member.id]),
            {},
            {
                preserveScroll: true,
                onStart: () => (creating = true),
                onSuccess: (page) => (link = page.flash.passwordLink ?? null),
                onFinish: () => (creating = false)
            }
        )
    }

    async function copy() {
        if (!link) {
            return
        }

        try {
            await navigator.clipboard.writeText(link)
            copyFailed = false
            copied = true
            setTimeout(() => (copied = false), 2000)
        } catch {
            copied = false
            copyFailed = true
        }
    }
</script>

<Dialog.Root bind:open>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>{link ? `Reset link for ${member?.name}` : `Reset ${member?.name}'s password?`}</Dialog.Title>
            <Dialog.Description>
                {#if link}
                    Send it to them privately, because whoever opens it can choose the password. It works once, for {minutes}
                    minutes.
                {:else if command}
                    They're also in a team you don't own, so their link comes from Coresmith's server. Run this there,
                    then send them the link it prints.
                {:else}
                    Coresmith can't send email yet, so you get a link to pass on. They choose a new password with it,
                    and their old one works until they do.
                {/if}
            </Dialog.Description>
        </Dialog.Header>
        {#if link}
            <code
                class="mt-4 block rounded-md bg-muted px-3 py-2 font-mono text-[12px] break-all select-all"
                data-testid="password-link"
            >
                {link}
            </code>
            {#if copyFailed}
                <p class="m-0 mt-2 text-[12px] text-destructive-strong" role="status">
                    The link could not be copied here. Select it and copy it yourself.
                </p>
            {/if}
        {:else if command}
            <code
                class="mt-4 block rounded-md bg-muted px-3 py-2 font-mono text-[12px] wrap-anywhere select-all"
                data-testid="password-command"
            >
                {command}
            </code>
        {/if}
        <Dialog.Footer>
            {#if command}
                <Button onclick={() => (open = false)}>Done</Button>
            {:else if link}
                <Button variant="ghost" onclick={() => (open = false)}>Done</Button>
                <Button onclick={copy}>{copied ? 'Copied' : 'Copy link'}</Button>
            {:else}
                <Button variant="ghost" onclick={() => (open = false)}>Cancel</Button>
                <Button disabled={creating} onclick={create}>{creating ? 'Creating…' : 'Create the link'}</Button>
            {/if}
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
