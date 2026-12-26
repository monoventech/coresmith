<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import FieldError from '@/components/FieldError.svelte'
    import Pager from '@/components/Pager.svelte'
    import StateDot from '@/components/StateDot.svelte'
    import { Button, buttonVariants } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import * as DropdownMenu from '@/components/ui/dropdown-menu'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import { NativeSelect } from '@/components/ui/native-select'
    import * as RadioGroup from '@/components/ui/radio-group'
    import type { CheckInSettings, CheckInSettingsRow, Watches } from '@/lib/check-ins'
    import { cronLine } from '@/lib/check-ins'
    import { toneText } from '@/lib/fleet'
    import { cn } from '@/lib/utils'
    import { router } from '@inertiajs/svelte'
    import { EllipsisVertical } from '@lucide/svelte'
    import { untrack } from 'svelte'

    let { checkIns }: { checkIns: CheckInSettings } = $props()

    const DAY = 1440

    const WATCHES: { value: Watches; label: string; about: string }[] = [
        { value: 'machine', label: 'The machine', about: 'Calls every minute while it is on and online.' },
        { value: 'program', label: 'A program on it', about: 'Calls every minute while the program is running.' },
        { value: 'job', label: 'A scheduled job', about: 'Calls when the job finishes without an error.' }
    ]

    let formOpen = $state(false)
    let editing = $state<CheckInSettingsRow | null>(null)
    let name = $state('')
    let wait = $state('5')
    let who = $state('me')
    let errors = $state<Record<string, string>>({})
    let saving = $state(false)
    let linkOf = $state<string | null>(null)
    let watches = $state<Watches>('machine')
    let program = $state('')
    let copied = $state<'link' | 'line' | null>(null)
    let asking = $state<{ row: CheckInSettingsRow; what: 'delete' | 'renew' } | null>(null)

    const shown = $derived(checkIns.rows.find((row) => row.id === linkOf) ?? null)
    const line = $derived(shown?.link ? cronLine(shown.link, watches, program) : '')
    const tooSoon = $derived(watches === 'job' && (shown?.quiet_after_minutes ?? DAY) < DAY)

    $effect(() => {
        const opened = checkIns.opened

        if (opened !== null) {
            untrack(() => showLink(opened))
        }
    })

    function showLink(id: string) {
        linkOf = id
        watches = 'machine'
        program = ''
        copied = null
    }

    function edit(row: CheckInSettingsRow | null) {
        editing = row
        name = row?.name ?? ''
        wait = String(row?.quiet_after_minutes ?? 5)
        who = row && !row.only_creator ? 'everyone' : 'me'
        errors = {}
        formOpen = true
    }

    function save(event: SubmitEvent) {
        event.preventDefault()
        const values = { name, quiet_after_minutes: Number(wait), only_creator: who === 'me' }
        const options = {
            preserveScroll: true,
            onStart: () => (saving = true),
            onSuccess: () => (formOpen = false),
            onError: (failed: Record<string, string>) => (errors = failed),
            onFinish: () => (saving = false)
        }

        if (editing) {
            router.put(route('settings.check-ins.update', editing.id), values, options)
        } else {
            router.post(route('settings.check-ins.store'), values, options)
        }
    }

    function pause(row: CheckInSettingsRow) {
        router.put(
            route('settings.check-ins.pause', row.id),
            { paused: row.state.key !== 'paused' },
            { preserveScroll: true }
        )
    }

    function confirm() {
        if (!asking) {
            return
        }

        const { row, what } = asking
        const options = {
            preserveScroll: true,
            onStart: () => (saving = true),
            onFinish: () => ((saving = false), (asking = null))
        }

        if (what === 'delete') {
            router.delete(route('settings.check-ins.destroy', row.id), options)
        } else {
            router.post(route('settings.check-ins.renew', row.id), {}, options)
        }
    }

    async function copy(what: 'link' | 'line', text: string) {
        await navigator.clipboard.writeText(text)
        copied = what
        setTimeout(() => (copied = null), 2000)
    }

    function detail(row: CheckInSettingsRow): string {
        return [
            row.last === null ? 'Never called' : `Last call ${row.last}`,
            row.state.key === 'paused' ? null : `email after ${row.waits}`,
            row.creator === null ? null : `added by ${row.creator}`
        ]
            .filter(Boolean)
            .join('\u00a0· ')
    }
</script>

<section
    id="check-ins"
    tabindex="-1"
    class="max-w-165 scroll-mt-6 overflow-hidden rounded-xl border border-border bg-card outline-none"
    aria-labelledby="check-ins-title"
    data-testid="check-ins-card"
