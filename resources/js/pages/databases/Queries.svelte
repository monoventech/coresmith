<script module lang="ts">
    export const layout = { detail: true }
</script>

<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import AiUpgradeLink from '@/components/ai/AiUpgradeLink.svelte'
    import AppHead from '@/components/AppHead.svelte'
    import BackLink from '@/components/BackLink.svelte'
    import QueriesOff from '@/components/databases/QueriesOff.svelte'
    import QueryAnswer from '@/components/databases/QueryAnswer.svelte'
    import Pager from '@/components/Pager.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Label } from '@/components/ui/label'
    import { NativeSelect } from '@/components/ui/native-select'
    import type { AiButton, AiState } from '@/lib/ai'
    import { ask, follow } from '@/lib/ai'
    import type { QueryList } from '@/lib/databases'
    import { router } from '@inertiajs/svelte'
    import { onDestroy } from 'svelte'
    import { SvelteMap, SvelteSet } from 'svelte/reactivity'

    let {
        server,
        database,
        queries,
        can,
        ai
    }: {
        server: { id: string; name: string }
        database: { id: string; name: string; type: string; is_external: boolean; href: string }
        queries: QueryList
        can: { start_again: boolean }
        ai: AiButton
    } = $props()

    const POLLS = 15
    const LONG = 160
    const opened = new SvelteSet<string>()
    const answers = new SvelteMap<string, AiState>()
    const following = new SvelteMap<string, () => void>()
    let polls = $state(0)
    let asking = $state(false)
    let working = $state(false)
    let copied = $state<string | null>(null)

    const href = $derived(route('servers.databases.queries.index', [server.id, database.id]))
    const shared = $derived(database.type === 'mysql')

    $effect(() => {
        if (queries.state !== 'reading' || polls >= POLLS) {
            return
        }

        const timer = setTimeout(() => {
            polls += 1
            router.reload({ only: ['queries'] })
        }, 2000)

        return () => clearTimeout(timer)
    })

    function sort(event: Event) {
        router.get(
            href,
            { sort: (event.currentTarget as HTMLSelectElement).value },
            { preserveScroll: true, replace: true }
        )
    }

    function toggle(id: string) {
        if (!opened.delete(id)) {
            opened.add(id)
        }
    }

    async function explain(id: string, again = false) {
        if (!ai.href) {
            return
        }

        following.get(id)?.()
        answers.set(id, {
            id: null,
            status: 'pending',
            answer: null,
            model: null,
            seconds: null,
            error: null,
            rating: null,
            off: null
        })

        const state = await ask(ai.href, { query: id, again })

        answers.set(id, state)

        if (state.status === 'pending' && state.id) {
            following.set(
                id,
                follow(state.id, (next) => answers.set(id, next))
            )
        }
    }

    onDestroy(() => following.forEach((stop) => stop()))

    async function copy(id: string, sql: string) {
        await navigator.clipboard.writeText(sql)
        copied = id
    }

    function again() {
        working = true
        router.post(
            route('servers.databases.queries.again', [server.id, database.id]),
            {},
            { preserveScroll: true, onFinish: () => ((working = false), (asking = false)) }
        )
    }
</script>

<AppHead title="Slow queries of {database.name}" />

<BackLink href={database.href} label={database.name} />

