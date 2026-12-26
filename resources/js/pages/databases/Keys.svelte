<script module lang="ts">
    export const layout = { detail: true }
</script>

<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import AppHead from '@/components/AppHead.svelte'
    import BackLink from '@/components/BackLink.svelte'
    import DataTrouble from '@/components/databases/data/DataTrouble.svelte'
    import KeyList from '@/components/databases/keys/KeyList.svelte'
    import KeyValue from '@/components/databases/keys/KeyValue.svelte'
    import TypeToConfirm from '@/components/TypeToConfirm.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Input } from '@/components/ui/input'
    import { NativeSelect } from '@/components/ui/native-select'
    import { Skeleton } from '@/components/ui/skeleton'
    import type { Trouble } from '@/lib/databaseData'
    import { ask } from '@/lib/databaseData'
    import type { FoundKeys, KeyUrls, RedisKey } from '@/lib/redisKeys'
    import { count, keysIn, kindLabel } from '@/lib/redisKeys'
    import { cn } from '@/lib/utils'
    import { RefreshCw } from '@lucide/svelte'
    import { onDestroy, onMount } from 'svelte'

    let {
        server,
        database,
        urls,
        used_by,
        blocked,
        kinds
    }: {
        server: { name: string }
        database: { name: string; href: string; shared: boolean }
        urls: KeyUrls
        used_by: string[]
        blocked: Trouble | null
        kinds: string[]
    } = $props()

    const TYPING_MS = 400

    let found = $state<FoundKeys | null>(null)
    let trouble = $state<Trouble | null>(null)
    let reading = $state(false)
    let number = $state<number | null>(null)
    let typed = $state('')
    let searched = $state('')
    let kind = $state('')
    let trail = $state<string[]>(['0'])
    let chosen = $state<(RedisKey & { number: number }) | null>(null)
    let passed = $state(0)
    let refused = $state<Trouble | null>(null)
    let said = $state('')
    let emptying = $state(false)
    let confirmed = $state('')
    let working = $state(false)
    let asked = 0
    let timer: ReturnType<typeof setTimeout> | undefined

    const names = new Intl.ListFormat('en-GB', { style: 'long', type: 'conjunction' })
    const usedBy = $derived(used_by.length === 0 ? 'apps' : names.format(used_by))
    const current = $derived(found?.numbers.find((each) => each.number === found?.number) ?? null)
    const filtered = $derived(searched !== '' || kind !== '')
    const total = $derived(found?.numbers.reduce((sum, each) => sum + each.keys, 0) ?? 0)

    async function find(after: string[]) {
        const turn = ++asked
        reading = true
        const reply = await ask<FoundKeys>(urls.find, {
            number,
            search: typed.trim(),
            kind: kind || null,
            cursor: after[after.length - 1]
        })

        if (turn !== asked) {
            return
        }

        reading = false
        trouble = reply.trouble

        if (reply.trouble === null && reply.answer) {
            if (reply.answer.number !== found?.number) {
                chosen = null
            }

            found = reply.answer
            searched = typed.trim()
            passed = after.length > 1 ? passed + reply.answer.looked : reply.answer.looked
            trail = after
        }

        number = found?.number ?? null
    }

    function again() {
        clearTimeout(timer)
        chosen = null
        void find(['0'])
    }

    function type() {
        clearTimeout(timer)
        timer = setTimeout(again, TYPING_MS)
    }

    function deleted() {
        const gone = chosen
        chosen = null
        said = 'Deleted.'

        if (found && gone) {
            found = {
                ...found,
                numbers: found.numbers.map((each) =>
                    each.number === found?.number ? { ...each, keys: Math.max(0, each.keys - 1) } : each
                ),
                keys: found.keys.filter((each) => each.id !== gone.id)
            }
        }
    }

    async function empty() {
        working = true
        const reply = await ask<{ emptied: boolean }>(urls.empty, { number: found?.number, name: confirmed })
        working = false
        refused = reply.trouble

        if (reply.trouble === null) {
            emptying = false
            confirmed = ''
            said = 'Emptied.'
            again()
        }
    }

    onMount(() => {
        if (blocked === null) {
            void find(['0'])
        }
    })

    onDestroy(() => clearTimeout(timer))
</script>

<AppHead title="Data in {database.name}" />

<BackLink href={database.href} label={database.name} />

<div class="mb-4">
    <h1 class="type-h1 m-0">Data</h1>
    <p class="type-body-sm mt-1.5 mb-0 text-muted-foreground">
        <span class="font-mono">{database.name}</span> · on {server.name}
    </p>
</div>

<p class="sr-only" role="status">{said}</p>

