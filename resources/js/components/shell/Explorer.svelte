<script lang="ts">
    import ExplorerRow from '@/components/shell/ExplorerRow.svelte'
    import PhaseSegments from '@/components/shell/PhaseSegments.svelte'
    import TeamSwitcher from '@/components/shell/TeamSwitcher.svelte'
    import { Input } from '@/components/ui/input'
    import { explorerEntries, FILTER_LIMIT, filterEntries, highlight } from '@/lib/explorer-filter'
    import { elapsedSince, explorerState, foldProject, hideExplorer, toggleSection } from '@/lib/explorer.svelte'
    import { getInitials } from '@/lib/initials'
    import type {
        ExplorerAlert,
        ExplorerApp,
        ExplorerDatabase,
        ExplorerProps,
        ExplorerServer,
        ExplorerService,
        PanelProps
    } from '@/lib/panel'
    import { isMac, pathOf, stillDot } from '@/lib/panel'
    import { ENGINES } from '@/lib/projects'
    import { recentlyOpened } from '@/lib/recent.svelte'
    import { cn } from '@/lib/utils'
    import { Link, page, router } from '@inertiajs/svelte'
    import {
        ChevronDown,
        ChevronRight,
        ChevronsUpDown,
        Database,
        Folder,
        PanelLeftClose,
        Plus,
        Search,
        Server,
        TriangleAlert
    } from '@lucide/svelte'

    let { explorer, onSearch }: { explorer: ExplorerProps; onSearch: (text?: string) => void } = $props()

    type Row = {
        key: string
        href: string
        name: string
        detail: string
        note: string | null
        noteTone: string
        tags: string[]
        tone: string
        database: boolean
        indent: boolean
        current: boolean
        alert: ExplorerAlert | null
    }

    type Limited = { shown: Row[]; hidden: number }

    const CAP = 20

    const shell = explorerState()
    const shortcut = isMac() ? '⌘K' : 'Ctrl K'
    const path = $derived(pathOf(page.url))
    const recent = $derived(recentlyOpened((page.props.panel as PanelProps | null)?.team?.id ?? ''))
    const empty = $derived(
        explorer.projects.length === 0 &&
            explorer.unfiled.length === 0 &&
            explorer.services.length === 0 &&
            explorer.servers.length === 0
    )

    let now = $state(Date.now())

    $effect(() => {
        if (explorer.running === null) {
            return
        }

        const ticker = setInterval(() => (now = Date.now()), 1000)

        return () => clearInterval(ticker)
    })

    const elapsed = $derived(elapsedSince(explorer.running?.started_at ?? null, now))
    const opened = $derived({
        pinned: !shell.folded.includes('section:pinned'),
        projects: !shell.folded.includes('section:projects'),
        apps: !shell.folded.includes('section:apps'),
        services: !shell.folded.includes('section:services'),
        servers: !shell.folded.includes('section:servers')
    })

    let query = $state('')
    let field = $state<HTMLInputElement | null>(null)
    let lists = $state<HTMLElement | null>(null)
    let expanded = $state<string[]>([])
    let active = $state<string | null>(null)
    let pinCount = -1

    const everyApp = $derived([...explorer.projects.flatMap((project) => project.apps), ...explorer.unfiled])
    const pinned = $derived(
        shell.pinned
            .map((id) => everyApp.find((app) => app.id === id))
            .filter((app): app is ExplorerApp => app !== undefined)
    )
    const filtering = $derived(query.trim() !== '')

    $effect(() => {
        const count = pinned.length

        if (pinCount >= 0 && count > pinCount && lists) {
            const calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches

            lists.scrollTo({ top: 0, behavior: calm ? 'auto' : 'smooth' })
        }

        pinCount = count
    })

    const found = $derived(filtering ? filterEntries(explorerEntries(explorer), query) : [])
    const shown = $derived(found.slice(0, FILTER_LIMIT))
    const status = $derived(
        found.length === 0
            ? `Nothing matches “${query.trim()}”. Enter searches everything.`
            : found.length === 1
              ? '1 match. Enter opens it.'
              : `${found.length} matches. Enter opens the first, ↓ moves down.`
    )

    function current(href: string): boolean {
        const target = pathOf(href)

        return path === target || path.startsWith(`${target}/`)
    }

    function serverCurrent(href: string): boolean {
        const target = pathOf(href)

        return (
            path === target ||
            (path.startsWith(`${target}/`) && !/^\/(applications|databases|services)\//.test(path.slice(target.length)))
        )
    }

    function plural(count: number, one: string, many: string): string {
        return `${count} ${count === 1 ? one : many}`
    }

    function toneOf(tone: string): string {
        return ['accent', 'warning', 'destructive'].includes(tone) ? tone : ''
    }

    function noteTone(alert: ExplorerAlert | null, state: { tone: string }, quiet = false): string {
        if (alert) {
            return alert.severity === 'critical' || state.tone === 'destructive' ? 'destructive' : 'warning'
        }

        return quiet ? '' : toneOf(state.tone)
    }

    function appRow(app: ExplorerApp, prefix: string, indent: boolean): Row {
        const live = app.state.key === 'live'
        const alert = app.state.key === 'unknown' ? null : app.alert

        return {
            key: `${prefix}:${app.id}`,
            href: app.href,
            name: app.name,
            detail: [`${app.state.label}${app.server ? ` on ${app.server}` : ''}`, app.alert?.summary]
                .filter(Boolean)
                .join(', '),
            note: alert?.summary ?? (live ? null : app.state.label.toLowerCase()),
            noteTone: noteTone(alert, app.state),
            tags: app.tags,
            tone: app.state.tone,
            database: false,
            indent,
            current: current(app.href),
            alert: app.alert
        }
    }

    function databaseRow(database: ExplorerDatabase): Row {
        const ready = database.state.key === 'ready'

        return {
            key: `database:${database.id}`,
            href: database.href,
            name: database.name,
            detail: [ENGINES[database.engine] ?? database.engine, ready ? null : database.state.label]
                .filter(Boolean)
                .join(', '),
            note: database.alert?.summary ?? (ready ? null : database.state.label.toLowerCase()),
            noteTone: noteTone(database.alert, database.state),
            tags: [],
            tone: database.state.tone,
            database: true,
            indent: true,
            current: current(database.href),
            alert: database.alert
        }
    }

    function serviceRow(service: ExplorerService): Row {
        const running = service.state.key === 'up'

        return {
            key: `service:${service.id}`,
            href: service.href,
            name: service.name,
            detail: `${service.state.label}${service.server ? ` on ${service.server}` : ''}`,
            note: running ? null : service.state.label.toLowerCase(),
            noteTone: noteTone(service.alert, service.state),
            tags: [],
            tone: service.state.tone,
            database: false,
            indent: false,
            current: current(service.href),
            alert: service.alert
        }
    }

    function serverRow(server: ExplorerServer): Row {
        const healthy = server.state.key === 'healthy'

        return {
            key: `server:${server.id}`,
            href: server.href,
            name: server.name,
            detail: [server.state.label, server.alert?.summary].filter(Boolean).join(', '),
            note: server.alert?.summary ?? server.note,
            noteTone: noteTone(server.alert, server.state, healthy),
            tags: server.tags,
            tone: server.state.tone,
            database: false,
            indent: false,
            current: serverCurrent(server.href),
            alert: server.alert
        }
    }

    function limited(rows: Row[], key: string): Limited {
        if (rows.length <= CAP) {
            return { shown: rows, hidden: 0 }
        }

        const kept = rows.filter(
            (row, index) => index < CAP || Boolean(row.alert) || row.current || recent.includes(row.key)
        )

        return { shown: expanded.includes(key) ? rows : kept, hidden: rows.length - kept.length }
    }

    function alerts(rows: Row[]): { count: number; critical: boolean } {
        const flagged = rows.filter((row) => Boolean(row.alert))

        return { count: flagged.length, critical: flagged.some((row) => row.noteTone === 'destructive') }
    }

    function toggleExpanded(key: string) {
        expanded = expanded.includes(key) ? expanded.filter((each) => each !== key) : [...expanded, key]
    }

    const pinnedRows = $derived(pinned.map((app) => appRow(app, 'pinned', false)))
    const crowded = $derived(
        explorer.projects.reduce((sum, project) => sum + 1 + project.apps.length + project.databases.length, 0) > CAP
    )
    const projects = $derived(
        explorer.projects.map((project) => {
            const rows = [...project.apps.map((app) => appRow(app, 'app', true)), ...project.databases.map(databaseRow)]
            const current = path === pathOf(project.href)
            const here = current || rows.some((row) => row.current)

            return {
                project,
                key: `project:${project.id}`,
                open: shell.unfolded.includes(project.id) || (!shell.folded.includes(project.id) && (!crowded || here)),
                current,
                here,
                rows,
                limited: limited(rows, project.id),
                alerts: alerts(rows)
            }
        })
    )
    const projectList = $derived.by(() => {
        if (projects.length <= CAP) {
            return { shown: projects, hidden: 0 }
        }

        const kept = projects.filter(
            (each, index) =>
                index < CAP ||
                each.alerts.count > 0 ||
                each.here ||
                each.open ||
                [each.key, ...each.rows.map((row) => row.key)].some((key) => recent.includes(key))
        )

        return { shown: expanded.includes('section:projects') ? projects : kept, hidden: projects.length - kept.length }
    })
    const appRows = $derived(explorer.unfiled.map((app) => appRow(app, 'app', false)))
    const apps = $derived(limited(appRows, 'section:apps'))
    const appsAlerts = $derived(alerts(appRows))
    const serviceRows = $derived(explorer.services.map(serviceRow))
    const services = $derived(limited(serviceRows, 'section:services'))
    const servicesAlerts = $derived(alerts(serviceRows))
    const serverRows = $derived(explorer.servers.map(serverRow))
    const servers = $derived(limited(serverRows, 'section:servers'))
    const serversAlerts = $derived(alerts(serverRows))
    const projectsAlerts = $derived(alerts(projects.flatMap((project) => project.rows)))

    const order = $derived([
        ...(opened.pinned ? pinnedRows.map((row) => ({ key: row.key, current: row.current })) : []),
        ...(opened.projects
            ? projectList.shown.flatMap((each) => [
                  { key: each.key, current: each.current },
                  ...(each.open ? each.limited.shown.map((row) => ({ key: row.key, current: row.current })) : [])
              ])
            : []),
        ...(opened.apps ? apps.shown.map((row) => ({ key: row.key, current: row.current })) : []),
        ...(opened.services ? services.shown.map((row) => ({ key: row.key, current: row.current })) : []),
        ...(opened.servers ? servers.shown.map((row) => ({ key: row.key, current: row.current })) : [])
    ])
    const roving = $derived(
        active !== null && order.some((each) => each.key === active)
            ? active
            : (order.find((each) => each.current)?.key ?? order[0]?.key ?? null)
    )

    function rowsInOrder(): HTMLElement[] {
        return lists ? Array.from(lists.querySelectorAll<HTMLElement>('[data-explorer-row]')) : []
    }

    function onRowKey(event: KeyboardEvent) {
        const target = event.target as HTMLElement
        const key = target.dataset.explorerRow

        if (!key) {
            return
        }

        const rows = rowsInOrder()
        const at = rows.indexOf(target)
        const project = projects.find((each) => each.key === key)
        let next: HTMLElement | undefined

        switch (event.key) {
            case 'ArrowDown':
                next = rows[at + 1]
                break
            case 'ArrowUp':
                if (at === 0) {
                    event.preventDefault()
                    field?.focus()

                    return
                }

                next = rows[at - 1]
                break
            case 'Home':
                next = rows[0]
                break
            case 'End':
                next = rows[rows.length - 1]
                break
            case 'ArrowRight':
            case 'ArrowLeft':
                if (project && project.open === (event.key === 'ArrowLeft')) {
                    event.preventDefault()
                    foldProject(project.project.id, project.open)
                }

                return
            default:
                return
        }

        if (next) {
            event.preventDefault()
            next.focus()
        }
    }

    function onRowFocus(event: FocusEvent) {
        const key = (event.target as HTMLElement).dataset?.explorerRow

        if (key) {
            active = key
        }
    }

    $effect(() => {
        const element = lists

        if (element === null) {
            return
        }

        element.addEventListener('keydown', onRowKey)
        element.addEventListener('focusin', onRowFocus)

        return () => {
            element.removeEventListener('keydown', onRowKey)
            element.removeEventListener('focusin', onRowFocus)
        }
    })

    function results(): HTMLElement[] {
        return Array.from(document.querySelectorAll<HTMLElement>('[data-explorer-result]'))
    }

    function onFilterKey(event: KeyboardEvent) {
        if (event.key === 'Enter' && filtering) {
            event.preventDefault()

            if (shown.length > 0) {
                router.visit(shown[0].href)
            } else {
                onSearch(query.trim())
            }
        } else if (event.key === 'ArrowDown') {
            const target = filtering ? results()[0] : rowsInOrder().find((row) => row.tabIndex === 0)

            if (target) {
                event.preventDefault()
                target.focus()
            }
        } else if (event.key === 'Escape' && query !== '') {
            event.preventDefault()
            event.stopPropagation()
            query = ''
        }
    }

    function onResultKey(event: KeyboardEvent) {
        const links = results()
        const at = links.indexOf(event.target as HTMLElement)

        if (event.key === 'ArrowDown' && at >= 0 && at < links.length - 1) {
            event.preventDefault()
            links[at + 1].focus()
        } else if (event.key === 'ArrowUp' && at > 0) {
            event.preventDefault()
            links[at - 1].focus()
        } else if (event.key === 'ArrowUp' || event.key === 'Escape') {
            event.preventDefault()
            event.stopPropagation()
            field?.focus()
        }
    }
</script>

{#snippet alertBadge(count: number, critical: boolean)}
    <span
        class={cn(
            'inline-flex h-4.5 shrink-0 items-center gap-0.5 rounded-sm border px-1 font-mono text-xs leading-none font-medium tabular-nums',
            critical ? 'tint-destructive text-destructive-strong' : 'tint-warning text-warning-strong'
        )}
        aria-hidden="true"
        title="{count} {count === 1 ? 'needs' : 'need'} attention"
        data-testid="explorer-alerts"
    >
        <TriangleAlert class="size-3" />{count}
    </span>
{/snippet}

{#snippet sectionToggle(
    key: string,
    label: string,
    open: boolean,
    count: number,
    flagged: { count: number; critical: boolean } | null = null
)}
    <button
        type="button"
        class="focus-ring -ml-1 inline-flex h-6 cursor-pointer items-center gap-1.5 rounded-md bg-transparent px-1 text-xs font-semibold tracking-[0.04em] text-muted-foreground hover:text-foreground pointer-coarse:h-11"
        aria-expanded={open}
        onclick={() => toggleSection(`section:${key}`)}
    >
        {#if open}
            <ChevronDown class="size-3.5" aria-hidden="true" />
        {:else}
            <ChevronRight class="size-3.5" aria-hidden="true" />
        {/if}
        <span id="explorer-{key}-label">{label}</span>
        <span class="font-mono text-xs font-medium tabular-nums" data-testid="explorer-count">{count}</span>
        {#if flagged && flagged.count > 0}
            {@render alertBadge(flagged.count, flagged.critical)}
            <span class="sr-only">, {flagged.count} {flagged.count === 1 ? 'needs' : 'need'} attention</span>
        {/if}
    </button>
{/snippet}

{#snippet moreButton(key: string, hidden: number, indent: boolean)}
    {#if hidden > 0}
        <button
            type="button"
            class={cn(
                'focus-ring flex h-7 w-fit cursor-pointer items-center rounded-md bg-transparent pr-2 text-left text-xs font-medium text-muted-foreground hover:text-foreground pointer-coarse:h-11',
                indent ? 'pl-9.5' : 'pl-3.5'
            )}
            aria-expanded={expanded.includes(key)}
            onclick={() => toggleExpanded(key)}
            data-testid="explorer-more"
        >
            {expanded.includes(key) ? 'Show fewer' : `Show ${hidden} more`}
        </button>
    {/if}
{/snippet}

{#snippet row(each: Row)}
    <ExplorerRow
        href={each.href}
        name={each.name}
        detail={each.detail}
        rowKey={each.key}
        note={each.note}
        noteTone={each.noteTone}
        tags={each.tags}
        tone={each.tone}
        database={each.database}
        indent={each.indent}
        current={each.current}
        tabindex={each.key === roving ? 0 : -1}
    />
{/snippet}

<nav
    aria-label="Explorer"
    class="panel flex h-full w-72 shrink-0 flex-col gap-3 border-r border-border bg-card px-3 py-3.5"
    data-testid="explorer"
>
    <div class="flex items-center gap-1.5">
        <TeamSwitcher
            class="focus-ring flex h-10 min-w-0 flex-1 cursor-pointer items-center gap-2.5 rounded-lg bg-transparent px-2 text-left transition-colors duration-(--dur-fast) hover:bg-muted pointer-coarse:h-11"
        >
            <span
                class="inline-flex size-6.5 shrink-0 items-center justify-center rounded-md border border-border bg-muted text-xs font-semibold text-muted-foreground"
                aria-hidden="true"
            >
                {getInitials(explorer.team.name)}
            </span>
            <span class="flex min-w-0 flex-col leading-tight">
                <span class="truncate text-sm font-semibold">{explorer.team.name}</span>
                <span class="truncate text-xs text-muted-foreground">{explorer.team.detail}</span>
            </span>
            <ChevronsUpDown class="ml-auto size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
        </TeamSwitcher>
        <button
            type="button"
            class="focus-ring inline-flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-lg bg-transparent text-muted-foreground transition-colors duration-(--dur-fast) hover:bg-muted pointer-coarse:size-11"
            aria-label="Hide the explorer"
            title="Hide the explorer"
            onclick={hideExplorer}
        >
            <PanelLeftClose class="size-4" />
        </button>
    </div>

    <div class="relative shrink-0">
        <label for="explorer-filter" class="sr-only">Find an app, server or project</label>
        <Search
            class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
            aria-hidden="true"
        />
        <Input
            id="explorer-filter"
            bind:ref={field}
            bind:value={query}
            type="search"
            autocomplete="off"
            spellcheck={false}
            placeholder="Find an app, server or project"
            aria-describedby={filtering ? 'explorer-filter-status' : undefined}
            aria-controls={filtering ? 'explorer-results' : undefined}
            class="h-9 pl-8 text-[13px] pointer-coarse:h-11 [&::-webkit-search-cancel-button]:appearance-none"
            onkeydown={onFilterKey}
            data-testid="explorer-filter"
        />
    </div>

    {#if filtering}
        <div
            id="explorer-results"
            class="relative -mx-3 flex min-h-0 flex-1 flex-col gap-2 overflow-y-auto px-3"
            data-testid="explorer-results"
        >
            <p id="explorer-filter-status" class="m-0 px-1.5 text-xs text-muted-foreground" aria-live="polite">
                {status}
            </p>
            {#if shown.length > 0}
                <ul class="m-0 flex list-none flex-col gap-px p-0">
                    {#each shown as entry, index (entry.key)}
                        {const [before, match, after] = $derived(highlight(entry.name, query))}
                        <li>
                            <Link
                                href={entry.href}
                                data-explorer-result
                                aria-current={(
                                    entry.kind === 'server' ? serverCurrent(entry.href) : current(entry.href)
                                )
                                    ? 'page'
                                    : undefined}
                                class={cn(
                                    'focus-ring flex h-8 min-w-0 items-center gap-2 rounded-md px-2 text-foreground no-underline transition-colors duration-(--dur-fast) hover:bg-muted pointer-coarse:h-11',
                                    index === 0 && 'bg-accent'
                                )}
                                onkeydown={onResultKey}
                            >
                                {#if entry.kind === 'database'}
                                    <Database class="size-3.5 shrink-0 text-muted-foreground" aria-hidden="true" />
                                {:else if entry.kind === 'project'}
                                    <Folder class="size-3.5 shrink-0 text-muted-foreground" aria-hidden="true" />
                                {:else if entry.kind === 'server' && entry.tone === 'success'}
                                    <Server class="size-3.5 shrink-0 text-muted-foreground" aria-hidden="true" />
                                {:else}
                                    <span
                                        class={cn('size-2 shrink-0 rounded-full', stillDot(entry.tone))}
                                        aria-hidden="true"
                                    ></span>
                                {/if}
                                <span class="min-w-0 flex-1 truncate font-mono text-[13px]">
                                    {before}<mark class="rounded-xs bg-primary/30 text-inherit">{match}</mark>{after}
                                </span>
                                <span class="shrink-0 truncate text-xs text-muted-foreground">{entry.note}</span>
                            </Link>
                        </li>
                    {/each}
                </ul>
            {/if}
            {#if found.length > shown.length}
                <p class="m-0 px-1.5 text-xs text-muted-foreground">
                    Showing the first {FILTER_LIMIT}. Type more of the name to narrow it down.
                </p>
            {/if}
            <p
                class="m-0 mt-auto flex flex-wrap items-center gap-x-1.5 border-t border-border px-1.5 pt-3 text-[13px] text-muted-foreground"
            >
                Looking for something else?
                <button
                    type="button"
                    class="focus-ring cursor-pointer rounded-sm bg-transparent p-0 font-medium text-primary-strong pointer-coarse:min-h-11"
                    onclick={() => onSearch(query.trim())}
                >
                    Search everything
                </button>
                <kbd class="font-mono text-xs" aria-hidden="true">{shortcut}</kbd>
            </p>
        </div>
    {/if}

    <div
        bind:this={lists}
        class={cn('relative -mx-3 flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto px-3', filtering && 'hidden')}
        data-testid="explorer-lists"
    >
        {#if pinnedRows.length > 0}
            <div
                class="flex flex-col gap-px"
                role="group"
                aria-labelledby="explorer-pinned-label"
                data-testid="explorer-pinned"
            >
                <div class="flex h-7 items-center px-2 pointer-coarse:h-11">
                    {@render sectionToggle('pinned', 'Pinned', opened.pinned, pinnedRows.length)}
                </div>
                {#if opened.pinned}
                    {#each pinnedRows as each (each.key)}
                        {@render row(each)}
                    {/each}
                {/if}
            </div>
        {/if}

        {#if empty}
            <div class="flex flex-col gap-2 px-2 py-4 text-[13px] text-muted-foreground">
                <p class="m-0">No servers yet.</p>
                {#if explorer.can.createServer}
                    <Link
                        href={route('servers.create')}
                        class="focus-ring w-fit rounded-sm font-medium text-primary-strong"
                    >
                        Provision a server
                    </Link>
                {/if}
            </div>
        {/if}

        {#if projects.length > 0}
            <div class="flex flex-col gap-0.5" role="group" aria-labelledby="explorer-projects-label">
                <div class="flex h-7 items-center justify-between px-2 pointer-coarse:h-11">
                    {@render sectionToggle('projects', 'Projects', opened.projects, projects.length, projectsAlerts)}
                    {#if explorer.can.createProject}
                        <Link
                            href={route('projects.index', { create: 1 })}
                            class="focus-ring inline-flex size-6 items-center justify-center rounded-md text-muted-foreground hover:bg-muted pointer-coarse:size-11"
                            aria-label="Create a project"
                            title="Create a project"
                        >
                            <Plus class="size-3.5" />
                        </Link>
                    {/if}
                </div>
                {#if opened.projects}
                    {#each projectList.shown as each (each.project.id)}
                        {const deploying = $derived(each.project.deploying)}
                        <div class="flex flex-col gap-px" data-testid="explorer-project">
                            <div
                                class={cn(
                                    'relative flex h-8 items-center gap-1 rounded-md pr-2 pointer-coarse:h-11',
                                    each.current && 'bg-accent'
                                )}
                            >
                                {#if each.current}
                                    <span
                                        class="absolute top-1.5 bottom-1.5 left-0 w-0.75 rounded-r-sm bg-primary"
                                        aria-hidden="true"
                                    ></span>
                                {/if}
                                <button
                                    type="button"
                                    class="focus-ring inline-flex h-6 shrink-0 cursor-pointer items-center gap-1 rounded-md bg-transparent pr-1 pl-1.5 text-muted-foreground hover:bg-muted hover:text-foreground pointer-coarse:h-11"
                                    aria-label={each.project.name}
                                    aria-expanded={each.open}
                                    aria-controls="explorer-project-{each.project.id}"
                                    onclick={() => foldProject(each.project.id, each.open)}
                                >
                                    {#if each.open}
                                        <ChevronDown class="size-3.5" aria-hidden="true" />
                                    {:else}
                                        <ChevronRight class="size-3.5" aria-hidden="true" />
                                    {/if}
                                    <Folder class="size-4" aria-hidden="true" />
                                </button>
                                <Link
                                    href={each.project.href}
                                    tabindex={each.key === roving ? 0 : -1}
                                    data-explorer-row={each.key}
                                    aria-current={each.current ? 'page' : undefined}
                                    aria-label={[
                                        each.project.name,
                                        each.alerts.count > 0
                                            ? `${each.alerts.count} ${each.alerts.count === 1 ? 'needs' : 'need'} attention`
                                            : deploying
                                              ? 'deploying'
                                              : plural(each.project.apps.length, 'app', 'apps')
                                    ].join(', ')}
                                    class="focus-ring min-w-0 flex-1 truncate rounded-sm text-sm font-medium text-foreground no-underline pointer-coarse:leading-11"
                                >
                                    {each.project.name}
                                </Link>
                                {#if each.alerts.count > 0}
                                    {@render alertBadge(each.alerts.count, each.alerts.critical)}
                                {:else if deploying}
                                    <span class="shrink-0 text-xs text-primary-strong" aria-hidden="true">
                                        deploying
                                    </span>
                                {:else}
                                    <span class="shrink-0 text-xs text-muted-foreground" aria-hidden="true">
                                        {plural(each.project.apps.length, 'app', 'apps')}
                                    </span>
                                {/if}
                            </div>
                            {#if each.open}
                                <div id="explorer-project-{each.project.id}" class="flex flex-col gap-px">
                                    {#each each.limited.shown as child (child.key)}
                                        {@render row(child)}
                                    {/each}
                                    {@render moreButton(each.project.id, each.limited.hidden, true)}
                                    {#if each.rows.length === 0}
                                        <p
                                            class="m-0 flex min-h-7 flex-wrap items-center gap-x-1.5 pl-9.5 text-xs text-muted-foreground"
                                        >
                                            No apps yet.
                                            {#if explorer.can.createApplication}
                                                <Link
                                                    href={route('applications.new', { project: each.project.id })}
                                                    aria-label="Add an app to {each.project.name}"
                                                    class="focus-ring rounded-sm font-medium text-primary-strong pointer-coarse:leading-11"
                                                >
                                                    Add an app
                                                </Link>
                                            {/if}
                                        </p>
                                    {/if}
                                </div>
                            {/if}
                        </div>
                    {/each}
                    {@render moreButton('section:projects', projectList.hidden, false)}
                {/if}
            </div>
        {/if}

        {#if explorer.unfiled.length > 0}
            <div
                class="flex flex-col gap-px"
                role="group"
                aria-labelledby="explorer-apps-label"
                data-testid="explorer-apps"
            >
                <div class="flex h-7 items-center justify-between px-2 pointer-coarse:h-11">
                    {@render sectionToggle('apps', 'Apps', opened.apps, explorer.unfiled.length, appsAlerts)}
                    {#if explorer.can.createApplication}
                        <Link
                            href={route('applications.new')}
                            class="focus-ring inline-flex size-6 items-center justify-center rounded-md text-muted-foreground hover:bg-muted pointer-coarse:size-11"
                            aria-label="Add an app"
                            title="Add an app"
                        >
                            <Plus class="size-3.5" />
                        </Link>
                    {/if}
                </div>
                {#if opened.apps}
                    {#each apps.shown as each (each.key)}
                        {@render row(each)}
                    {/each}
                    {@render moreButton('section:apps', apps.hidden, false)}
                {/if}
            </div>
        {/if}

        {#if explorer.services.length > 0}
            <div
                class="flex flex-col gap-px"
                role="group"
                aria-labelledby="explorer-services-label"
                data-testid="explorer-services"
            >
                <div class="flex h-7 items-center justify-between px-2 pointer-coarse:h-11">
                    {@render sectionToggle(
                        'services',
                        'Services',
                        opened.services,
                        explorer.services.length,
                        servicesAlerts
                    )}
                    {#if explorer.can.createService}
                        <Link
                            href={route('services.new')}
                            class="focus-ring inline-flex size-6 items-center justify-center rounded-md text-muted-foreground hover:bg-muted pointer-coarse:size-11"
                            aria-label="Add a service"
                            title="Add a service"
                        >
                            <Plus class="size-3.5" />
                        </Link>
                    {/if}
                </div>
                {#if opened.services}
                    {#each services.shown as each (each.key)}
                        {@render row(each)}
                    {/each}
                    {@render moreButton('section:services', services.hidden, false)}
                {/if}
            </div>
        {/if}

        {#if explorer.servers.length > 0}
            <div
                class="flex flex-col gap-px"
                role="group"
                aria-labelledby="explorer-servers-label"
                data-testid="explorer-servers"
            >
                <div class="flex h-7 items-center justify-between px-2 pointer-coarse:h-11">
                    {@render sectionToggle(
                        'servers',
                        'Servers',
                        opened.servers,
                        explorer.servers.length,
                        serversAlerts
                    )}
                    {#if explorer.can.createServer}
                        <Link
                            href={route('servers.create')}
                            class="focus-ring inline-flex size-6 items-center justify-center rounded-md text-muted-foreground hover:bg-muted pointer-coarse:size-11"
                            aria-label="Add a server"
                            title="Add a server"
                        >
                            <Plus class="size-3.5" />
                        </Link>
                    {/if}
                </div>
                {#if opened.servers}
                    {#each servers.shown as each (each.key)}
                        {@render row(each)}
                    {/each}
                    {@render moreButton('section:servers', servers.hidden, false)}
                {/if}
            </div>
        {/if}
    </div>

    {#if explorer.running}
        {#key explorer.running.href}
            <Link
                href={explorer.running.href}
                class="focus-ring tint-primary flex shrink-0 flex-col gap-2 rounded-xl border p-3 no-underline"
            >
                <span class="flex items-center gap-2 text-xs font-semibold text-primary-strong">
                    <span class="status-dot-working size-2 rounded-full bg-primary" aria-hidden="true"></span>
                    Deploying now
                </span>
                <span class="text-[13px] text-foreground">
                    <span class="font-mono">{explorer.running.application}</span>
                    {#if explorer.running.server}
                        <span>to</span>
                        <span class="font-mono">{explorer.running.server}</span>
                    {/if}
                </span>
                <PhaseSegments states={explorer.running.states} />
                <span class="text-xs text-muted-foreground">
                    {explorer.running.phase.charAt(0).toUpperCase() + explorer.running.phase.slice(1)}{elapsed
                        ? ` · ${elapsed}`
                        : ''}{explorer.running.more > 0 ? ` · and ${explorer.running.more} more` : ''}
                </span>
            </Link>
        {/key}
    {/if}
</nav>