<div class="mb-6 flex flex-wrap items-end justify-between gap-x-6 gap-y-4">
    <div class="min-w-0">
        <h1 class="type-h1 m-0">Slow queries</h1>
        <p class="type-body-sm mt-1.5 mb-0 text-muted-foreground">
            <span class="font-mono">{database.name}</span> · on {server.name}
        </p>
    </div>
    {#if queries.state === 'read' && queries.count > 0}
        <div class="flex flex-wrap items-end gap-3">
            <div class="flex flex-col gap-1.5">
                <Label for="queries-sort">Sort by</Label>
                <NativeSelect id="queries-sort" value={queries.sort} options={queries.sorts} onchange={sort} />
            </div>
            {#if can.start_again}
                <Button variant="outline" onclick={() => (asking = true)}>Start again</Button>
            {/if}
        </div>
    {/if}
</div>

{#if queries.state === 'off'}
    <div class="rounded-xl border border-border bg-card px-5.5 py-5">
        <QueriesOff
            {queries}
            external={database.is_external}
            serverName={server.name}
            href={route('servers.databases.queries.on', [server.id, database.id])}
        />
    </div>
{:else if queries.state !== 'read'}
    <p class="type-body-sm m-0 text-muted-foreground" role="status" data-testid="queries-waiting">
        {queries.state === 'unread' || polls >= POLLS
            ? `Coresmith couldn't read the queries just now. Check ${server.name} is online, then reload the page.`
            : `Reading the queries of ${database.name}…`}
    </p>
{:else if queries.rows.length === 0}
    <p class="type-body-sm m-0 text-muted-foreground" data-testid="queries-none">
        No queries yet. They show up as apps use {database.name}.
    </p>
{:else}
    <p class="type-body-sm mt-0 mb-4 max-w-[72ch] text-muted-foreground">
        {queries.count >= queries.most ? `The ${queries.most} queries` : 'Queries'} that took the most time{queries.since
            ? ` since ${queries.since}`
            : ''}. {queries.engine} keeps them without the values your apps sent.{#if ai.off}
            AI can say why one is slow. {ai.off}
            {#if ai.upgrade}<AiUpgradeLink upgrade={ai.upgrade} />{/if}
        {/if}
    </p>
    <ul class="m-0 flex list-none flex-col gap-3 p-0" data-testid="queries">
        {#each queries.rows as query (query.id)}
            {const long = $derived(query.sql.length > LONG || query.sql.includes('\n'))}
            <li class="rounded-xl border border-border bg-card px-5 py-4 max-sm:px-4" data-testid="query">
                <div class="flex items-start justify-between gap-x-8 gap-y-3 max-[900px]:flex-col">
                    <div class="w-full min-w-0 flex-1">
                        <pre
                            id="query-{query.id}"
                            class="m-0 font-mono text-[12.5px] leading-[1.6] wrap-break-word whitespace-pre-wrap {opened.has(
                                query.id
                            )
                                ? ''
                                : 'line-clamp-2'}">{query.sql}</pre>
                        {#if query.hint}
                            <p class="m-0 mt-2 text-[12.5px] text-warning-strong" data-testid="query-hint">
                                {query.hint}
                            </p>
                        {/if}
                    </div>
                    <dl
                        class="m-0 grid shrink-0 grid-cols-4 gap-x-5 text-[12.5px] max-[900px]:w-full max-sm:grid-cols-2 max-sm:gap-y-2.5"
                    >
                        {#each [['Runs', query.calls], ['Average', query.average], ['Total', query.total], ['Of the time', `${query.share}%`]] as [label, value] (label)}
                            <div class="min-w-18">
                                <dt class="text-[12px] text-muted-foreground">{label}</dt>
                                <dd class="m-0 mt-0.5 font-medium tabular-nums">{value}</dd>
                            </div>
                        {/each}
                    </dl>
                </div>
                <div class="mt-3 flex flex-wrap gap-2">
                    {#if ai.href}
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={answers.get(query.id)?.status === 'pending'}
                            onclick={() => explain(query.id)}
                        >
                            Ask AI why it's slow
                        </Button>
                    {/if}
                    {#if long}
                        <Button
                            variant="outline"
                            size="sm"
                            aria-expanded={opened.has(query.id)}
                            aria-controls="query-{query.id}"
                            onclick={() => toggle(query.id)}
                        >
                            {opened.has(query.id) ? 'Show less' : 'Show it all'}
                        </Button>
                    {/if}
                    <Button variant="ghost" size="sm" onclick={() => copy(query.id, query.sql)}>
                        {copied === query.id ? 'Copied' : 'Copy'}
                    </Button>
                </div>
                {#if answers.get(query.id)}
                    <QueryAnswer state={answers.get(query.id)!} onAgain={() => explain(query.id, true)} />
                {/if}
            </li>
        {/each}
    </ul>
    <Pager pages={queries.pages} label="Queries" noun="queries" order="name" class="mt-4" />
{/if}

<Dialog.Root bind:open={asking}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Start the numbers again?</Dialog.Title>
            <Dialog.Description>
                Use it after a fix, to see whether a query got faster. {shared
                    ? `It clears the numbers of every ${queries.engine} database on ${server.name}.`
                    : `It clears the numbers of ${database.name}, and nothing else.`}
            </Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" type="button" onclick={() => (asking = false)}>Cancel</Button>
            <Button type="button" disabled={working} onclick={again}>Start again</Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
