<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import FieldError from '@/components/FieldError.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import { NativeSelect } from '@/components/ui/native-select'
    import type { SavedQuery } from '@/lib/databaseData'
    import { ask } from '@/lib/databaseData'
    import type { SqlDraft } from '@/lib/sqlDraft.svelte'
    import { onMount, tick } from 'svelte'

    let {
        database,
        url,
        draft,
        saved = $bindable([]),
        saving = $bindable(false),
        onpick,
        onback,
        onsaid,
        onlost
    }: {
        database: string
        url: string
        draft: SqlDraft
        saved?: SavedQuery[]
        saving?: boolean
        onpick: (query: SavedQuery) => void
        onback: (byKeyboard: boolean) => void
        onsaid: (what: string) => void
        onlost: () => void
    } = $props()

    type Reply = { id?: string; saved: SavedQuery[] }

    let name = $state('')
    let keeping = $state('')
    let doomed = $state<SavedQuery | null>(null)
    let deleting = $state(false)
    let busy = $state(false)
    let error = $state<string | null>(null)
    let dialogError = $state<string | null>(null)
    let picker = $state<HTMLSelectElement | null>(null)

    const opened = $derived(saved.find((query) => query.id === draft.query) ?? null)
    const edited = $derived(opened !== null && draft.sql.trim() !== opened.sql)

    onMount(() => {
        void read()
    })

    $effect(() => {
        if (saving) {
            name = ''
            dialogError = null
            keeping = draft.sql
        }
    })

    async function read() {
        const reply = await ask<Reply>(url)

        saved = reply.answer?.saved ?? saved
    }

    async function add(event: SubmitEvent) {
        event.preventDefault()
        busy = true

        const sql = keeping
        const reply = await ask<Reply>(url, { name, sql })

        busy = false
        dialogError = reply.trouble?.text ?? null

        if (reply.answer?.id && !reply.trouble) {
            saved = reply.answer.saved
            draft.stored(sql, reply.answer.id)
            saving = false
            onsaid(draft.query === reply.answer.id ? 'Saved.' : `Saved ${name.trim()}.`)
        }
    }

    async function change(query: SavedQuery) {
        const sql = draft.sql

        busy = true
        error = null

        const reply = await ask<Reply>(`${url}/${query.id}`, { sql, before: query.sql }, undefined, 'PUT')

        busy = false
        saved = reply.answer?.saved ?? saved

        if (reply.trouble) {
            error = reply.trouble.kind === 'gone' ? await lost(query) : reply.trouble.text

            return
        }

        if (draft.query === query.id) {
            draft.stored(sql, query.id)
            onsaid('Saved.')
        } else {
            onsaid(`Saved ${query.name}.`)
        }

        await settle()
    }

    async function remove(query: SavedQuery) {
        busy = true

        const reply = await ask<Reply>(`${url}/${query.id}`, {}, undefined, 'DELETE')

        busy = false

        if (reply.trouble && reply.trouble.kind !== 'gone') {
            dialogError = reply.trouble.text

            return
        }

        deleting = false
        draft.unstored(query.id)

        if (reply.answer) {
            saved = reply.answer.saved
        } else {
            await read()
        }

        onsaid(`Deleted ${query.name}.`)
        await settle()
    }

    async function lost(query: SavedQuery): Promise<string> {
        draft.unstored(query.id)
        await read()

        return `Someone else deleted ${query.name}. Your SQL is still here, so you can save it as a new query.`
    }

    async function settle() {
        await tick()

        if (document.activeElement === document.body || document.activeElement === null) {
            if (picker) {
                picker.focus()
            } else {
                onlost()
            }
        }
    }
</script>

{#if saved.length > 0 || draft.goesBack || error}
    <div class="border-b border-border px-4 py-2.5" data-testid="saved-queries">
        <div class="flex flex-wrap items-center gap-2">
            {#if saved.length > 0}
                <div class="w-64 max-sm:w-full">
                    <NativeSelect
                        bind:ref={picker}
                        aria-label="Saved queries"
                        placeholder="Saved queries"
                        class="h-9 text-[13px] max-sm:h-11"
                        value={draft.query ?? ''}
                        options={saved.map((query) => ({ value: query.id, label: query.name }))}
                        onchange={(event) => {
                            const query = saved.find(
                                (each) => each.id === (event.currentTarget as HTMLSelectElement).value
                            )

                            if (query) {
                                error = null
                                onpick(query)
                            }
                        }}
                    />
                </div>
            {/if}
            {#if opened}
                {#if edited}
                    <Button
                        variant="outline"
                        size="sm"
                        class="max-sm:h-11"
                        disabled={busy}
                        onclick={() => change(opened)}
                    >
                        {busy && !saving && !deleting ? 'Saving…' : 'Save changes'}
                    </Button>
                {/if}
                <Button
                    variant="ghost"
                    size="sm"
                    class="max-sm:h-11"
                    aria-label="Delete {opened.name}"
                    onclick={() => {
                        doomed = opened
                        dialogError = null
                        deleting = true
                    }}
                >
                    Delete
                </Button>
            {/if}
            {#if draft.goesBack}
                <Button
                    variant="ghost"
                    size="sm"
                    class="ml-auto max-sm:ml-0 max-sm:h-11"
                    onclick={(event) => {
                        error = null
                        onback(event.detail === 0)
                    }}
                >
                    Put my SQL back
                </Button>
            {/if}
        </div>
        <FieldError message={error} />
    </div>
{/if}

<Dialog.Root bind:open={saving}>
    <Dialog.Content>
        <form onsubmit={add}>
            <Dialog.Header>
                <Dialog.Title>Save this query</Dialog.Title>
                <Dialog.Description>Anyone who can open the data of {database} can use it.</Dialog.Description>
            </Dialog.Header>
            <div class="mt-4">
                <Label for="query-name" class="mb-1.5">Name</Label>
                <Input
                    id="query-name"
                    class="max-sm:h-11"
                    maxlength={80}
                    autocomplete="off"
                    placeholder="Orders this week"
                    aria-invalid={dialogError ? true : undefined}
                    bind:value={name}
                />
                <FieldError message={dialogError} />
            </div>
            <Dialog.Footer>
                <Button variant="ghost" type="button" onclick={() => (saving = false)}>Cancel</Button>
                <Button type="submit" disabled={busy || name.trim() === ''}>{busy ? 'Saving…' : 'Save'}</Button>
            </Dialog.Footer>
        </form>
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root bind:open={deleting}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title class="wrap-anywhere">Delete {doomed?.name}?</Dialog.Title>
            <Dialog.Description>
                This removes it for everyone who can open the data of {database}. The data itself stays as it is.
            </Dialog.Description>
        </Dialog.Header>
        <FieldError message={dialogError} />
        <Dialog.Footer>
            <Button variant="ghost" type="button" onclick={() => (deleting = false)}>Keep it</Button>
            <Button variant="destructive" type="button" disabled={busy} onclick={() => doomed && remove(doomed)}>
                {busy ? 'Deleting…' : 'Delete it'}
            </Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
