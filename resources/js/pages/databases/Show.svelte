<script module lang="ts">
    export const layout = { detail: true }
</script>

<script lang="ts">
    import AppHead from '@/components/AppHead.svelte'
    import SectionIndex from '@/components/applications/SectionIndex.svelte'
    import AwayNotice from '@/components/AwayNotice.svelte'
    import BackLink from '@/components/BackLink.svelte'
    import BackupsCard from '@/components/databases/BackupsCard.svelte'
    import CopyNotice from '@/components/databases/CopyNotice.svelte'
    import EngineCard from '@/components/databases/EngineCard.svelte'
    import ExtensionsCard from '@/components/databases/ExtensionsCard.svelte'
    import HealthCard from '@/components/databases/HealthCard.svelte'
    import HistoryCard from '@/components/databases/HistoryCard.svelte'
    import ImportDialog from '@/components/databases/ImportDialog.svelte'
    import NeededExtension from '@/components/databases/NeededExtension.svelte'
    import NumbersCard from '@/components/databases/NumbersCard.svelte'
    import PoolCard from '@/components/databases/PoolCard.svelte'
    import QueriesCard from '@/components/databases/QueriesCard.svelte'
    import RedisMemoryCard from '@/components/databases/RedisMemoryCard.svelte'
    import ReplicaCard from '@/components/databases/ReplicaCard.svelte'
    import ReplicaNotice from '@/components/databases/ReplicaNotice.svelte'
    import RestoreDialog from '@/components/databases/RestoreDialog.svelte'
    import RestorePlaceSelect from '@/components/databases/RestorePlaceSelect.svelte'
    import SqliteCard from '@/components/databases/SqliteCard.svelte'
    import TunnelCard from '@/components/databases/TunnelCard.svelte'
    import UsersCard from '@/components/databases/UsersCard.svelte'
    import VersionCard from '@/components/databases/VersionCard.svelte'
    import OlderSettings from '@/components/OlderSettings.svelte'
    import SectionCard from '@/components/SectionCard.svelte'
    import TypeToConfirm from '@/components/TypeToConfirm.svelte'
    import { Badge } from '@/components/ui/badge'
    import { Button, buttonVariants } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import type {
        BackupList,
        BackupRow,
        BackupSchedule,
        ConnectedApp,
        DatabaseExtensions,
        DatabaseHealth,
        DatabaseHistory,
        DatabasePool,
        DatabaseReplica,
        DatabaseTunnel,
        DatabaseUsers,
        EngineSettings,
        EngineVersion,
        QuerySummary,
        RedisSettings,
        RestoreApp,
        RestorePlace,
        RestoreState,
        SqliteFiles,
        StoppedEngine
    } from '@/lib/databases'
    import { databaseState, databaseUrl, firstPlace, listed, some } from '@/lib/databases'
    import type { DatabaseNumbers } from '@/lib/numbers'
    import { ENGINES } from '@/lib/projects'
    import { cn } from '@/lib/utils'
    import { Form, Link, page, router } from '@inertiajs/svelte'
    import { OctagonAlert } from '@lucide/svelte'
    import { untrack } from 'svelte'

    let {
        server,
        place = null,
        database,
        sqlite = null,
        can,
        offsite = null,
        backups = null,
        schedule = null,
        restore = null,
        restore_places = [],
        connected = [],
        link_host = null,
        apps = [],
        redis_memory = null,
        health = null,
        data_href = null,
        logs_href = null,
        engine = null,
        stopped = null,
        version = null,
        queries = null,
        users = null,
        extensions = null,
        needed_extension = null,
        history = null,
        replica = null,
        pool = null,
        numbers = null,
        tunnel = null,
        import_address = null
    }: {
        server: { id: string; name: string; href: string | null }
        place?: { label: string; href: string | null } | null
        database: {
            id: string
            name: string
            type: string
            db_user: string | null
            host: string
            port: number
            status: string
            creation_error: string | null
            privilege_level: string
            is_external: boolean
            has_password: boolean
            password_shown: boolean
            backups_failing: boolean
            shared_redis: boolean
        }
        sqlite?: SqliteFiles | null
        can: {
            viewCredentials: boolean
            backup: boolean
            delete: boolean
            restore: boolean
            import: boolean
            copy: boolean
            retry: boolean
        }
        offsite?: { sent: string | null; error: string | null } | null
        backups?: BackupList | null
        schedule?: BackupSchedule | null
        restore?: RestoreState | null
        restore_places?: RestorePlace[]
        connected?: ConnectedApp[]
        link_host?: string | null
        apps?: RestoreApp[]
        redis_memory?: RedisSettings | null
        health?: DatabaseHealth | null
        data_href?: string | null
        logs_href?: string | null
        engine?: EngineSettings | null
        stopped?: StoppedEngine | null
        version?: EngineVersion | null
        queries?: QuerySummary | null
        users?: DatabaseUsers | null
        extensions?: DatabaseExtensions | null
        needed_extension?: { name: string; label: string; deploy_href: string | null } | null
        history?: DatabaseHistory | null
        replica?: DatabaseReplica | null
        pool?: DatabasePool | null
        numbers?: DatabaseNumbers | null
        tunnel?: DatabaseTunnel | null
        import_address?: string | null
    } = $props()

    let deleting = $state(false)
    let moving = $state(false)
    let rotating = $state(false)
    let working = $state(false)
    let copied = $state<'password' | 'url' | null>(null)
    let typed = $state('')
    let restoring = $state<BackupRow | null>(null)
    let copying = $state<BackupRow | null>(null)
    let copyOn = $state('')
    let copyError = $state<string | undefined>()
    let importing = $state(false)
    let polls = $state(0)

    const LISTING_POLLS = 15
    const badge = $derived(databaseState(database.status, database.backups_failing))
    const creating = $derived(database.status === 'creating')
    const made = $derived(!creating && database.status !== 'failed')

    $effect(() => {
        if (!creating) {
            return
        }

        const timer = setInterval(() => router.reload(), 3000)

        return () => clearInterval(timer)
    })

    function retry() {
        working = true
        router.post(
            route('servers.databases.retry', [server.id, database.id]),
            {},
            { preserveScroll: true, onFinish: () => (working = false) }
        )
    }
    const takesBackups = $derived(database.type !== 'redis')
    const tuned = $derived(Boolean(redis_memory || engine || version || pool || extensions))
    const sections = $derived(
        sqlite
            ? []
            : [
                  { id: 'connect', label: 'Connect' },
                  ...(health || numbers || (queries && !stopped) ? [{ id: 'health', label: 'Health' }] : []),
                  ...((takesBackups && schedule) || history || replica || can.import
                      ? [{ id: 'backups', label: 'Backups' }]
                      : []),
                  ...(tuned ? [{ id: 'settings', label: 'Settings' }] : [])
              ]
    )
    const running = $derived(restore?.state === 'running')
    const comesFrom = $derived.by(() => {
        if (history?.can_go_back && firstPlace(history.places) !== '') {
            return 'minute'
        }

        return can.copy && offsite?.sent && firstPlace(restore_places) !== '' ? 'backup' : null
    })
    const unavailable = $derived(running || stopped !== null)
    const empty = $derived(health?.state === 'read' && health.tables.length === 0)

    $effect(() => {
        const listing = takesBackups && !backups && polls < LISTING_POLLS

        if (!listing && !running) {
            return
        }

        const timer = setInterval(
            () => {
                polls += backups ? 0 : 1
                router.reload({ only: ['backups', 'restore'] })
            },
            running ? 3000 : 2000
        )

        return () => clearInterval(timer)
    })

    const restartAppsHref = $derived(route('servers.databases.apps.restart', [server.id, database.id]))
    const live = $derived(connected.filter((app) => app.runs && !app.away))
    const silent = $derived(connected.filter((app) => app.away))
    const handsOver = (what: string) => {
        const given = `Coresmith gives ${what} to ${some(connected.map((app) => app.name))}`
        const away = [...new Set(silent.map((app) => app.server ?? server.name))]
        const restarts =
            live.length === 0
                ? `${given}.`
                : live.length === connected.length
                  ? `${given} and restarts ${live.length === 1 ? 'it' : 'them'}, which takes a few seconds.`
                  : `${given}, and restarts ${some(live.map((app) => app.name))}, which takes a few seconds.`

        return away.length === 0
            ? restarts
            : `${restarts} ${listed(away)} ${away.length === 1 ? "isn't" : "aren't"} answering, so ${some(silent.map((app) => app.name))} can't use ${database.name} until ${away.length === 1 ? 'it does' : 'they do'}.`
    }
    const elsewhere = $derived([...new Set(connected.flatMap((app) => app.server ?? []))])
    const linkedTo = $derived(elsewhere.length > 2 ? `${elsewhere.length} other servers` : listed(elsewhere))
    const password = $derived(database.has_password ? (page.flash?.databasePassword ?? null) : null)
    const redis = $derived(database.type === 'redis')
    const REDIS_POLLS = 20
    let redisPolls = $state(0)

    $effect(() => {
        const waiting = redis_memory !== null && (!redis_memory.read || (!redis_memory.applied && !redis_memory.error))

        if (!waiting || redisPolls >= REDIS_POLLS) {
            return
        }

        const timer = setTimeout(() => {
            redisPolls += 1
            router.reload({ only: ['redis_memory'] })
        }, 3000)

        return () => clearTimeout(timer)
    })
    const dsn = $derived(databaseUrl(database, password))
    const HEALTH_POLLS = 10
    let healthPolls = $state(0)

    $effect(() => {
        if (health?.state !== 'reading' || healthPolls >= HEALTH_POLLS) {
            return
        }

        const timer = setTimeout(() => {
            healthPolls += 1
            router.reload({ only: ['health', 'engine'] })
        }, 2000)

        return () => clearTimeout(timer)
    })

    const engineChanging = $derived(engine?.changing === true)

    $effect(() => {
        if (!engineChanging) {
            return
        }

        const timer = setInterval(() => router.reload({ only: ['health', 'engine', 'queries'] }), 3000)

        return () => clearInterval(timer)
    })

    let queryPolls = $state(0)

    $effect(() => {
        if (queries?.state !== 'reading' || queryPolls >= HEALTH_POLLS) {
            return
        }

        const timer = setTimeout(() => {
            queryPolls += 1
            router.reload({ only: ['queries'] })
        }, 2500)

        return () => clearTimeout(timer)
    })

    const versionChanging = $derived(version?.state === 'running')

    $effect(() => {
        if (!versionChanging) {
            return
        }

        const timer = setInterval(
            () => router.reload({ only: ['version', 'stopped', 'database', 'health', 'engine'] }),
            3000
        )

        return () => clearInterval(timer)
    })

    const extensionsChanging = $derived(extensions?.change?.state === 'running')

    $effect(() => {
        if (!extensionsChanging) {
            return
        }

        const timer = setInterval(() => router.reload({ only: ['extensions', 'health'] }), 3000)

        return () => clearInterval(timer)
    })

    const settlingHistory = $derived(
        history !== null &&
            (history.state === 'starting' ||
                history.state === 'stopping' ||
                (history.state === 'on' && history.windows.length === 0))
    )

    $effect(() => {
        if (!settlingHistory) {
            return
        }

        const timer = setInterval(() => router.reload({ only: ['history'] }), 5000)

        return () => clearInterval(timer)
    })

    const settingPool = $derived(
        pool?.state === 'starting' ||
            pool?.changing === true ||
            (pool?.state === 'ending' && pool.to_restart.length + pool.more_to_restart + pool.to_edit.length === 0)
    )
    const poolStopped = $derived(pool?.stopped === true)

    $effect(() => {
        if (!settingPool && !poolStopped) {
            return
        }

        const timer = setInterval(() => router.reload({ only: ['pool', 'connected'] }), settingPool ? 4000 : 15000)

        return () => clearInterval(timer)
    })

    let switching = $state(false)
    let shownOn = untrack(() => server.id)

    $effect(() => {
        if (server.id !== shownOn) {
            shownOn = server.id
            router.reload()
        }
    })

    const replicaMoving = $derived(['starting', 'copying', 'switching', 'stopping'].includes(replica?.state ?? 'off'))
    const appsFollowing = $derived((replica?.apps.length ?? 0) > 0)
    const replicaSettling = $derived(replicaMoving || appsFollowing || replica?.state === 'returning')

    $effect(() => {
        if (!replicaSettling) {
            return
        }

        const timer = setInterval(
            () => router.reload({ only: ['replica', 'server', 'database', 'stopped', 'connected', 'link_host'] }),
            replicaMoving || appsFollowing ? 3000 : 8000
        )

        return () => clearInterval(timer)
    })

    const unlinked = $derived(connected.filter((app) => app.link?.state === 'failed'))

    const linking = $derived(connected.some((app) => app.link?.state === 'linking'))

    $effect(() => {
        if (!linking) {
            return
        }

        const timer = setInterval(() => router.reload({ only: ['connected'] }), 3000)

        return () => clearInterval(timer)
    })

    function relink(href: string) {
        working = true
        router.post(href, {}, { preserveScroll: true, onFinish: () => (working = false) })
    }

    const START_POLLS = 20
    let startPolls = $state(START_POLLS)

    $effect(() => {
        if (!stopped || stopped.error || startPolls >= START_POLLS) {
            return
        }

        const timer = setTimeout(() => {
            startPolls += 1
            router.reload({ only: ['stopped', 'database', 'health', 'queries', 'engine'] })
        }, 3000)

        return () => clearTimeout(timer)
    })

    function startEngine() {
        working = true
        router.post(
            route('servers.databases.engine.start', [server.id, database.id]),
            {},
            {
                preserveScroll: true,
                onSuccess: () => (startPolls = 0),
                onFinish: () => (working = false)
            }
        )
    }

    function showPassword() {
        working = true
        router.post(
            route('servers.databases.password.show', [server.id, database.id]),
            {},
            { preserveScroll: true, onFinish: () => (working = false) }
        )
    }

    function rotate() {
        working = true
        router.put(
            route('servers.databases.password.update', [server.id, database.id]),
            {},
            { preserveScroll: true, onFinish: () => ((working = false), (rotating = false), (copied = null)) }
        )
    }

    async function copy(what: 'password' | 'url', value: string) {
        await navigator.clipboard.writeText(value)
        copied = what
    }

    function backup() {
        router.post(route('servers.databases.backup', [server.id, database.id]), {}, { preserveScroll: true })
    }

    function askCopy(row: BackupRow) {
        copying = row
        copyError = undefined
        copyOn = firstPlace(placesFor(row))
    }

    function placesFor(row: BackupRow | null): RestorePlace[] {
        return restore_places.map((place) =>
            place.reason !== null || place.id === server.id || row?.in_s3
                ? place
                : { ...place, reason: "this backup isn't in S3" }
        )
    }

    function copyBackup() {
        if (!copying) {
            return
        }

        working = true
        copyError = undefined
        router.post(
            route('servers.databases.copy', [server.id, database.id]),
            { stamp: copying.stamp, on: copyOn },
            {
                onSuccess: () => (copying = null),
                onError: (errors) => (copyError = errors.on ?? errors.stamp ?? 'Pick a server from the list.'),
                onFinish: () => (working = false)
            }
        )
    }

    function moveToOwnRedis() {
        working = true
        router.post(
            route('servers.databases.own-redis', [server.id, database.id]),
            {},
            { preserveScroll: true, onFinish: () => ((working = false), (moving = false)) }
        )
    }

    function stopDeleting() {
        typed = ''
        deleting = false
    }
