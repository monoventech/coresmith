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

    let {
        database,
        url,
        sql,
        saved = $bindable(),
        open = $bindable(null),
        saving = $bindable(false),
        onpick,
        onback
    }: {
        database: string
        url: string
        sql: string
        saved: SavedQuery[]
        open?: string | null
        saving?: boolean
        onpick: (query: SavedQuery) => void
        onback: ((byKeyboard: boolean) => void) | null
    } = $props()

    let name = $state('')
    let deleting = $state(false)
    let doomed = $state('')
    let busy = $state(false)
    let error = $state<string | null>(null)
    let said = $state('')

    const opened = $derived(saved.find((query) => query.id === open) ?? null)
    const edited = $derived(opened !== null && sql.trim() !== opened.sql)

    $effect(() => {
        if (sql.trim() === '') {
            open = null
        }
    })

    async function send(method: 'POST' | 'PUT' | 'DELETE', done: string, body: Record<string, unknown> = {}) {
        busy = true
        said = ''

        const address = method === 'POST' ? url : `${url}/${open}`
        const reply = await ask<{ id: string; saved: SavedQuery[] }>(address, body, undefined, method)

        busy = false
        error = reply.trouble?.text ?? null

        if (reply.answer === null || reply.trouble) {
            return
        }

        saved = reply.answer.saved
        open = method === 'DELETE' ? null : reply.answer.id
        said = done
        saving = false
        deleting = false
        name = ''
    }

    function pick(id: string) {
        const query = saved.find((each) => each.id === id)

        if (query) {
            error = null
            said = ''
            onpick(query)
        }
    }
</script>

{#if saved.length > 0 || onback}
    <div class="border-b border-border px-4 py-2.5" data-testid="saved-queries">
        <div class="flex flex-wrap items-center gap-2">
            {#if saved.length > 0}
                <div class="w-64 max-sm:w-full">
                    <NativeSelect
                        aria-label="Saved queries"
                        placeholder="Saved queries"
                        class="h-9 text-[13px] max-sm:h-11"
                        value={open ?? ''}
                        options={saved.map((query) => ({ value: query.id, label: query.name }))}
                        onchange={(event) => pick((event.currentTarget as HTMLSelectElement).value)}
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
                        onclick={() => send('PUT', 'Saved.', { sql })}>{busy ? 'Saving…' : 'Save changes'}</Button
                    >
                {/if}
                <Button
                    variant="ghost"
                    size="sm"
                    class="max-sm:h-11"
                    aria-label="Delete {opened.name}"
                    onclick={() => {
                        error = null
                        doomed = opened.name
                        deleting = true
                    }}>Delete</Button
                >
            {/if}
            <p class="m-0 text-[12.5px] text-muted-foreground" role="status">{edited ? '' : said}</p>
            {#if onback}
                <Button
                    variant="ghost"
                    size="sm"
                    class="ml-auto max-sm:ml-0 max-sm:h-11"
                    onclick={(event) => onback(event.detail === 0)}>Put my SQL back</Button
                >
            {/if}
        </div>
        {#if !saving && !deleting}<FieldError message={error} />{/if}
    </div>
{/if}

<Dialog.Root bind:open={saving} onOpenChange={() => (error = null)}>
    <Dialog.Content>
        <form
            onsubmit={(event) => {
                event.preventDefault()
                void send('POST', 'Saved.', { name, sql })
            }}
        >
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
                    aria-invalid={error ? true : undefined}
                    bind:value={name}
                />
                <FieldError message={error} />
            </div>
            <Dialog.Footer>
                <Button variant="ghost" type="button" onclick={() => (saving = false)}>Cancel</Button>
                <Button type="submit" disabled={busy || name.trim() === ''}>{busy ? 'Saving…' : 'Save'}</Button>
            </Dialog.Footer>
        </form>
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root bind:open={deleting} onOpenChange={() => (error = null)}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Delete {doomed}?</Dialog.Title>
            <Dialog.Description
                >It goes for everyone who can open the data of {database}. The data itself stays as it is.</Dialog.Description
            >
        </Dialog.Header>
        <FieldError message={error} />
        <Dialog.Footer>
            <Button variant="ghost" type="button" onclick={() => (deleting = false)}>Keep it</Button>
            <Button variant="destructive" type="button" disabled={busy} onclick={() => send('DELETE', 'Deleted.')}
                >{busy ? 'Deleting…' : 'Delete it'}</Button
            >
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
