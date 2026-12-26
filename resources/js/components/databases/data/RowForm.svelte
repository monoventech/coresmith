<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import DataTrouble from '@/components/databases/data/DataTrouble.svelte'
    import { Button } from '@/components/ui/button'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import { NativeSelect } from '@/components/ui/native-select'
    import { Textarea } from '@/components/ui/textarea'
    import type { Cell, GridColumn, Trouble } from '@/lib/databaseData'
    import { choicesOf, longType, oneLineEnding, writable } from '@/lib/databaseData'
    import type { Snippet } from 'svelte'
    import { untrack } from 'svelte'

    let {
        columns,
        engine,
        row = null,
        longest,
        trouble,
        busy,
        onsave,
        oncancel,
        typed = $bindable(false),
        action
    }: {
        columns: GridColumn[]
        engine: string
        row?: Cell[] | null
        longest: number
        trouble: Trouble | null
        busy: boolean
        onsave: (set: Record<string, Cell>) => void
        oncancel: () => void
        typed?: boolean
        action?: Snippet
    } = $props()

    type Field = { state: 'default' | 'null' | 'text'; text: string }

    const PREFIX = 'row-field-'
    let fields = $state<Field[]>(
        untrack(() =>
            columns.map((_, index) => {
                const value = row?.[index] ?? null

                return row === null
                    ? { state: 'default', text: '' }
                    : { state: value === null ? 'null' : 'text', text: value ?? '' }
            })
        )
    )

    const was = (index: number) => row?.[index] ?? null
    const fixed = (column: GridColumn, index: number) =>
        !writable(column.type, engine) || (was(index)?.length ?? 0) >= longest || !oneLineEnding(was(index) ?? '')
    const now = (field: Field, index: number): Cell => {
        if (field.state === 'null') {
            return null
        }

        return was(index)?.includes('\r\n') ? field.text.replaceAll('\r\n', '\n').replaceAll('\n', '\r\n') : field.text
    }
    const set = $derived(
        Object.fromEntries(
            columns.flatMap((column, index) => {
                const field = fields[index]
                const same = row === null ? field.state === 'default' : now(field, index) === was(index)

                return same || fixed(column, index) ? [] : [[column.name, now(field, index)]]
            })
        )
    )

    $effect(() => {
        typed = Object.keys(set).length > 0
    })

    function turn(index: number, state: 'default' | 'null') {
        const field = fields[index]
        fields[index] = { ...field, state: field.state === state ? (row === null ? 'default' : 'text') : state }
    }

    const hintOf = (field: Field) =>
        field.state === 'null' ? 'NULL' : field.state === 'default' ? 'Default' : 'Empty text'
</script>

<form
    class="flex min-h-0 flex-1 flex-col"
    onsubmit={(event) => {
        event.preventDefault()
        onsave(set)
    }}
    data-testid="row-form"
>
    <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-5 pb-6">
        {#each columns as column, index (column.name)}
            {const field = $derived(fields[index])}
            {const choices = $derived(choicesOf(column.type, engine))}
            <div class="border-b border-border py-3 last:border-b-0">
                <div class="flex min-h-7 items-center gap-2 text-[12.5px]">
                    {#if fixed(column, index)}
                        <span class="min-w-0 truncate font-mono font-medium">{column.name}</span>
                    {:else}
                        <Label for="{PREFIX}{index}" class="min-w-0 truncate font-mono text-[12.5px] font-medium">
                            {column.name}
                        </Label>
                    {/if}
                    <span class="min-w-0 truncate text-muted-foreground" title={column.type}>{column.type}</span>
                    {#if !fixed(column, index)}
                        <button
                            type="button"
                            aria-pressed={field.state === 'null'}
                            aria-label="{column.name} is NULL"
                            class="focus-ring ml-auto h-7 cursor-pointer rounded-md border border-border px-2 font-mono text-[12px] text-muted-foreground aria-pressed:border-ring/40 aria-pressed:bg-muted aria-pressed:text-foreground max-sm:h-11 max-sm:px-3"
                            onclick={() => turn(index, 'null')}
                        >
                            NULL
                        </button>
                    {/if}
                </div>
                <div class="mt-1.5">
                    {#if fixed(column, index)}
                        <p class="m-0 text-[12.5px] text-muted-foreground">
                            {row === null ? 'Left at its default.' : "It can't be changed here."}
                        </p>
                    {:else if choices}
                        <NativeSelect
                            id="{PREFIX}{index}"
                            class="h-10 font-mono text-[13px] max-sm:h-11"
                            value={field.state === 'text' ? field.text : ''}
                            options={[
                                ...(field.state === 'text' && choices.includes(field.text)
                                    ? []
                                    : [{ value: '', label: hintOf(field), disabled: true }]),
                                ...choices
                            ]}
                            onchange={(event) =>
                                (fields[index] = {
                                    state: 'text',
                                    text: (event.currentTarget as HTMLSelectElement).value
                                })}
                        />
                    {:else if longType(column.type) || was(index)?.includes('\n')}
                        <Textarea
                            id="{PREFIX}{index}"
                            rows={Math.min(
                                10,
                                Math.max(1, Math.ceil(field.text.length / 60), field.text.split('\n').length)
                            )}
                            class="min-h-10 font-mono text-[13px]"
                            placeholder={hintOf(field)}
                            autocapitalize="off"
                            autocomplete="off"
                            spellcheck="false"
                            value={field.state === 'text' ? field.text : ''}
                            oninput={(event) =>
                                (fields[index] = {
                                    state: 'text',
                                    text: (event.currentTarget as HTMLTextAreaElement).value
                                })}
                        />
                    {:else}
                        <Input
                            id="{PREFIX}{index}"
                            class="font-mono text-[13px] max-sm:h-11"
                            placeholder={hintOf(field)}
                            autocapitalize="off"
                            autocomplete="off"
                            spellcheck="false"
                            value={field.state === 'text' ? field.text : ''}
                            oninput={(event) =>
                                (fields[index] = {
                                    state: 'text',
                                    text: (event.currentTarget as HTMLInputElement).value
                                })}
                        />
                    {/if}
                </div>
            </div>
        {/each}
    </div>
    <div class="flex shrink-0 flex-col gap-4 border-t border-border px-5 py-4">
        {#if trouble}
            <!-- svelte-ignore a11y_no_noninteractive_tabindex -->
            <div
                class="focus-ring max-h-60 overflow-y-auto rounded-xl"
                role="group"
                aria-label="Why it wasn't saved"
                tabindex="0"
            >
                <DataTrouble {trouble} {action} />
            </div>
        {/if}
        <div class="flex items-center justify-end gap-2">
            <Button type="button" variant="ghost" class="max-sm:h-11" disabled={busy} onclick={oncancel}>Cancel</Button>
            <Button type="submit" class="max-sm:h-11 max-sm:flex-1" disabled={busy || (row !== null && !typed)}>
                {busy ? 'Saving…' : row === null ? 'Add the row' : 'Save'}
            </Button>
        </div>
    </div>
</form>