</script>

<AppHead title={database.name} />

<BackLink
    href={server.href ?? sqlite?.href ?? route('dashboard')}
    label={server.href ? server.name : (sqlite?.app ?? 'Fleet')}
/>

<div class="mb-6 flex flex-wrap items-end justify-between gap-6">
    <div class="min-w-0">
        <div class="flex flex-wrap items-center gap-3">
            <h1 class="type-h1 m-0 font-mono font-medium">{database.name}</h1>
            <Badge variant={badge.tone === 'accent' ? 'default' : badge.tone} dot>{badge.label}</Badge>
        </div>
        <p class="type-body-sm mt-1.5 text-muted-foreground">
            {ENGINES[database.type] ?? database.type} · on {server.name} · {#if sqlite}part of <Link
                    href={sqlite.href}
                    class="focus-ring rounded-sm font-mono text-muted-foreground">{sqlite.app}</Link
                >{:else if database.is_external}existing server{:else}{linkedTo === ''
                    ? 'localhost only'
                    : 'your servers only'}{/if}{#if place}<span data-testid="database-project"
                    >&nbsp;· {#if place.href}<Link href={place.href} class="focus-ring rounded-sm text-muted-foreground"
                            >{place.label}</Link
                        >{:else}{place.label}{/if}</span
                >{/if}
        </p>
        {#if offsite && !offsite.error}
            <p class="type-body-sm mt-1 text-muted-foreground" data-testid="offsite-status">
                {offsite.sent
                    ? `Last sent to S3 ${offsite.sent}`
                    : `Not sent to S3 yet. Databases go ${schedule?.every === 'hour' ? 'at half past every hour' : 'every night at 02:30'}.`}
            </p>
        {:else if !offsite && schedule?.last}
            <p class="type-body-sm mt-1 text-muted-foreground" data-testid="backup-status">
                Last backed up {schedule.last}
            </p>
        {/if}
    </div>
    <div class="flex flex-wrap gap-2 max-sm:w-full">
        {#if data_href}
            <Link
                href={data_href}
                class={cn(buttonVariants({ variant: 'outline' }), 'max-sm:h-11 max-sm:flex-1')}
                data-testid="browse-data">Browse data</Link
            >
        {/if}
        {#if can.backup}
            <Button
                variant="outline"
                class="max-sm:h-11 max-sm:flex-1"
                disabled={unavailable || database.status === 'away'}
                onclick={backup}>Back up now</Button
            >
        {/if}
    </div>
</div>

{#if needed_extension}
    <NeededExtension
        needed={needed_extension}
        {extensions}
        {server}
        {database}
        busy={stopped !== null || version?.state === 'running'}
    />
{/if}

{#if database.status === 'failed'}
    <div
        class="tint-destructive mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 max-sm:items-start max-sm:px-3.5"
        data-testid="database-not-created"
    >
        <OctagonAlert class="size-4.5 shrink-0 text-destructive max-sm:size-4" />
        <span class="min-w-0 flex-1 text-[13.5px] max-sm:basis-[calc(100%-1.75rem)] max-sm:text-[12.5px]">
            <span class="font-semibold">Coresmith couldn't create {database.name} on {server.name}.</span>
            {database.creation_error ?? 'Check the server is online, then try again.'}
        </span>
        {#if can.retry}
            <button
                type="button"
                class="focus-ring quick-action h-8! px-3! text-[12.5px]! disabled:cursor-not-allowed disabled:opacity-50 max-sm:ml-7 max-sm:h-11!"
                disabled={working}
                onclick={retry}>Try again</button
            >
        {/if}
    </div>
{:else if creating}
    <p class="type-body-sm mb-4 text-muted-foreground" data-testid="database-creating">
        Coresmith is creating it on {server.name}. This page updates when it's ready.
    </p>
{/if}

{#if stopped}
    <div
        class="tint-destructive mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 max-sm:items-start max-sm:px-3.5"
        role="alert"
        data-testid="engine-stopped"
    >
        <OctagonAlert class="size-4.5 shrink-0 text-destructive max-sm:size-4" />
        <span class="min-w-0 flex-1 text-[13.5px] max-sm:basis-[calc(100%-1.75rem)] max-sm:text-[12.5px]">
            <span class="font-semibold">{stopped.name} on {server.name} isn't running.</span>
            {stopped.error ??
                `Apps can't reach their databases.${stopped.since ? ` Coresmith found it stopped ${stopped.since}.` : ''}`}
        </span>
        {#if stopped.can_start}
            <button
                type="button"
                class="focus-ring quick-action h-8! px-3! text-[12.5px]! disabled:cursor-not-allowed disabled:opacity-50 max-sm:ml-7 max-sm:h-11!"
                disabled={working || startPolls < START_POLLS}
                onclick={startEngine}>{startPolls < START_POLLS ? 'Starting…' : `Start ${stopped.name}`}</button
            >
        {/if}
    </div>
{/if}

{#if replica}
    <ReplicaNotice {replica} {server} {database} stopped={stopped !== null} onSwitch={() => (switching = true)} />
{/if}

{#if database.status === 'away' && !replica?.down}
    {#snippet toItsBackups()}
        <a href="#backups" class="focus-ring quick-action h-8! px-3! text-[12.5px]! max-sm:ml-7 max-sm:h-11!"
            >Go to its backups</a
        >
    {/snippet}
    <AwayNotice
        server={server.name}
        advice={comesFrom === null
            ? null
            : `If it's gone, make ${database.name} again on another server, from ${comesFrom === 'minute' ? 'the newest moment in your bucket' : 'its newest backup'}.`}
        action={comesFrom === null ? undefined : toItsBackups}
    />
{/if}

{#if restore?.copy_of}
    <CopyNotice {restore} {server} {database} />
{/if}

{#if offsite?.error}
    <p class="tint-warning mb-4 rounded-xl border px-4.5 py-3 text-[13.5px]" data-testid="offsite-status">
        {offsite.error}
    </p>
{/if}

{#snippet backupsCard()}
    {#if takesBackups && schedule}
        <BackupsCard
            serverName={server.name}
            databaseName={database.name}
            {backups}
            {schedule}
            restore={restore?.copy_of ? null : restore}
            s3={offsite !== null}
            canRestore={can.restore}
            canBackup={can.backup}
            canCopy={can.copy}
            downloadHref={can.viewCredentials
                ? (row) => route('servers.databases.backups.download', [server.id, database.id, row.stamp])
                : null}
            onCopy={askCopy}
            gaveUp={polls >= LISTING_POLLS}
            onRestore={(row) => (restoring = row)}
            onBackup={backup}
        />
    {/if}
{/snippet}

{#if sections.length > 2}
    <SectionIndex {sections} />
{/if}

<div class="flex flex-col gap-10 max-sm:gap-8">
    {#if sqlite}
        <div class="grid grid-cols-2 items-start gap-4 max-[900px]:grid-cols-1">
            <div class="flex min-w-0 flex-col gap-4">
                <SqliteCard {sqlite} name={database.name} serverName={server.name} />
            </div>
            <div class="flex min-w-0 flex-col gap-4">
                {@render backupsCard()}
            </div>
        </div>
    {:else}
        <section id="connect" aria-labelledby="connect-title" class="scroll-mt-16">
            <h2 id="connect-title" class="type-h2 m-0 mb-4 max-sm:mb-3">Connect</h2>
            <div class="grid grid-cols-2 items-start gap-4 max-[900px]:grid-cols-1">
                <div class="flex min-w-0 flex-col gap-4">
                    <div class="rounded-xl border border-border bg-card px-5.5 py-5">
                        <h3 class="type-h3 m-0 mb-1">Connection</h3>
                        <p
                            class="mb-3 text-[12.5px] text-muted-foreground"
                            data-testid={database.is_external ? 'external-database-note' : undefined}
                        >
                            {database.is_external
                                ? `Coresmith created this database on a ${ENGINES[database.type] ?? database.type} server that was already on ${server.name}. It never reconfigures, restarts or removes that server, so check its network settings yourself.`
                                : linkedTo === '' || !link_host
                                  ? `Apps on ${server.name} reach it over localhost. It isn't exposed to the internet.`
                                  : `Apps on ${server.name} reach it over localhost, and apps on ${linkedTo} at ${link_host} through a private link. It isn't exposed to the internet.`}
                        </p>
                        <div class="font-mono text-[12.5px] leading-[1.9] text-muted-foreground">
                            <div>host {database.host}</div>
                            <div>port {database.port}</div>
                            {#if database.db_user && !redis}<div>user {database.db_user}</div>{/if}
                            {#if password !== null}
                                <div class="break-all text-foreground" data-testid="database-password">
                                    password {password}
                                </div>
                            {/if}
                        </div>
                        <pre
                            class="terminal mt-3 text-[11.5px] break-all whitespace-pre-wrap"
                            data-testid="database-url">{dsn}</pre>
                        {#if database.has_password && made}
                            <p class="mt-2 text-[12px] text-muted-foreground" data-testid="database-password-note">
                                {password !== null
                                    ? "Copy it now. It isn't shown again; rotate it if you lose it."
                                    : database.password_shown
                                      ? 'The password was shown once and is encrypted at rest. Rotate it if you lose it.'
                                      : 'The password can be shown once, then only rotating gives you a new one. Both are recorded in the activity log.'}
                            </p>
                            {#if can.viewCredentials}
                                <div class="mt-3 flex flex-wrap gap-2">
                                    {#if password === null && !database.password_shown}
                                        <Button variant="outline" size="sm" disabled={working} onclick={showPassword}
                                            >Show password</Button
                                        >
                                    {:else if password !== null}
                                        <Button variant="outline" size="sm" onclick={() => copy('password', password)}
                                            >{copied === 'password' ? 'Copied' : 'Copy password'}</Button
                                        >
                                        <Button variant="outline" size="sm" onclick={() => copy('url', dsn)}
                                            >{copied === 'url' ? 'Copied' : 'Copy URL'}</Button
                                        >
                                    {/if}
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        disabled={working}
                                        onclick={() => (rotating = true)}>Rotate password</Button
                                    >
                                </div>
                            {/if}
                        {:else if !database.has_password}
                            <p class="mt-2 text-[12px] text-muted-foreground" data-testid="shared-redis-note">
                                It has no password, so every app on {server.name} can read and change what's in it.
                            </p>
                            {#if can.viewCredentials}
                                <div class="mt-3">
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        disabled={working}
                                        onclick={() => (moving = true)}>Give it its own Redis</Button
                                    >
                                </div>
                            {/if}
                        {/if}
                    </div>
                    {#if tunnel}
                        <TunnelCard {tunnel} {database} serverName={server.name} {password} />
                    {/if}
                </div>
                <div class="flex min-w-0 flex-col gap-4">
                    <div class="rounded-xl border border-border bg-card px-5.5 py-5">
                        <h3 class="type-h3 m-0 mb-1">Access</h3>
                        <p class="mb-3 text-[12.5px] text-muted-foreground">
                            {database.shared_redis
                                ? `No user of its own. Every app on ${server.name} shares it.`
                                : redis
                                  ? 'An instance of its own. Only apps with its password get in.'
                                  : 'Its own user, with only the privileges its app needs.'}
                        </p>
                        <div class="font-mono text-[12.5px] leading-[1.9] text-muted-foreground">
                            {#if !redis}<div>privileges {database.privilege_level}</div>{/if}
                            <div>
                                {database.is_external
                                    ? 'reachable as its server allows'
                                    : `reachable from ${listed(['localhost', ...(elsewhere.length > 2 ? [linkedTo] : elsewhere)])}`}
                            </div>
                        </div>
                        {#if connected.length > 0}
                            <div class="mt-4 border-t border-border pt-3.5" data-testid="connected-apps">
                                <h4 class="type-caption m-0 mb-1 text-muted-foreground">Connected apps</h4>
                                <ul class="m-0 flex list-none flex-wrap gap-x-4 p-0">
                                    {#each connected as app (app.href)}
                                        <li>
                                            <Link
                                                href={app.href}
                                                class="focus-ring inline-flex min-h-7 items-center rounded-sm font-mono text-[12.5px] text-primary-strong underline-offset-4 hover:underline"
                                                >{app.name}</Link
                                            >{#if app.server}<span class="text-[12.5px] text-muted-foreground"
                                                    >&nbsp;on {app.server}{app.link?.state === 'linking'
                                                        ? ', linking…'
                                                        : ''}</span
                                                >{/if}
                                        </li>
                                    {/each}
                                </ul>
                                <OlderSettings
                                    apps={connected}
                                    href={restartAppsHref}
                                    reload={['connected', 'pool']}
                                    class="mt-2.5"
                                />
                                {#each unlinked as app (app.href)}
                                    <div
                                        class="tint-warning mt-2.5 rounded-lg border px-3.5 py-3 text-[12.5px]"
                                        role="status"
                                        data-testid="link-failed"
                                    >
                                        <p class="m-0">{app.link?.error}</p>
                                        {#if app.link?.retry}
                                            {@const retryHref = app.link.retry}
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                class="mt-2.5 max-sm:h-11"
                                                disabled={working}
                                                onclick={() => relink(retryHref)}>Try again</Button
                                            >
                                        {/if}
                                    </div>
                                {/each}
                                <p class="mt-1.5 text-[12px] text-muted-foreground">
                                    Their variables hold its password, so anyone who can edit their variables can read
                                    it.
                                </p>
                            </div>
                        {/if}
                    </div>
                    {#if users}
                        <UsersCard {users} {server} {database} {tunnel} stopped={stopped !== null} />
                    {/if}
                </div>
            </div>
        </section>
        {#if health || numbers || (queries && !stopped)}
            <section id="health" aria-labelledby="health-title" class="scroll-mt-16">
                <h2 id="health-title" class="type-h2 m-0 mb-4 max-sm:mb-3">Health</h2>
                <div class="flex flex-col gap-4">
                    {#if health || numbers}
                        <div
                            class={cn(
                                'grid items-start gap-4 max-[900px]:grid-cols-1',
                                health && numbers ? 'grid-cols-2' : 'grid-cols-1'
                            )}
                        >
                            {#if health}
                                <HealthCard
                                    {health}
                                    databaseName={database.name}
                                    serverName={server.name}
                                    gaveUp={healthPolls >= HEALTH_POLLS}
                                    canRaise={engine?.can_change ?? false}
                                    dataHref={data_href}
                                    logsHref={logs_href}
                                    stopped={stopped?.name ?? null}
                                />
                            {/if}
                            {#if numbers}
                                <NumbersCard
                                    {numbers}
                                    type={database.type}
                                    serverName={server.name}
                                    canRaise={engine?.can_change ?? false}
                                />
                            {/if}
                        </div>
                    {/if}
                    {#if queries && !stopped}
                        <QueriesCard
                            {queries}
                            external={database.is_external}
                            databaseName={database.name}
                            serverName={server.name}
                            href={route('servers.databases.queries.index', [server.id, database.id])}
                            turnOnHref={route('servers.databases.queries.on', [server.id, database.id])}
                            gaveUp={queryPolls >= HEALTH_POLLS}
                        />
                    {/if}
                </div>
            </section>
        {/if}
        {#if (takesBackups && schedule) || history || replica || can.import}
            <section id="backups" aria-labelledby="backups-title" class="scroll-mt-16">
                <h2 id="backups-title" class="type-h2 m-0 mb-4 max-sm:mb-3">Backups</h2>
                <div class="grid grid-cols-2 items-start gap-4 max-[900px]:grid-cols-1">
                    <div class="flex min-w-0 flex-col gap-4">
                        {@render backupsCard()}
                        {#if replica}
                            <ReplicaCard
                                {replica}
                                {server}
                                {database}
                                busy={running || version?.state === 'running'}
                                bind:switching
                            />
                        {/if}
                    </div>
                    <div class="flex min-w-0 flex-col gap-4">
                        {#if history}
                            <HistoryCard
                                {history}
                                {server}
                                {database}
                                busy={running || version?.state === 'running'}
                                stopped={stopped !== null}
                            />
                        {/if}
                        {#if can.import}
                            <div class="rounded-xl border border-border bg-card px-5.5 py-5" data-testid="import-card">
                                <h3 class="type-h3 m-0 mb-1">Import data</h3>
                                <p class="m-0 mb-3 text-[12.5px] text-muted-foreground">
                                    Bring in a database from another host, using its address or a link to a dump.
                                </p>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    disabled={unavailable}
                                    onclick={() => (importing = true)}>Import data</Button
                                >
                            </div>
                        {/if}
                    </div>
                </div>
            </section>
        {/if}
        {#if tuned}
            <section id="settings" aria-labelledby="settings-title" class="scroll-mt-16">
                <h2 id="settings-title" class="type-h2 m-0 mb-4 max-sm:mb-3">Settings</h2>
                <div class="grid grid-cols-2 items-start gap-4 max-[900px]:grid-cols-1">
                    <div class="flex min-w-0 flex-col gap-4">
                        {#if redis_memory}
                            {#key redis_memory.memory_mb + redis_memory.role}
                                <RedisMemoryCard
                                    redis={redis_memory}
                                    serverName={server.name}
                                    href={route('servers.databases.redis.update', [server.id, database.id])}
                                />
                            {/key}
                        {/if}
                        {#if engine}
                            <EngineCard
                                {engine}
                                serverName={server.name}
                                href={route('servers.databases.engine.update', [server.id, database.id])}
                            />
                        {/if}
                        {#if version}
                            <VersionCard
                                {version}
                                {server}
                                databaseId={database.id}
                                busy={stopped !== null || engine?.changing || running}
                            />
                        {/if}
                    </div>
                    <div class="flex min-w-0 flex-col gap-4">
                        {#if pool}
                            <PoolCard
                                {pool}
                                serverName={server.name}
                                databaseName={database.name}
                                href={route('servers.databases.pool.store', [server.id, database.id])}
                                apps={live.map((app) => app.name)}
                                restartHref={restartAppsHref}
                                busy={unavailable}
                            />
                        {/if}
                        {#if extensions}
                            <ExtensionsCard
                                {extensions}
                                {server}
                                {database}
                                busy={stopped !== null || running || version?.state === 'running'}
                            />
                        {/if}
                    </div>
                </div>
            </section>
        {/if}
    {/if}
    {#if can.delete}
        {#snippet deleteIt()}
            <Button
                variant="outline"
                size="sm"
                class="text-destructive-strong max-sm:min-h-11"
                onclick={() => (deleting = true)}>{sqlite ? 'Stop its backups' : 'Delete this database'}</Button
            >
        {/snippet}
        <SectionCard
            title="Danger zone"
            level={2}
            description={database.shared_redis
                ? "Removes it from Coresmith. The shared Redis keeps running and keeps what's in it."
                : redis
                  ? `Stops and removes its Redis instance on ${server.name}, with everything in it.`
                  : sqlite
                    ? `If ${sqlite.app} doesn't use SQLite any more, stop looking for its files.`
                    : `Drops it and its user from ${server.name}. Take a backup first if anything still needs the data.`}
            actions={deleteIt}
            danger
            testid="danger-zone"
        />
    {/if}
</div>

<Dialog.Root bind:open={moving}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Give {database.name} a Redis of its own?</Dialog.Title>
            <Dialog.Description
                >Coresmith starts a Redis on a free port with its own password and shows the password once. What's in
                the shared Redis stays there: queued jobs, sessions and cached values don't move. {connected.length ===
                0
                    ? 'Apps keep using the shared Redis until you give them the new port and password.'
                    : handsOver('the new port and password')}</Dialog.Description
            >
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" onclick={() => (moving = false)}>Keep it shared</Button>
            <Button disabled={working} onclick={moveToOwnRedis}>Give it its own Redis</Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root open={copying !== null} onOpenChange={(open) => !open && (copying = null)}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Restore the backup from {copying?.when} as a new database?</Dialog.Title>
            <Dialog.Description
                >Coresmith creates a database{restore_places.length > 1 ? '' : ` on ${server.name}`} with a user and password
                of its own, and fills it with that backup. {database.name} and the apps using it stay as they are.</Dialog.Description
            >
        </Dialog.Header>
        <RestorePlaceSelect
            id="copy-on"
            class="mt-4"
            places={placesFor(copying)}
            bind:value={copyOn}
            error={copyError}
        />
        <Dialog.Footer class="mt-6">
            <Button variant="ghost" type="button" onclick={() => (copying = null)}>Cancel</Button>
            <Button disabled={working || (restore_places.length > 0 && copyOn === '')} onclick={copyBackup}
                >{working ? 'Creating…' : 'Create the database'}</Button
            >
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root bind:open={rotating}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Rotate the password of {database.name}?</Dialog.Title>
            <Dialog.Description
                >{connected.length === 0
                    ? 'Apps using the current password lose access until you give them the new one.'
                    : handsOver('the new password')}</Dialog.Description
            >
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" onclick={() => (rotating = false)}>Keep it</Button>
            <Button disabled={working} onclick={rotate}>Rotate it</Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root bind:open={deleting} onOpenChange={(open) => !open && (typed = '')}>
    <Dialog.Content>
        <Form
            method="delete"
            action={route('servers.databases.destroy', [server.id, database.id])}
            options={{ preserveScroll: true }}
            onSuccess={stopDeleting}
        >
            {#snippet children({ errors, processing })}
                <Dialog.Header>
                    <Dialog.Title
                        >{sqlite ? `Stop backing up ${database.name}?` : `Delete ${database.name}?`}</Dialog.Title
                    >
                    <Dialog.Description
                        >{database.shared_redis
                            ? `It's removed from Coresmith. The shared Redis on ${server.name} keeps running and keeps what's in it.`
                            : redis
                              ? `Coresmith stops and removes its Redis instance on ${server.name}. Everything in it is gone and apps using it stop working.`
                              : sqlite
                                ? `The backups stay on ${server.name}${offsite ? ' and in S3' : ''}, but this page goes, so you can't restore them from here. If ${sqlite.app} keeps SQLite files again, backups start again.`
                                : `Coresmith drops it and its user from ${server.name}. Everything in it is gone and apps using it stop working. Take a backup first if anything still needs the data.`}</Dialog.Description
                    >
                </Dialog.Header>
                <div class="mt-4">
                    <TypeToConfirm
                        id="delete-confirm"
                        name="confirm"
                        expected={database.name}
                        label="Type {database.name} to confirm"
                        error={errors.confirm}
                        bind:value={typed}
                    />
                </div>
                <Dialog.Footer>
                    <Button variant="ghost" type="button" onclick={stopDeleting}
                        >{sqlite ? 'Keep them' : 'Keep it'}</Button
                    >
                    <Button variant="destructive" type="submit" disabled={processing || typed !== database.name}
                        >{sqlite ? 'Stop its backups' : 'Delete it'}</Button
                    >
                </Dialog.Footer>
            {/snippet}
        </Form>
    </Dialog.Content>
</Dialog.Root>

{#if can.import}
    <ImportDialog bind:open={importing} {server} {database} {empty} address={import_address} {apps} />
{/if}

{#if can.restore}
    <RestoreDialog
        bind:backup={restoring}
        serverId={server.id}
        databaseId={database.id}
        databaseName={database.name}
        stops={sqlite?.running ? sqlite.app : null}
        {apps}
    />
{/if}