>
    <div class="flex flex-wrap items-start justify-between gap-x-6 gap-y-3 px-5.5 py-4.5">
        <div class="min-w-0 flex-1 basis-80">
            <h2 id="check-ins-title" class="type-h3 m-0">Check-in links</h2>
            <p class="m-0 mt-1 text-[12.5px] text-pretty text-muted-foreground">
                For a machine or a program Coresmith doesn't run, such as a Raspberry Pi at home. It calls its own link,
                and you get an email when the calls stop.
            </p>
        </div>
        {#if checkIns.can_add}
            <Button variant="outline" size="sm" class="max-sm:min-h-11 max-sm:w-full" onclick={() => edit(null)}>
                Add a check-in link
            </Button>
        {/if}
    </div>

    {#each checkIns.rows as row (row.id)}
        <div
            class="flex min-h-14 flex-wrap items-center gap-x-3 gap-y-2 border-t border-border px-5.5 py-2.5"
            data-testid="check-in"
        >
            <div class="min-w-0 flex-1 basis-60">
                <p class="m-0 flex flex-wrap items-center gap-x-2.5 gap-y-0.5">
                    <span class="font-mono text-[14px] font-medium wrap-anywhere">{row.name}</span>
                    <span
                        class={cn(
                            'inline-flex items-center gap-1.5 text-[12.5px] font-medium',
                            toneText(row.state.tone)
                        )}
                    >
                        <StateDot tone={row.state.tone} state={row.state.key} size="sm" />{row.state.label}
                    </span>
                </p>
                <p class="m-0 mt-0.5 text-[12.5px] text-muted-foreground">{detail(row)}</p>
            </div>
            {#if row.link}
                <div class="flex items-center gap-2 max-sm:w-full max-sm:justify-end">
                    <Button
                        variant="outline"
                        size="sm"
                        class="max-sm:min-h-11"
                        aria-label="Show link for {row.name}"
                        onclick={() => showLink(row.id)}
                    >
                        Show link
                    </Button>
                    <DropdownMenu.Root>
                        <DropdownMenu.Trigger
                            class={cn(
                                buttonVariants({ variant: 'ghost', size: 'icon-sm' }),
                                'max-sm:size-11 pointer-coarse:size-11'
                            )}
                            aria-label="More for {row.name}"
                        >
                            <EllipsisVertical class="size-4" aria-hidden="true" />
                        </DropdownMenu.Trigger>
                        <DropdownMenu.Content align="end">
                            <DropdownMenu.Item onSelect={() => edit(row)}>Change</DropdownMenu.Item>
                            <DropdownMenu.Item onSelect={() => pause(row)}>
                                {row.state.key === 'paused' ? 'Resume' : 'Pause'}
                            </DropdownMenu.Item>
                            <DropdownMenu.Item onSelect={() => (asking = { row, what: 'renew' })}>
                                Make a new link
                            </DropdownMenu.Item>
                            <DropdownMenu.Item
                                variant="destructive"
                                onSelect={() => (asking = { row, what: 'delete' })}
                            >
                                Delete
                            </DropdownMenu.Item>
                        </DropdownMenu.Content>
                    </DropdownMenu.Root>
                </div>
            {/if}
        </div>
    {:else}
        <p class="m-0 border-t border-border px-5.5 py-4 text-[13px] text-muted-foreground">No check-in links yet.</p>
    {/each}
    {#if checkIns.rows.length > 0}
        <Pager
            pages={checkIns.pages}
            label="Check-in pages"
            noun="check-in links"
            order="name"
            class="border-t border-border px-5.5 py-3"
        />
    {/if}
</section>

<Dialog.Root bind:open={formOpen}>
    <Dialog.Content class="sm:max-w-110">
        <form onsubmit={save} class="flex flex-col gap-4">
            <Dialog.Header>
                <Dialog.Title>{editing ? `Change ${editing.name}` : 'Add a check-in link'}</Dialog.Title>
                <Dialog.Description>
                    {editing ? 'Its link stays the same.' : 'You get its link next, with a line to put on the machine.'}
                </Dialog.Description>
            </Dialog.Header>
            <div>
                <Label for="check-in-name" class="mb-1.5">Name</Label>
                <Input
                    id="check-in-name"
                    bind:value={name}
                    required
                    maxlength={60}
                    autocomplete="off"
                    placeholder="raspberry-pi"
                    aria-invalid={errors.name ? true : undefined}
                />
                <FieldError message={errors.name} />
            </div>
            <div>
                <Label for="check-in-wait" class="mb-1.5">Email after</Label>
                <NativeSelect
                    id="check-in-wait"
                    bind:value={wait}
                    options={checkIns.waits.map((option) => ({
                        value: option.value,
                        label: `${option.label} without a call`
                    }))}
                />
                <FieldError message={errors.quiet_after_minutes} />
            </div>
            <div>
                <Label for="check-in-who" class="mb-1.5">Who gets the email</Label>
                <NativeSelect
                    id="check-in-who"
                    bind:value={who}
                    options={[
                        {
                            value: 'me',
                            label: editing?.creator ? `Only ${editing.creator}, who added it` : 'Only me'
                        },
                        { value: 'everyone', label: 'Everyone in the team who can see it' }
                    ]}
                />
            </div>
            <Dialog.Footer>
                <Button variant="ghost" type="button" onclick={() => (formOpen = false)}>Cancel</Button>
                <Button type="submit" disabled={saving}>{editing ? 'Save' : 'Add link'}</Button>
            </Dialog.Footer>
        </form>
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root open={shown !== null} onOpenChange={(open) => !open && (linkOf = null)}>
    <Dialog.Content class="sm:max-w-150">
        {#if shown?.link}
            {const link = $derived(shown.link)}
            <Dialog.Header>
                <Dialog.Title>Link for {shown.name}</Dialog.Title>
                <Dialog.Description>
                    Anyone with it can check in, so treat it like a password. It can't do anything else.
                </Dialog.Description>
            </Dialog.Header>
            <div class="mt-4 flex min-w-0 flex-col gap-4">
                <div class="flex items-center gap-2">
                    <code
                        class="min-w-0 flex-1 truncate rounded-md border border-border bg-muted px-3 py-2 font-mono text-[12.5px]"
                        data-testid="check-in-link"
                    >
                        {link}
                    </code>
                    <Button variant="outline" size="sm" class="max-sm:min-h-11" onclick={() => copy('link', link)}>
                        {copied === 'link' ? 'Copied' : 'Copy link'}
                    </Button>
                </div>
                <div>
                    <p id="check-in-watches" class="m-0 mb-2 text-[13px] font-medium">What should it watch?</p>
                    <RadioGroup.Root bind:value={watches} aria-labelledby="check-in-watches" class="gap-2">
                        {#each WATCHES as option (option.value)}
                            <label
                                class={cn(
                                    'flex cursor-pointer items-start gap-3 rounded-md border px-3.5 py-2.5 hover:bg-muted',
                                    watches === option.value ? 'option-selected' : 'border-border'
                                )}
                            >
                                <RadioGroup.Item
                                    value={option.value}
                                    class="mt-0.5"
                                    aria-labelledby="watch-{option.value}"
                                    aria-describedby="watch-{option.value}-about"
                                />
                                <span class="flex min-w-0 flex-col">
                                    <span id="watch-{option.value}" class="text-[13.5px] font-medium">
                                        {option.label}
                                    </span>
                                    <span id="watch-{option.value}-about" class="text-[12.5px] text-muted-foreground">
                                        {option.about}
                                    </span>
                                </span>
                            </label>
                        {/each}
                    </RadioGroup.Root>
                </div>
                {#if watches !== 'machine'}
                    <div>
                        <Label for="check-in-program" class="mb-1.5">
                            {watches === 'program' ? 'Part of its command' : 'The command the job runs'}
                        </Label>
                        <Input
                            id="check-in-program"
                            bind:value={program}
                            autocomplete="off"
                            spellcheck={false}
                            class="font-mono text-[13px]"
                            placeholder={watches === 'program' ? 'amp --no-tui' : '/home/me/backup.sh'}
                        />
                    </div>
                {/if}
                {#if tooSoon}
                    {const row = $derived(shown)}
                    <div
                        class="tint-warning flex flex-wrap items-center justify-between gap-2 rounded-lg border px-3.5 py-2.5 text-[13px]"
                        role="status"
                        data-testid="check-in-too-soon"
                    >
                        <p class="m-0 min-w-0 flex-1 basis-60">
                            This link emails after {shown.waits} without a call, and the line below runs once a day. Change
                            it to a day or longer.
                        </p>
                        <Button
                            variant="outline"
                            size="sm"
                            class="max-sm:min-h-11"
                            onclick={() => (edit(row), (linkOf = null))}
                        >
                            Change
                        </Button>
                    </div>
                {/if}
                <div>
                    <div class="mb-1.5 flex flex-wrap items-center justify-between gap-2">
                        <p class="m-0 text-[13px]">
                            On the machine, run <code class="font-mono text-[12.5px]">crontab -e</code> and add this line.
                        </p>
                        <Button variant="outline" size="sm" class="max-sm:min-h-11" onclick={() => copy('line', line)}>
                            {copied === 'line' ? 'Copied' : 'Copy line'}
                        </Button>
                    </div>
                    <pre
                        class="terminal m-0 p-3 text-[12px] wrap-anywhere whitespace-pre-wrap"
                        data-testid="check-in-line">{line}</pre>
                </div>
            </div>
            <Dialog.Footer>
                <Button onclick={() => (linkOf = null)}>Done</Button>
            </Dialog.Footer>
            <span class="sr-only" role="status">{copied === null ? '' : 'Copied.'}</span>
        {/if}
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root open={asking !== null} onOpenChange={(open) => !open && (asking = null)}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>
                {asking?.what === 'delete' ? `Delete ${asking.row.name}?` : `Make a new link for ${asking?.row.name}?`}
            </Dialog.Title>
            <Dialog.Description>
                {asking?.what === 'delete'
                    ? 'Its link stops working and the emails stop. Take the line off the machine too.'
                    : 'The old link stops working at once, so put the new one on the machine.'}
            </Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" onclick={() => (asking = null)}>Keep it</Button>
            <Button variant={asking?.what === 'delete' ? 'destructive' : 'default'} disabled={saving} onclick={confirm}>
                {asking?.what === 'delete' ? 'Delete' : 'Make a new link'}
            </Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