{#if blocked}
    <p class="type-body-sm m-0 text-muted-foreground" role="status" data-testid="data-blocked">{blocked.text}</p>
{:else}
    {#if found && total > 0}
        <form
            class="mb-4 flex flex-wrap items-center gap-2"
            role="search"
            onsubmit={(event) => {
                event.preventDefault()
                again()
            }}
        >
            {#if found.numbers.length > 1}
                <div class="w-44 max-sm:w-full">
                    <NativeSelect
                        aria-label="Database number"
                        class="h-9 max-sm:h-11"
                        value={String(number ?? found.number)}
                        options={found.numbers.map((each) => ({
                            value: String(each.number),
                            label: `db${each.number} · ${keysIn(each)}`
                        }))}
                        onchange={(event) => {
                            number = Number((event.currentTarget as HTMLSelectElement).value)
                            again()
                        }}
                    />
                </div>
            {/if}
            <Input
                type="search"
                class="h-9 w-72 font-mono text-[12.5px] max-sm:h-11 max-sm:w-full"
                placeholder="Part of a name, or cache:*"
                aria-label="Find keys"
                autocomplete="off"
                spellcheck={false}
                maxlength={512}
                bind:value={typed}
                oninput={type}
            />
            <div class="w-36 max-sm:flex-1">
                <NativeSelect
                    aria-label="Type"
                    class="h-9 max-sm:h-11"
                    bind:value={kind}
                    options={[
                        { value: '', label: 'Any type' },
                        ...kinds.map((each) => ({ value: each, label: kindLabel(each) }))
                    ]}
                    onchange={again}
                />
            </div>
            <Button
                variant="ghost"
                size="icon-sm"
                class="max-sm:size-11"
                aria-label="Read the keys again"
                title="Read the keys again"
                disabled={reading}
                onclick={again}
            >
                <RefreshCw class={cn(reading && 'motion-safe:animate-spin')} aria-hidden="true" />
            </Button>
            {#if !database.shared && current && current.keys > 0 && !trouble && number === found.number}
                <Button
                    variant="ghost"
                    size="sm"
                    class="ml-auto text-destructive-strong max-sm:ml-0 max-sm:h-11"
                    onclick={() => (emptying = true)}
                >
                    Empty db{current.number}
                </Button>
            {/if}
        </form>
    {/if}

    {#if trouble}
        <DataTrouble {trouble}>
            {#snippet action()}
                <Button variant="outline" size="sm" class="max-sm:h-11" disabled={reading} onclick={() => find(trail)}>
                    {reading ? 'Trying…' : 'Try again'}
                </Button>
            {/snippet}
        </DataTrouble>
    {:else if found === null}
        <p class="sr-only" role="status">Reading the keys of {database.name}…</p>
        <div class="grid gap-4 lg:grid-cols-[22rem_minmax(0,1fr)]" aria-hidden="true">
            <Skeleton class="h-72 rounded-xl" />
            <Skeleton class="h-72 rounded-xl max-lg:hidden" />
        </div>
    {:else if total === 0}
        <p class="type-body-sm m-0 text-muted-foreground" role="status" data-testid="keys-empty">
            {database.name} is empty. Keys show here once an app stores something.
        </p>
    {:else if found.keys.length === 0}
        {const cursor = $derived(found.cursor)}
        <div
            class="rounded-xl border border-dashed border-border px-5 py-12 text-center text-[13.5px] text-muted-foreground"
            data-testid="keys-none"
        >
            <p class="m-0" role="status">
                {#if cursor !== null}
                    Nothing yet in the {count(passed)} keys Coresmith looked at.
                {:else if filtered}
                    No key in db{found.number} matches.
                {:else}
                    db{found.number} is empty.
                {/if}
            </p>
            {#if cursor !== null}
                <Button
                    variant="outline"
                    size="sm"
                    class="mt-3 max-sm:h-11"
                    disabled={reading}
                    onclick={() => find([...trail, cursor])}
                >
                    {reading ? 'Looking…' : 'Keep looking'}
                </Button>
            {/if}
        </div>
    {:else}
        {const cursor = $derived(found.cursor)}
        <div class="grid items-start gap-4 lg:grid-cols-[22rem_minmax(0,1fr)]">
            <div class={cn('min-w-0', chosen && 'max-lg:hidden')}>
                <KeyList
                    keys={found.keys}
                    chosen={chosen?.id ?? null}
                    page={trail.length}
                    more={cursor !== null}
                    {reading}
                    onchoose={(key) => ((chosen = { ...key, number: found?.number ?? 0 }), (said = ''))}
                    onprevious={() => ((chosen = null), find(trail.slice(0, -1)))}
                    onnext={() => cursor !== null && ((chosen = null), find([...trail, cursor]))}
                />
            </div>
            <div class={cn('min-w-0', !chosen && 'max-lg:hidden')}>
                {#if chosen}
                    {#key `${chosen.number} ${chosen.id}`}
                        <KeyValue
                            key={chosen}
                            number={chosen.number}
                            {urls}
                            {usedBy}
                            onclose={() => (chosen = null)}
                            ondeleted={deleted}
                        />
                    {/key}
                {:else}
                    <p
                        class="m-0 rounded-xl border border-dashed border-border px-5 py-12 text-center text-[13.5px] text-muted-foreground"
                    >
                        Pick a key to see what it holds.
                    </p>
                {/if}
            </div>
        </div>
    {/if}
{/if}

<Dialog.Root bind:open={emptying} onOpenChange={() => ((confirmed = ''), (refused = null))}>
    <Dialog.Content>
        <form
            onsubmit={(event) => {
                event.preventDefault()
                void empty()
            }}
        >
            <Dialog.Header>
                <Dialog.Title>Empty db{current?.number} of {database.name}?</Dialog.Title>
                <Dialog.Description>
                    This deletes {current ? keysIn(current) : 'every key'} for good. If {usedBy}
                    {used_by.length === 1 ? 'keeps' : 'keep'} sessions or queued jobs there, people are signed out and those
                    jobs never run.
                </Dialog.Description>
            </Dialog.Header>
            <div class="mt-4">
                <TypeToConfirm
                    id="empty-confirm"
                    expected={database.name}
                    label="Type {database.name} to confirm"
                    bind:value={confirmed}
                />
            </div>
            {#if refused}
                <DataTrouble trouble={refused} class="mt-4" />
            {/if}
            <Dialog.Footer>
                <Button variant="ghost" type="button" onclick={() => (emptying = false)}>Keep them</Button>
                <Button variant="destructive" type="submit" disabled={working || confirmed !== database.name}>
                    {working ? 'Emptying…' : `Empty db${current?.number}`}
                </Button>
            </Dialog.Footer>
        </form>
    </Dialog.Content>
</Dialog.Root>
