<script module lang="ts">
    export const layout = { detail: true }
</script>

<script lang="ts">
    import AppHead from '@/components/AppHead.svelte'
    import CronJobsCard from '@/components/applications/CronJobsCard.svelte'
    import type { DeployScript } from '@/components/applications/DeployScriptCard.svelte'
    import DeployScriptCard from '@/components/applications/DeployScriptCard.svelte'
    import ExpectedDatabaseBanner from '@/components/applications/ExpectedDatabaseBanner.svelte'
    import HealthCard from '@/components/applications/HealthCard.svelte'
    import MoveBanner from '@/components/applications/MoveBanner.svelte'
    import MoveDialog from '@/components/applications/MoveDialog.svelte'
    import type { PhpLimits } from '@/components/applications/PhpLimitsCard.svelte'
    import PhpLimitsCard from '@/components/applications/PhpLimitsCard.svelte'
    import type { ObjectStorage } from '@/components/applications/ObjectStorageCard.svelte'
    import ObjectStorageCard from '@/components/applications/ObjectStorageCard.svelte'
    import ProcessesCard from '@/components/applications/ProcessesCard.svelte'
    import RepositoryCheckBanner from '@/components/applications/RepositoryCheckBanner.svelte'
    import RuntimeCard from '@/components/applications/RuntimeCard.svelte'
    import RuntimeVersionPicker from '@/components/applications/RuntimeVersionPicker.svelte'
    import SectionIndex from '@/components/applications/SectionIndex.svelte'
    import AwayNotice from '@/components/AwayNotice.svelte'
    import BackLink from '@/components/BackLink.svelte'
    import CardFact from '@/components/CardFact.svelte'
    import CardFacts from '@/components/CardFacts.svelte'
    import DnsRecords from '@/components/DnsRecords.svelte'
    import FieldError from '@/components/FieldError.svelte'
    import OlderSettings from '@/components/OlderSettings.svelte'
    import TagEditor from '@/components/projects/TagEditor.svelte'
    import SectionCard, { bandX } from '@/components/SectionCard.svelte'
    import ToggleRow from '@/components/ToggleRow.svelte'
    import { Badge } from '@/components/ui/badge'
    import { Button } from '@/components/ui/button'
    import { Checkbox } from '@/components/ui/checkbox'
    import * as Collapsible from '@/components/ui/collapsible'
    import * as Dialog from '@/components/ui/dialog'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import { Textarea } from '@/components/ui/textarea'
    import type { AppMove } from '@/lib/app-moves'
    import type { AppSetup, PageSection, ProcessRow, RecentDeploy, RuntimeRow } from '@/lib/app-page'
    import type { CronCard, CronSend } from '@/lib/cron'
    import type { AppSettings, ExpectedDatabase } from '@/lib/databases'
    import type { RepositoryCheck } from '@/lib/detection'
    import type { DnsRecord, DnsTarget } from '@/lib/dns'
    import { addressLabel, domainTwin, namedTargets, pairedTwin } from '@/lib/dns'
    import { explorerState, togglePin } from '@/lib/explorer.svelte'
    import type { EntityState } from '@/lib/fleet'
    import { follow } from '@/lib/live.svelte'
    import type { RuntimeChoices } from '@/lib/runtimes'
    import { cn } from '@/lib/utils'
    import { REFRESH_HEADERS } from '@/lib/visits'
    import { Form, Link, page, router } from '@inertiajs/svelte'
    import { ChevronRight, CircleArrowUp, ExternalLink, OctagonAlert, Pin, TriangleAlert, X } from '@lucide/svelte'
    import { onDestroy, onMount, untrack } from 'svelte'

    type Toggle = {
        key: string
        label: string
        description: string
        on: boolean
        busy_on: string
        busy_off: string
        href: string
        disabled: boolean
        starting: boolean
        failure: string | null
        failure_log: string | null
    }
    type LogLine = { time: string; text: string }
    type Release = {
        id: string
        commit: string | null
        message: string | null
        author: string | null
        branch: string | null
        when: string | null
        full: string | null
    }

    let {
        server,
        place = null,
        tag_suggestions = [],
        deploy_script,
        setup,
        application,
        toggles = [],
        addresses,
        cron,
        php = null,
        can,
        runtime_choices = [],
        held = null,
        processes = [],
        runtimes = [],
        recent_deploys = [],
        move = null,
        move_href = null
    }: {
        server: { id: string; name: string; href: string | null; away?: boolean }
        place: { label: string; href: string | null } | null
        application: {
            id: string
            name: string
            tags: string[]
            tags_href: string | null
            state: EntityState
            kind: string
            runtime: string
            domain: string | null
            additional_domains: string[]
            default_domain: string | null
            address_domain: string | null
            address_pick: { domain: string; suggested: string; href: string } | null
            address_picked: boolean
            default_address: {
                domain: string
                address: string | null
                state: 'open' | 'taken' | 'unavailable'
                href: string
            } | null
            domain_remove_href: string | null
            redirects: { domain: string; to: string }[]
            redirect_offers: { domain: string; to: string }[]
            redirect_href: string | null
            certificates: {
                checked_at: string
                domains: Record<
                    string,
                    {
                        state: 'valid' | 'expiring' | 'expired' | 'none' | 'pending' | 'waiting'
                        expires_at: string | null
                        days: number | null
                        label: string
                        title: string
                    }
                >
            } | null
            domain_reach: {
                domain: string
                ready: boolean | null
                problems: string[]
                notes: string[]
                records: DnsRecord[]
                checked: string | null
            }[]
            uptime: {
                percent: string
                days: { date: string; state: 'full' | 'gaps' | 'down' | 'none'; title: string }[]
                label: string
                note: string
            } | null
            domain_check_href: string
            dns_targets: DnsTarget[]
            repository: string | null
            branch: string
            current_release: string | null
            release: Release | null
            rollback_href: string | null
            stopped: boolean
            maintenance: boolean
            deploy_key: {
                fingerprint: string | null
                short: string | null
                public_key: string
            } | null
            repository_link?: {
                provider: string
                repository: string | null
                state: 'pending' | 'linked' | 'failed'
                message: string | null
                retry_href: string | null
            } | null
            github: {
                repository: string
                branch: string
                usable: boolean
                problem: 'removed' | 'suspended' | null
                settings_href: string
            } | null
            environment: { key: string; value: string; secret: boolean; empty: boolean }[]
            databases: { name: string; href: string; status: string; server?: string | null }[]
            sqlite: { href: string; last: string | null; failing: boolean } | null
            expected_databases: ExpectedDatabase[]
            databases_href: string
            object_storage: ObjectStorage | null
            env: string | null
            settings: AppSettings | null
            restarts: boolean
            starts_later: boolean
            settings_href: string | null
            latest_deployment: { state: EntityState; href: string | null; when: string | null } | null
            running_href: string | null
            releases_href: string
            deployments_href: string
            deploy_href: string
            repository_check: RepositoryCheck | null
            logs_href: string
            visit_href: string | null
            terminal_href: string | null
            recent_log_href: string
            last_failed: boolean
            last_failed_live: boolean
            last_failed_reason: string | null
            rollback_failed: { release: string; error: string; worker: string | null } | null
            oom: { process: string; when: string; limit_mb: number; size: string } | null
            runtime_eol: { runtime: string; ended: string; fix: string } | null
        }
        toggles: Toggle[]
        addresses: {
            tailnet: boolean
            preview: boolean
            tailnet_url: string | null
            preview_url: string | null
            problem: string | null
            href: string
        }
        cron: CronCard
        php: PhpLimits | null
        can: {
            update: boolean
            delete: boolean
            deploy: boolean
            move: boolean
            manageEnvironment: boolean
            viewLogs: boolean
        }
        tag_suggestions: string[]
        deploy_script: DeployScript
        setup: AppSetup
        runtime_choices?: (RuntimeChoices & { runtime: string; pin: string | null; href: string })[]
        held: { current: string; newest: string; packages: string[]; command: string } | null
        processes?: ProcessRow[]
        runtimes?: RuntimeRow[]
        recent_deploys?: RecentDeploy[]
        move?: AppMove | null
        move_href?: string | null
    } = $props()

    const sections = $derived<PageSection[]>([
        { id: 'overview', label: 'Overview' },
        { id: 'processes', label: 'Processes' },
        ...(runtimes.length > 0 || php ? [{ id: 'runtime', label: 'Runtime' }] : []),
        { id: 'domains', label: 'Domains' },
        { id: 'deploys', label: 'Deploys' },
        { id: 'environment', label: 'Environment', phone: false },
        ...(application.object_storage ? [{ id: 'storage', label: 'Storage', phone: false }] : []),
        { id: 'schedule', label: 'Schedule', phone: false },
        ...(can.update || can.delete || can.move ? [{ id: 'danger', label: 'Danger zone' }] : [])
    ])
    const explorer = explorerState()
    const pinned = $derived(explorer.pinned.includes(application.id))
    const maintenanceToggle = $derived(toggles.find((toggle) => toggle.key === 'maintenance_mode') ?? null)
    const autoDeployToggle = $derived(toggles.find((toggle) => toggle.key === 'auto_deploy') ?? null)
    const deployDots: Record<string, string> = {
        success: 'bg-success',
        warning: 'bg-warning',
        destructive: 'bg-destructive',
        accent: 'bg-primary',
        default: 'bg-muted-foreground/50'
    }

    const DOMAIN = /^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9-]+)+$/i

    const certificateTones = {
        valid: 'success',
        expiring: 'warning',
        expired: 'destructive',
        none: 'warning',
        pending: 'accent',
        waiting: 'outline'
    } as const

    let busy = $state<Record<string, boolean>>({})
    let dialog = $state<'env' | 'domain' | 'remove' | 'runtime' | 'rename' | 'drop-domain' | null>(null)
    let choosing = $state<string | null>(null)
    const runtimeChoice = $derived(runtime_choices.find((choice) => choice.runtime === choosing) ?? null)
    let droppingDomain = $state<string | null>(null)
    let envText = $state('')
    let envError = $state<string | null>(null)
    let domainInput = $state('')
    let domainError = $state<string | null>(null)
    let domainMode = $state<'address' | 'own'>('own')
    let foundTwin = $state<string | null>(null)
    let redirectTwin = $state(true)
    const twin = $derived(pairedTwin(foundTwin, domainInput.trim().toLowerCase()))
    const addRecords = $derived([
        ...namedTargets(application.dns_targets, domainInput),
        ...(twin && redirectTwin ? namedTargets(application.dns_targets, twin) : [])
    ])
    let labelInput = $state('')
    let labelError = $state<string | null>(null)
    let nameInput = $state('')
    let nameError = $state<string | null>(null)
    let working = $state(false)
    let moving = $state(false)
    const onTheMove = $derived(move != null && ['copying', 'deploying', 'cut_over'].includes(move.state))
    const canMove = $derived(move_href !== null && !onTheMove)
    let copied = $state(false)
    let log = $state<{ lines: LogLine[]; error: string | null; loading: boolean }>({
        lines: [],
        error: null,
        loading: true
    })
    let poll: ReturnType<typeof setInterval> | null = null
    let checking: { cancel: () => void } | null = null
    let cronBusy = $state(false)
    let cronReload: { cancel: () => void } | null = null

    const domains = $derived([...(application.domain ? [application.domain] : []), ...application.additional_domains])
    let checkingReach = $state(false)
    const reachChecked = $derived(application.domain_reach.filter((reading) => reading.checked !== null))
    const redirectNames = $derived(new Set(application.redirects.map((redirect) => redirect.domain)))
    const advice = $derived(
        application.domain_reach.filter(
            (reading) =>
                (reading.problems.length > 0 || reading.notes.length > 0 || reading.records.length > 0) &&
                !(
                    redirectNames.has(reading.domain) &&
                    application.certificates?.domains[reading.domain]?.state === 'valid'
                )
        )
    )

    function waitingForDns(domain: string) {
        const state = application.certificates?.domains[domain]?.state

        return (
            state === 'waiting' ||
            (state === 'none' && application.domain_reach.find((reading) => reading.domain === domain)?.ready !== true)
        )
    }

    function domainRole(domain: string, index: number) {
        if (index === 0) {
            return 'primary'
        }

        return domain === application.default_domain ? 'default' : 'alias'
    }

    function askToDrop(domain: string) {
        droppingDomain = domain
        dialog = 'drop-domain'
    }

    function dropDomain() {
        if (!application.domain_remove_href || !droppingDomain) {
            return
        }

        working = true
        router.delete(application.domain_remove_href, {
            data: { domain: droppingDomain },
            preserveScroll: true,
            onSuccess: () => (dialog = null),
            onFinish: () => (working = false)
        })
    }

    let linking = $state(false)

    function linkAgain() {
        if (!application.repository_link?.retry_href) {
            return
        }

        linking = true
        router.post(
            application.repository_link.retry_href,
            {},
            { preserveScroll: true, onFinish: () => (linking = false) }
        )
    }

    function useDefaultAddress() {
        if (!application.default_address) {
            return
        }

        working = true
        router.post(application.default_address.href, {}, { preserveScroll: true, onFinish: () => (working = false) })
    }
    const reachWhen = $derived(reachChecked[0]?.checked === 'now' ? 'just now' : (reachChecked[0]?.checked ?? ''))
    const reachSummary = $derived(
        reachChecked.length === 0
            ? 'Not checked from outside yet.'
            : reachChecked.length === application.domain_reach.length &&
                application.domain_reach.every((reading) => reading.ready === true && reading.notes.length === 0)
              ? `Visitors reach every domain here from the internet. Checked ${reachWhen}.`
              : application.current_release && reachChecked.some((reading) => reading.ready === false)
                ? `Checked ${reachWhen}. Coresmith checks again on its own once a domain points here.`
                : `Checked ${reachWhen}.`
    )
    const failedDeploy = $derived(
        application.last_failed_live
            ? (application.last_failed_reason ??
                  `releases/${application.current_release} is serving. Read the log before pushing again.`)
            : application.current_release
              ? `releases/${application.current_release} is still live.`
              : 'Nothing was live yet.'
    )
    const rollbackTitle = $derived(
        application.rollback_failed?.worker
            ? `${application.rollback_failed.worker} did not start after the rollback.`
            : 'The rollback did not start the app.'
    )
    const sourceAccess = $derived(
        !application.repository
            ? null
            : application.github?.usable
              ? 'Cloned through the GitHub App with a one-hour, read-only token for this repository. Nothing long-lived is stored on the server.'
              : application.github
                ? 'Cloned through GitHub, which needs connecting again.'
                : application.repository_link?.state === 'linked'
                  ? `Cloned with this app's read-only deploy key, which Coresmith added to ${application.repository_link.repository} on ${application.repository_link.provider} with a webhook for pushes.`
                  : application.repository_link?.state === 'pending'
                    ? `Coresmith is adding this app's deploy key and a webhook for pushes to ${application.repository_link.repository} on ${application.repository_link.provider}.`
                    : application.deploy_key
                      ? "Cloned with this app's deploy key, Ed25519 and read-only. Provider tokens are never used for git operations."
                      : 'Cloned over HTTPS without a key, so the repository has to be public.'
    )
    const starting = $derived(toggles.some((toggle) => toggle.starting))
    const failedToggles = $derived(toggles.filter((toggle) => toggle.failure))

    $effect(() => {
        if (!starting) {
            return
        }

        const timer = setInterval(() => {
            if (!Object.values(busy).some(Boolean)) {
                router.reload({ only: ['toggles'], onCancelToken: (token) => (checking = token) })
            }
        }, 3000)

        return () => clearInterval(timer)
    })

    $effect(() => {
        if (cron.state !== 'applying') {
            return
        }

        const timer = setInterval(() => {
            if (!cronBusy && !Object.values(busy).some(Boolean)) {
                router.reload({ only: ['cron'], onCancelToken: (token) => (cronReload = token) })
            }
        }, 3000)

        return () => clearInterval(timer)
    })

    $effect(() => {
        const domain = domainInput.trim().toLowerCase()

        if (dialog !== 'domain' || domainMode !== 'own' || !DOMAIN.test(domain)) {
            foundTwin = null

            return
        }

        const lookup = new AbortController()
        const wait = setTimeout(async () => {
            const found = await domainTwin(
                route(
                    'servers.domain-twin',
                    untrack(() => server.id)
                ),
                domain,
                lookup.signal
            )
            const own = untrack(() => [application.domain, ...application.additional_domains])

            foundTwin = found !== null && !own.includes(found) ? found : null
        }, 300)

        return () => {
            clearTimeout(wait)
            lookup.abort()
        }
    })

    const sendCron: CronSend = (visit) => {
        cronReload?.cancel()
        cronBusy = true
        visit(() => (cronBusy = false))
    }

    function retryCron() {
        sendCron((finish) => router.post(cron.sync_href, {}, { preserveScroll: true, onFinish: finish }))
    }

    let addressBusy = $state<'tailnet' | 'preview' | null>(null)

    function setAddress(kind: 'tailnet' | 'preview', on: boolean) {
        addressBusy = kind
        router.put(
            addresses.href,
            {
                tailnet: kind === 'tailnet' ? on : addresses.tailnet,
                preview: kind === 'preview' ? on : addresses.preview
            },
            { preserveScroll: true, onFinish: () => (addressBusy = null) }
        )
    }

    function flip(toggle: Toggle, on: boolean) {
        if (busy[toggle.key]) {
            return
        }

        checking?.cancel()
        cronReload?.cancel()
        busy = { ...busy, [toggle.key]: true }
        router.put(
            toggle.href,
            { on },
            { preserveScroll: true, onFinish: () => (busy = { ...busy, [toggle.key]: false }) }
        )
    }

    function deploy(fresh = false) {
        working = true
        router.post(
            application.deploy_href,
            { from: 'app', ...(fresh ? { fresh } : {}) },
            { onFinish: () => (working = false) }
        )
    }

    function power() {
        router.post(
            route(application.stopped ? 'servers.applications.start' : 'servers.applications.stop', [
                server.id,
                application.id
            ]),
            {},
            { preserveScroll: true }
        )
    }

    function openEnv() {
        envText = application.env ?? ''
        envError = null
        dialog = 'env'
    }

    function saveEnv(event: SubmitEvent) {
        event.preventDefault()
        const restart = application.restarts && (event.submitter as HTMLButtonElement | null)?.value !== 'save'
        working = true
        router.put(
            route('servers.applications.env.update', [server.id, application.id]),
            { env: envText, restart },
            {
                preserveScroll: true,
                onSuccess: () => (dialog = null),
                onError: (errors) => (envError = errors.env ?? Object.values(errors)[0] ?? null),
                onFinish: () => (working = false)
            }
        )
    }

    const renameAddress = $derived.by(() => {
        const label = addressLabel(nameInput)

        return application.address_domain && label !== '' ? `${label}.${application.address_domain}` : null
    })

    function openRename() {
        nameInput = application.name
        nameError = null
        dialog = 'rename'
    }

    function saveName(event: SubmitEvent) {
        event.preventDefault()
        working = true
        router.put(
            route('servers.applications.update', [server.id, application.id]),
            { name: nameInput },
            {
                preserveScroll: true,
                onSuccess: () => (dialog = null),
                onError: (errors) => (nameError = errors.name ?? Object.values(errors)[0] ?? null),
                onFinish: () => (working = false)
            }
        )
    }

    function checkReach() {
        router.post(
            application.domain_check_href,
            {},
            {
                preserveScroll: true,
                onStart: () => (checkingReach = true),
                onFinish: () => (checkingReach = false)
            }
        )
    }

    function openDomain() {
        domainInput = ''
        domainError = null
        foundTwin = null
        redirectTwin = true
        labelInput = ''
        labelError = null
        domainMode = application.address_pick ? 'address' : 'own'
        dialog = 'domain'
    }

    function pickAddress(event: SubmitEvent) {
        event.preventDefault()
        const pick = application.address_pick
        const label = labelInput.trim().toLowerCase()

        if (pick === null) {
            return
        }

        if (!/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/.test(label)) {
            labelError =
                label === ''
                    ? `Type the name you want before .${pick.domain}.`
                    : 'Use letters, numbers and dashes, and start and end with a letter or number.'

            return
        }

        working = true
        router.put(
            pick.href,
            { label },
            {
                preserveScroll: true,
                onSuccess: () => (dialog = null),
                onError: (errors) => (labelError = errors.label ?? Object.values(errors)[0] ?? null),
                onFinish: () => (working = false)
            }
        )
    }

    function startRedirect(offer: { domain: string; to: string }) {
        if (!application.redirect_href) {
            return
        }

        working = true
        router.post(
            application.redirect_href,
            { domain: offer.to },
            { preserveScroll: true, onFinish: () => (working = false) }
        )
    }

    function stopRedirect(redirect: { domain: string; to: string }) {
        if (!application.redirect_href) {
            return
        }

        working = true
        router.delete(application.redirect_href, {
            data: { domain: redirect.to },
            preserveScroll: true,
            onFinish: () => (working = false)
        })
    }

    function addDomain(event: SubmitEvent) {
        event.preventDefault()
        const value = domainInput.trim().toLowerCase()

        if (!DOMAIN.test(value)) {
            domainError = "That doesn't look like a domain. Try app.example.com."

            return
        }

        working = true
        const choice = twin ? { redirect_twin: redirectTwin } : {}
        const payload = !application.domain
            ? { domain: value, ...choice }
            : application.domain === application.default_domain
              ? {
                    domain: value,
                    additional_domains: [application.domain, ...application.additional_domains],
                    ...choice
                }
              : { additional_domains: [...application.additional_domains, value], ...choice }

        router.put(route('servers.applications.update', [server.id, application.id]), payload, {
            preserveScroll: true,
            onSuccess: () => (dialog = null),
            onError: (errors) =>
                (domainError = errors.domain ?? errors.additional_domains ?? Object.values(errors)[0] ?? null),
            onFinish: () => (working = false)
        })
    }

    function remove() {
        working = true
        router.delete(route('servers.applications.destroy', [server.id, application.id]), {
            onFinish: () => ((working = false), (dialog = null))
        })
    }

    async function copyKey() {
        if (!application.deploy_key) {
            return
        }

        await navigator.clipboard.writeText(application.deploy_key.public_key)
        copied = true
        setTimeout(() => (copied = false), 2000)
    }

    async function loadLog() {
        try {
            const response = await fetch(application.recent_log_href, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...REFRESH_HEADERS }
            })
            const body = (await response.json()) as { lines?: LogLine[]; error?: string | null; pending?: boolean }

            log = {
                lines: body.lines ?? [],
                error: body.error ?? (response.ok ? null : 'The log could not be read.'),
                loading: Boolean(body.pending)
            }
        } catch {
            log = { lines: [], error: 'The log could not be read.', loading: false }
        }
    }

    onMount(() => {
        void loadLog()
        poll = setInterval(() => {
            if (document.visibilityState === 'visible') {
                void loadLog()
            }
        }, 10_000)
    })

    onMount(() =>
        follow({
            only: [
                'application',
                'toggles',
                'panel',
                'app_deploy',
                'processes',
                'runtimes',
                'recent_deploys',
                'move',
                ...('cron' in page.props ? ['cron'] : [])
            ],
            paused: () => working || cronBusy || Object.values(busy).some(Boolean)
        })
    )

    onMount(() => {
        const timer = setInterval(() => {
            if (document.visibilityState === 'visible' && !working && !Object.values(busy).some(Boolean)) {
                router.reload({ only: ['processes'] })
            }
        }, 30_000)

        return () => clearInterval(timer)
    })

    onDestroy(() => {
        if (poll) {
            clearInterval(poll)
        }
    })
</script>

{#snippet dotted(name: string)}{#each name.split('.') as part, index (index)}{#if index > 0}<wbr />.{/if}<span
            class={part.length <= 30 ? 'whitespace-nowrap' : undefined}
        >
            {part}
        </span>{/each}{/snippet}

<AppHead title={application.name} />

<BackLink href={server.href ?? route('dashboard')} label={server.href ? server.name : 'Fleet'} />

<div class="mb-6 flex flex-wrap items-end justify-between gap-6 max-sm:mb-3.5 max-sm:gap-4">
    <div class="min-w-0">
        <div class="flex flex-wrap items-center gap-3 max-sm:gap-2.5">
            <h1 class="type-h1 m-0 font-mono font-medium wrap-anywhere max-sm:text-[24px]">
                {application.name}
            </h1>
            <Badge variant={application.state.tone} dot pulse={application.state.key === 'deploying'}>
                {application.state.label}
            </Badge>
            <button
                type="button"
                class={cn(
                    'focus-ring inline-flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-md bg-transparent transition-colors duration-(--dur-fast) hover:bg-muted max-sm:hidden pointer-coarse:size-11',
                    pinned ? 'text-primary-strong' : 'text-muted-foreground'
                )}
                aria-label="Pin to the explorer"
                aria-pressed={pinned}
                title={pinned ? 'Unpin from the explorer' : 'Pin to the explorer'}
                data-testid="pin-app"
                onclick={() => togglePin(application.id)}
            >
                <Pin class={cn('size-4', pinned && 'fill-current')} aria-hidden="true" />
            </button>
        </div>
        <p class="type-body-sm mt-1.5 text-muted-foreground max-sm:text-[12.5px]">
            <span>{application.kind} · {application.runtime}</span>
            <span data-testid="app-server">
                · on {#if server.href}<Link
                        href={server.href}
                        class="focus-ring rounded-sm font-mono text-[13px] text-muted-foreground max-sm:text-[12px]"
                    >
                        {server.name}
                    </Link>{:else}<span class="font-mono text-[13px] max-sm:text-[12px]">{server.name}</span>{/if}
            </span>
            {#if place}<span data-testid="app-project">
                    · {#if place.href}<Link href={place.href} class="focus-ring rounded-sm text-muted-foreground">
                            {place.label}
                        </Link>{:else}{place.label}{/if}
                </span>{/if}
            {#if application.domain}<span class="sm:hidden">
                    · <span class="inline-block max-w-full truncate align-bottom font-mono text-[12px]">
                        {application.domain}
                    </span>
                </span>{/if}
        </p>
        {#if application.tags.length > 0 || application.tags_href}
            <div class="mt-2" data-testid="app-tags-row">
                <TagEditor
                    name={application.name}
                    tags={application.tags}
                    href={application.tags_href}
                    suggestions={tag_suggestions}
                />
            </div>
        {/if}
    </div>
    {#if application.running_href || can.deploy || can.update || can.viewLogs || application.terminal_href || application.visit_href}
        <div class="flex flex-wrap gap-2 max-sm:w-full">
            {#if application.running_href}
                <Button href={application.running_href} class="max-sm:w-full sm:hidden">Watch deploy</Button>
            {:else if can.deploy}
                <Button
                    disabled={working || application.repository_check !== null}
                    aria-describedby={application.repository_check ? 'repository-check-heading' : undefined}
                    onclick={() => deploy()}
                    class="max-sm:w-full sm:hidden"
                >
                    Deploy
                </Button>
            {/if}
            {#if application.visit_href}
                <Button
                    variant="outline"
                    href={application.visit_href}
                    target="_blank"
                    rel="noopener noreferrer"
                    title={application.domain}
                    class="max-sm:w-full"
                    data-testid="visit-app"
                >
                    Visit<span class="sr-only">{` ${application.domain}, opens in a new tab`}</span><ExternalLink
                        aria-hidden="true"
                    />
                </Button>
            {/if}
            {#if can.viewLogs}
                <Button
                    variant="outline"
                    href={application.logs_href}
                    class="max-sm:w-full sm:hidden"
                    data-testid="open-logs-phone"
                >
                    Logs
                </Button>
            {/if}
            {#if application.terminal_href}
                <Button
                    variant="outline"
                    href={application.terminal_href}
                    class="max-sm:w-full"
                    data-testid="open-terminal"
                >
                    Terminal
                </Button>
            {/if}
            {#if can.update}
                <Button variant="outline" class="max-sm:w-full" onclick={openRename}>Rename</Button>
            {/if}
        </div>
    {/if}
</div>

{#if server.away && !onTheMove}
    {#snippet moveIt()}
        <button
            type="button"
            class="focus-ring quick-action h-8! px-3! text-[12.5px]! max-sm:ml-7 max-sm:h-11!"
            onclick={() => (moving = true)}
        >
            Move it
        </button>
    {/snippet}
    <AwayNotice
        server={server.name}
        advice={canMove ? `If it's gone, move ${application.name} to another server.` : null}
        action={canMove ? moveIt : undefined}
    />
{/if}

{#if move}
    <MoveBanner {move} name={application.name} />
{/if}

{#if application.repository_check}
    <RepositoryCheckBanner check={application.repository_check} canDeploy={can.deploy} />
{/if}

{#if application.stopped || application.maintenance}
    <div
        class="tint-warning mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 max-sm:mb-3 max-sm:items-start max-sm:px-3.5"
        data-testid="offline-banner"
    >
        <TriangleAlert class="size-4.5 shrink-0 text-warning max-sm:size-4" />
        <span class="min-w-0 flex-1 text-[13.5px] max-sm:basis-[calc(100%-1.75rem)] max-sm:text-[12.5px]">
            {#if application.stopped}
                This application is stopped. Visitors see a maintenance page until you start it again.
            {:else}
                Maintenance mode is on. Visitors see a maintenance page, the processes keep running so you can still
                debug.
            {/if}
        </span>
        {#if application.stopped && can.update}
            <button
                type="button"
                class="focus-ring quick-action h-8! px-3! text-[12.5px]! max-sm:ml-7 max-sm:h-11!"
                onclick={power}
            >
                Start it
            </button>
        {/if}
    </div>
{/if}

{#if application.rollback_failed}
    <div
        class="tint-destructive mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 max-sm:mb-3 max-sm:px-3.5"
        data-testid="rollback-failed-banner"
    >
        <OctagonAlert class="size-4.5 shrink-0 text-destructive max-sm:size-4" />
        <span class="min-w-0 flex-1 text-[13.5px] max-sm:text-[12.5px]">
            <span class="font-semibold">{rollbackTitle}</span>
            {` releases/${application.rollback_failed.release} is live again, but ${application.rollback_failed.worker ?? 'its processes'} did not start. ${application.rollback_failed.error}`}
        </span>
    </div>
{:else if application.last_failed && application.latest_deployment?.href && move?.state !== 'failed'}
    <div
        class="tint-destructive mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 max-sm:mb-3 max-sm:items-start max-sm:px-3.5"
        data-testid="failed-banner"
    >
        <OctagonAlert class="size-4.5 shrink-0 text-destructive max-sm:size-4" />
        <span class="min-w-0 flex-1 text-[13.5px] max-sm:basis-[calc(100%-1.75rem)] max-sm:text-[12.5px]">
            <span class="font-semibold">
                {application.last_failed_live
                    ? 'The last deploy went live but did not finish.'
                    : 'The last deploy failed, so nothing changed.'}
            </span>
            {` ${failedDeploy}`}
        </span>
        <Link
            href={application.latest_deployment.href}
            class="focus-ring quick-action h-8! px-3! text-[12.5px]! max-sm:ml-7 max-sm:h-11!"
        >
            Read the log
        </Link>
        {#if setup.href}
            <Link href={setup.href} class="focus-ring quick-action h-8! px-3! text-[12.5px]! max-sm:h-11!">
                Edit setup
            </Link>
        {/if}
    </div>
{/if}

{#each application.expected_databases as banner (banner.key)}
    <ExpectedDatabaseBanner {banner} href={application.databases_href} />
{/each}

{#each failedToggles as toggle (toggle.key)}
    <div
        class="tint-destructive mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 max-sm:mb-3 max-sm:px-3.5"
        data-testid="toggle-failed-banner"
    >
        <OctagonAlert class="size-4.5 shrink-0 text-destructive max-sm:size-4" />
        <span class="min-w-0 flex-1 text-[13.5px] max-sm:text-[12.5px]">
            <span class="font-semibold">{`${toggle.label} did not start.`}</span>
            {` ${toggle.failure}`}
        </span>
        {#if toggle.failure_log}
            <Collapsible.Root class="basis-full pl-7.5 max-sm:pl-7">
                <Collapsible.Trigger
                    class="group focus-ring inline-flex min-h-8 items-center gap-1 rounded-md text-[12.5px] font-medium max-sm:min-h-11"
                    data-testid="toggle-failed-log-trigger"
                >
                    <ChevronRight
                        class="size-3.5 transition-transform duration-150 group-data-[state=open]:rotate-90 motion-reduce:transition-none"
                        aria-hidden="true"
                    />
                    <span class="group-data-[state=open]:hidden">Show the log</span>
                    <span class="hidden group-data-[state=open]:inline">Hide the log</span>
                </Collapsible.Trigger>
                <Collapsible.Content>
                    <pre
                        class="terminal mt-2 max-h-72 overflow-auto text-[11.5px] leading-[1.6] wrap-anywhere whitespace-pre-wrap"
                        data-testid="toggle-failed-log">{toggle.failure_log}</pre>
                </Collapsible.Content>
            </Collapsible.Root>
        {/if}
    </div>
{/each}

{#if cron.error}
    <div
        class="tint-destructive mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 max-sm:mb-3 max-sm:items-start max-sm:px-3.5"
        data-testid="cron-failed-banner"
    >
        <OctagonAlert class="size-4.5 shrink-0 text-destructive max-sm:size-4" />
        <span class="min-w-0 flex-1 text-[13.5px] max-sm:basis-[calc(100%-1.75rem)] max-sm:text-[12.5px]">
            <span class="font-semibold">{`The cron jobs did not reach ${server.name}.`}</span>
            {` ${cron.error}`}
        </span>
        {#if can.update}
            <button
                type="button"
                class="focus-ring quick-action h-8! px-3! text-[12.5px]! max-sm:ml-7 max-sm:h-11!"
                disabled={cronBusy}
                onclick={retryCron}
            >
                Try again
            </button>
        {/if}
    </div>
{/if}

{#if application.oom}
    <div
        class="tint-warning mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 max-sm:mb-3 max-sm:px-3.5"
        data-testid="oom-banner"
    >
        <TriangleAlert class="size-4.5 shrink-0 text-warning max-sm:size-4" />
        <span class="min-w-0 flex-1 text-[13.5px] max-sm:text-[12.5px]">
            <span class="font-semibold">
                {`The ${application.oom.process} process was killed ${application.oom.when} for going over its ${application.oom.limit_mb} MB memory limit.`}
            </span>
            {` it was started again. If it keeps happening, the app needs more memory than the ${application.oom.size} size gives it.`}
        </span>
    </div>
{/if}

{#if application.runtime_eol}
    <div
        class="tint-warning mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 max-sm:mb-3 max-sm:px-3.5"
        data-testid="eol-banner"
    >
        <TriangleAlert class="size-4.5 shrink-0 text-warning max-sm:size-4" />
        <span class="min-w-0 flex-1 text-[13.5px] max-sm:text-[12.5px]">
            <span class="font-semibold">
                {`This app runs ${application.runtime_eol.runtime}, which stopped getting security fixes on ${application.runtime_eol.ended}.`}
            </span>
            {` ${application.runtime_eol.fix}`}
        </span>
    </div>
{/if}

{#if held}
    <div
        class="mb-4 flex flex-wrap items-center gap-3 rounded-xl border border-border bg-card px-4.5 py-3 max-sm:mb-3 max-sm:px-3.5"
        data-testid="runtime-held-banner"
    >
        <CircleArrowUp class="size-4.5 shrink-0 text-muted-foreground max-sm:size-4" />
        <span class="min-w-0 flex-1 text-[13.5px] max-sm:text-[12.5px]">
            <span class="font-semibold">
                {`PHP ${held.newest} is out. composer.lock holds this app on ${held.current}.`}
            </span>
            Run <code class="font-mono text-[12.5px]">{held.command}</code>, commit composer.lock and deploy.
        </span>
    </div>
{/if}

{#if application.github?.problem}
    <div
        class="tint-warning mb-4 flex flex-wrap items-center gap-3 rounded-xl border px-4.5 py-3 max-sm:mb-3 max-sm:items-start max-sm:px-3.5"
        data-testid="github-banner"
    >
        <TriangleAlert class="size-4.5 shrink-0 text-warning max-sm:size-4" />
        <span class="min-w-0 flex-1 text-[13.5px] max-sm:basis-[calc(100%-1.75rem)] max-sm:text-[12.5px]">
            <span class="font-semibold">
                This app clones <span class="font-mono text-[12.5px] max-sm:text-[12px]">
                    {application.github.repository}
                </span>
                through GitHub, and that connection
                {application.github.problem === 'suspended' ? 'is suspended' : 'was removed'}.
            </span>
            Public repositories still deploy. Private ones need GitHub connected again.
        </span>
        <Link
            href={application.github.settings_href}
            class="focus-ring quick-action h-8! px-3! text-[12.5px]! max-sm:ml-7 max-sm:h-11!"
        >
            Open Git settings
        </Link>
    </div>
{/if}

<SectionIndex {sections} />

<div class="@container flex flex-col gap-6 max-sm:gap-3">
    <section id="overview" aria-labelledby="app-overview" class="flex flex-col gap-4 max-sm:gap-3">
        <h2 id="app-overview" class="sr-only">Overview</h2>
        {#snippet releaseActions()}
            <Button href={application.releases_href} variant="ghost" size="sm">All releases</Button>
            {#if application.rollback_href}
                <Button href={application.rollback_href} variant="outline" size="sm">Roll back</Button>
            {/if}
        {/snippet}
        <SectionCard
            title="Current release"
            description={application.release
                ? (application.release.message ?? undefined)
                : (move?.state === 'deploying' || move?.state === 'copying') && move.release
                  ? move.paused
                      ? `releases/${move.release} waits behind the maintenance page on ${move.from} until the new copy is live here.`
                      : `releases/${move.release} stays live on ${move.from} until the new copy is live here.`
                  : 'Nothing is live yet. Deploy to create the first release.'}
            actions={releaseActions}
            testid="release-card"
        >
            {#if application.release}
                {const release = $derived(application.release)}
                <CardFacts testid="release-facts">
                    <CardFact label="Release" mono>{release.id}</CardFact>
                    {#if release.commit}
                        <CardFact label="Commit" mono>
                            {release.commit}{#if release.branch}<span class="font-sans text-muted-foreground">
                                    &nbsp;on&nbsp;
                                </span>{release.branch}{/if}
                        </CardFact>
                    {:else if release.branch}
                        <CardFact label="Branch" mono>{release.branch}</CardFact>
                    {/if}
                    {#if release.author}
                        <CardFact label="Shipped by">{release.author}</CardFact>
                    {/if}
                    {#if release.when}
                        <CardFact label="Went live" title={release.full ?? undefined}>{release.when}</CardFact>
                    {/if}
                </CardFacts>
            {/if}
            {#if recent_deploys.length > 0}
                <div data-testid="recent-deploys">
                    <div class="flex items-center justify-between gap-3 border-t border-border px-5.5 max-sm:px-4">
                        <h4 class="m-0 py-2 text-[12px] font-medium text-muted-foreground">Recent deploys</h4>
                        <Link
                            href={application.deployments_href}
                            class="focus-ring rounded-sm py-2 text-[12.5px] font-medium text-muted-foreground no-underline hover:text-foreground max-sm:py-3.5"
                        >
                            See all
                        </Link>
                    </div>
                    <ul class="m-0 list-none p-0">
                        {#each recent_deploys as deploy (deploy.id)}
                            <li class="border-t border-border">
                                <Link
                                    href={deploy.href}
                                    class="focus-ring-inset grid min-h-10 grid-cols-[0.5rem_minmax(0,1fr)_6.5rem_3.5rem] items-center gap-3 px-5.5 text-[13px] text-foreground no-underline transition-colors duration-(--dur-fast) hover:bg-muted max-sm:min-h-11 max-sm:grid-cols-[0.5rem_minmax(0,1fr)_auto] max-sm:px-4"
                                >
                                    <span
                                        class="size-2 rounded-full {deployDots[deploy.state.tone] ??
                                            deployDots.default}"
                                        aria-hidden="true"
                                    ></span>
                                    <span class="truncate">
                                        {deploy.state.label}{#if deploy.release}<span
                                                class="font-mono text-[12.5px] text-muted-foreground"
                                            >
                                                {` · ${deploy.release}`}
                                            </span>{/if}
                                    </span>
                                    <span
                                        class="text-right text-[12.5px] text-muted-foreground"
                                        title={deploy.full ?? undefined}
                                    >
                                        {deploy.when ?? ''}
                                    </span>
                                    <span class="text-right font-mono text-[12px] text-muted-foreground max-sm:hidden">
                                        {deploy.duration ?? ''}
                                    </span>
                                </Link>
                            </li>
                        {/each}
                    </ul>
                </div>
            {/if}
        </SectionCard>
        <HealthCard uptime={application.uptime} {processes} domain={application.domain} />
    </section>

    <section id="processes" aria-labelledby="processes-title" class="flex flex-col gap-4 max-sm:gap-3">
        <ProcessesCard
            {processes}
            {toggles}
            {busy}
            onflip={flip}
            canUpdate={can.update}
            restartAllHref={can.update && processes.some((row) => row.restart_href !== null)
                ? route('servers.applications.processes.restart-all', [server.id, application.id])
                : null}
            app={application.name}
            server={server.name}
        />

        {#snippet following()}
            {#if !log.loading && !log.error}
                <span class="flex items-center gap-1.5 text-[12px] text-muted-foreground">
                    <span class="status-dot-pulse size-1.75 rounded-full bg-success" aria-hidden="true"></span>Following
                </span>
            {/if}
        {/snippet}
        {#snippet openLogs()}
            <Button href={application.logs_href} variant="outline" size="sm" data-testid="open-logs">Open logs</Button>
        {/snippet}
        <SectionCard
            title="Live log"
            badge={following}
            actions={can.viewLogs ? openLogs : undefined}
            class="max-sm:hidden"
            testid="live-log-card"
        >
            <div class="border-t border-border px-5.5 py-4">
                <div
                    class="terminal h-49 px-3.5 py-2.5 text-[11.5px] leading-[1.7]"
                    data-testid="live-log"
                    role="log"
                    aria-live="polite"
                >
                    {#if log.loading}
                        <div class="opacity-60">reading the access log…</div>
                    {:else if log.error}
                        <div class="opacity-70">{log.error}</div>
                    {:else if log.lines.length === 0}
                        <div class="opacity-60">No requests in the recent access log.</div>
                    {:else}
                        {#each log.lines as line, index (index)}
                            <div class="truncate">{line.time} {line.text}</div>
                        {/each}
                    {/if}
                </div>
            </div>
        </SectionCard>
    </section>

    {#if runtimes.length > 0 || php}
        <section id="runtime" aria-labelledby="runtime-title" class="flex flex-col gap-4 max-sm:gap-3">
            {#if runtimes.length > 0}
                <RuntimeCard
                    {runtimes}
                    app={application.name}
                    server={server.name}
                    choosable={runtime_choices.map((choice) => choice.runtime)}
                    onchange={(runtime) => ((choosing = runtime), (dialog = 'runtime'))}
                />
            {:else}
                <h2 id="runtime-title" class="sr-only">Runtime</h2>
            {/if}
            {#if php}
                <PhpLimitsCard
                    {php}
                    server={server.name}
                    href={route('servers.applications.php-limits.update', {
                        server: server.id,
                        application: application.id
                    })}
                    canUpdate={can.update}
                />
            {/if}
        </section>
    {/if}

    <section id="domains" aria-labelledby="app-domains" class="flex flex-col gap-4 max-sm:gap-3">
        <h2 id="app-domains" class="sr-only">Domains</h2>
        {#snippet domainsDescription()}
            Certificates renew themselves. <span data-testid="domain-reach-summary">{reachSummary}</span>
        {/snippet}
        {#snippet domainActions()}
            {#if domains.length > 0}
                <Button variant="ghost" size="sm" disabled={checkingReach} onclick={checkReach}>
                    {reachChecked.length > 0 ? 'Check again' : 'Check from outside'}
                </Button>
            {/if}
            <Button variant="outline" size="sm" onclick={openDomain}>Add domain</Button>
        {/snippet}
        <SectionCard
            title="Domains"
            description={domains.length > 0 ? domainsDescription : undefined}
            actions={can.update ? domainActions : undefined}
            testid="domains-card"
        >
            {#each domains as domain, index (domain)}
                {const certificate = $derived(application.certificates?.domains[domain])}
                <div
                    class="flex min-h-10 items-center gap-2.5 border-t border-border px-5.5 text-[13px] max-sm:min-h-11 max-sm:px-4"
                    data-testid="domain-row"
                >
                    <span
                        class="min-w-0 flex-1 truncate py-2 font-mono text-[12.5px] max-sm:overflow-visible max-sm:wrap-anywhere max-sm:whitespace-normal"
                        title={domain}
                    >
                        {@render dotted(domain)}
                    </span>
                    {#if certificate}
                        <Badge variant={certificateTones[certificate.state]} title={certificate.title}>
                            {certificate.label}
                        </Badge>
                    {/if}
                    <span class="text-[12px] text-muted-foreground" data-testid="domain-role">
                        {domainRole(domain, index)}
                    </span>
                    {#if application.domain_remove_href}
                        <button
                            type="button"
                            class="focus-ring -mr-2 inline-flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-md border-0 bg-transparent text-muted-foreground hover:bg-muted hover:text-foreground max-sm:size-11 pointer-coarse:size-11"
                            aria-label="Remove {domain}"
                            title="Remove {domain}"
                            onclick={() => askToDrop(domain)}
                            data-testid="domain-remove"
                        >
                            <X class="size-4" aria-hidden="true" />
                        </button>
                    {/if}
                </div>
            {:else}
                <p class="m-0 border-t border-border px-5.5 py-3.5 text-[12.5px] text-muted-foreground max-sm:px-4">
                    No domain yet. Add one, and Coresmith gets its certificate.
                </p>
            {/each}
            {#if application.default_address}
                {const offer = $derived(application.default_address)}
                <div
                    class="flex flex-wrap items-center gap-x-3 gap-y-2 border-t border-border px-5.5 py-3 text-[12.5px] text-muted-foreground max-sm:px-4"
                    data-testid="default-address-offer"
                >
                    {#if offer.state === 'open' && offer.address}
                        <span class="min-w-0 flex-1 basis-56">
                            This app can answer at <span class="font-mono text-[12px] wrap-anywhere text-foreground">
                                {offer.address}
                            </span>.
                        </span>
                        <Button variant="outline" size="sm" disabled={working} onclick={useDefaultAddress}>
                            Add the address
                        </Button>
                    {:else if offer.address}
                        <span class="min-w-0 flex-1 basis-56">
                            <span class="font-mono text-[12px] wrap-anywhere text-foreground">{offer.address}</span>
                            {offer.state === 'taken' ? 'is taken' : "isn't available"}, so this app has no address on
                            <span class="font-mono text-[12px] text-foreground">{offer.domain}</span>. Rename the app to
                            give it one.
                        </span>
                    {:else}
                        <span class="min-w-0 flex-1 basis-56">
                            Give the app a name with a letter or number, and it can answer at that name on
                            <span class="font-mono text-[12px] text-foreground">{offer.domain}</span>.
                        </span>
                    {/if}
                </div>
            {/if}
            {#each application.redirects as redirect (redirect.domain)}
                {const certificate = $derived(application.certificates?.domains[redirect.domain])}
                <div
                    class="flex min-h-10 items-center gap-2.5 border-t border-border px-5.5 text-[13px] max-sm:min-h-11 max-sm:px-4"
                    data-testid="domain-redirect-row"
                >
                    <span
                        class="min-w-0 flex-1 truncate py-2 font-mono text-[12.5px] max-sm:overflow-visible max-sm:wrap-anywhere max-sm:whitespace-normal"
                        title={redirect.domain}
                    >
                        {@render dotted(redirect.domain)}
                    </span>
                    {#if certificate && !waitingForDns(redirect.domain)}
                        <Badge variant={certificateTones[certificate.state]} title={certificate.title}>
                            {certificate.label}
                        </Badge>
                    {/if}
                    <span class="text-[12px] text-muted-foreground" title="Sends visitors to {redirect.to}">
                        redirect<span class="sr-only"> to {redirect.to}</span>
                    </span>
                    {#if application.redirect_href}
                        <button
                            type="button"
                            class="focus-ring -mr-2 inline-flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-md border-0 bg-transparent text-muted-foreground hover:bg-muted hover:text-foreground max-sm:size-11 pointer-coarse:size-11"
                            aria-label="Stop redirecting {redirect.domain}"
                            title="Stop redirecting {redirect.domain}"
                            disabled={working}
                            onclick={() => stopRedirect(redirect)}
                            data-testid="redirect-remove"
                        >
                            <X class="size-4" aria-hidden="true" />
                        </button>
                    {/if}
                </div>
            {/each}
            {#each application.redirect_offers as offer (offer.domain)}
                <div
                    class="flex flex-wrap items-center gap-x-3 gap-y-2 border-t border-border px-5.5 py-3 text-[12.5px] text-muted-foreground max-sm:px-4"
                    data-testid="redirect-offer"
                >
                    <span class="min-w-0 flex-1 basis-56">
                        <span class="font-mono text-[12px] wrap-anywhere text-foreground">{offer.domain}</span> can
                        redirect to
                        <span class="font-mono text-[12px] wrap-anywhere text-foreground">{offer.to}</span>.
                    </span>
                    <Button variant="outline" size="sm" disabled={working} onclick={() => startRedirect(offer)}>
                        Add the redirect
                    </Button>
                </div>
            {/each}
            {#if advice.length > 0}
                <div class="border-t border-border px-5.5 py-4 max-sm:hidden" data-testid="domain-reach">
                    <h4 class="m-0 mb-2 text-[13.5px] font-semibold">Reaching your domains</h4>
                    <div class="flex flex-col gap-4">
                        {#each advice as reading (reading.domain)}
                            <div
                                class="grid min-w-0 gap-x-8 gap-y-2 @5xl:grid-cols-[minmax(0,1fr)_minmax(0,26rem)]"
                                data-testid="domain-advice"
                            >
                                <div class="flex min-w-0 flex-col gap-1.5">
                                    {#each reading.problems as line (line)}
                                        <p class="m-0 max-w-[75ch] text-[12.5px] text-warning-strong">{line}</p>
                                    {/each}
                                    {#each reading.notes as line (line)}
                                        <p class="m-0 max-w-[75ch] text-[12.5px] text-muted-foreground">{line}</p>
                                    {/each}
                                </div>
                                {#if reading.records.length > 0}
                                    <DnsRecords records={reading.records} testid="domain-records" />
                                {/if}
                            </div>
                        {/each}
                    </div>
                </div>
            {/if}
        </SectionCard>

        <SectionCard
            title="Other ways in"
            description="A holding page while you work, and addresses that skip the domain."
            testid="visitors-card"
        >
            {#if maintenanceToggle}
                {const toggle = $derived(maintenanceToggle)}
                <ToggleRow
                    label={toggle.label}
                    description={toggle.description}
                    checked={toggle.on}
                    busy={busy[toggle.key]}
                    busyDescription={toggle.on ? toggle.busy_off : toggle.busy_on}
                    disabled={!can.update || toggle.disabled}
                    onchange={(on) => flip(toggle, on)}
                    class={bandX}
                    testid="toggle-{toggle.key}"
                />
            {/if}
            <ToggleRow
                label="Reachable on your tailnet"
                description={addresses.problem ??
                    (addresses.tailnet_url
                        ? `At ${addresses.tailnet_url}, once ${server.name}'s firewall lets your tailnet in.`
                        : `Serves the app at ${server.name}'s Tailscale address, without a domain.`)}
                checked={addresses.tailnet}
                busy={addressBusy === 'tailnet'}
                disabled={!can.update}
                onchange={(on) => setAddress('tailnet', on)}
                class={bandX}
                testid="toggle-tailnet"
            />
            <ToggleRow
                label="Preview without a domain"
                description={addresses.preview_url
                    ? `Plain HTTP at ${addresses.preview_url}. Anyone who has the address can open it. Add a domain for HTTPS.`
                    : "Plain HTTP on the server's own address. Anyone who has the address can open it. Add a domain for HTTPS."}
                checked={addresses.preview}
                busy={addressBusy === 'preview'}
                disabled={!can.update}
                onchange={(on) => setAddress('preview', on)}
                class={bandX}
                testid="toggle-preview"
            />
        </SectionCard>
    </section>

    <section id="deploys" aria-labelledby="app-deploys" class="flex flex-col gap-4 max-sm:gap-3">
        <h2 id="app-deploys" class="sr-only">Deploys</h2>
        {#snippet editSetup()}
            <Button href={setup.href ?? undefined} variant="outline" size="sm">Edit setup</Button>
        {/snippet}
        <SectionCard
            title="Setup"
            description="What Coresmith deploys and how. Changes apply on the next deploy."
            actions={setup.href ? editSetup : undefined}
            testid="setup-card"
        >
            <CardFacts>
                {#each setup.rows as row (row.label)}
                    <CardFact label={row.label} mono={row.label !== 'Size'} wide={row.label === 'Repository'}>
                        {row.value === '' ? 'Not set' : row.value}
                    </CardFact>
                {/each}
            </CardFacts>
            {#if sourceAccess}
                <div
                    class="flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-border px-5.5 py-3 max-sm:px-4"
                    data-testid="source-access"
                >
                    <div class="min-w-0 flex-1 basis-72">
                        <p class="m-0 text-[14px] font-medium max-sm:text-[13.5px]">Repository access</p>
                        <p class="m-0 mt-0.5 text-[12.5px] text-muted-foreground">{sourceAccess}</p>
                        {#if application.repository_link?.state === 'failed' && application.repository_link.message}
                            <p class="m-0 mt-1 text-[12.5px] text-destructive-strong" role="alert">
                                {application.repository_link.message}
                            </p>
                        {/if}
                        {#if application.deploy_key?.short}
                            <p
                                class="m-0 mt-1 font-mono text-[12px] break-all text-muted-foreground"
                                title={application.deploy_key.fingerprint ?? undefined}
                            >
                                {application.deploy_key.short}
                            </p>
                        {/if}
                    </div>
                    {#if application.repository_link?.retry_href || application.deploy_key}
                        <div class="flex flex-wrap gap-2 max-sm:w-full max-sm:flex-col">
                            {#if application.repository_link?.retry_href}
                                <Button
                                    variant="outline"
                                    size="sm"
                                    class="max-sm:min-h-11 max-sm:w-full"
                                    disabled={linking}
                                    onclick={linkAgain}
                                >
                                    {linking ? 'Trying again…' : 'Try again'}
                                </Button>
                            {/if}
                            {#if application.deploy_key}
                                <Button
                                    variant="outline"
                                    size="sm"
                                    class="max-sm:min-h-11 max-sm:w-full"
                                    onclick={copyKey}
                                >
                                    {copied ? 'Copied' : 'Copy public key'}
                                </Button>
                            {/if}
                        </div>
                    {/if}
                </div>
            {/if}
            {#if setup.reuses_packages}
                <div
                    class="flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-border px-5.5 py-3 max-sm:px-4"
                    data-testid="setup-packages"
                >
                    <div class="min-w-0 flex-1 basis-72">
                        <p class="m-0 text-[14px] font-medium max-sm:text-[13.5px]">Packages</p>
                        <p class="m-0 mt-0.5 text-[12.5px] text-muted-foreground">
                            Each deploy starts from the live release's installed packages where it safely can. Deploy
                            from scratch installs every package again.
                        </p>
                    </div>
                    {#if can.deploy}
                        <Button
                            variant="outline"
                            size="sm"
                            class="max-sm:min-h-11 max-sm:w-full"
                            disabled={working || application.repository_check !== null}
                            onclick={() => deploy(true)}
                        >
                            Deploy from scratch
                        </Button>
                    {/if}
                </div>
            {/if}
            {#if autoDeployToggle}
                {const toggle = $derived(autoDeployToggle)}
                <ToggleRow
                    label={toggle.label}
                    description={toggle.description}
                    checked={toggle.on}
                    busy={busy[toggle.key]}
                    busyDescription={toggle.on ? toggle.busy_off : toggle.busy_on}
                    disabled={!can.update || toggle.disabled}
                    onchange={(on) => flip(toggle, on)}
                    class={bandX}
                    testid="toggle-{toggle.key}"
                />
            {/if}
        </SectionCard>

        <DeployScriptCard script={deploy_script} name={application.name} />
    </section>

    <section id="environment" aria-labelledby="app-environment" class="max-sm:hidden">
        {#snippet editVariables()}
            <Button variant="outline" size="sm" onclick={openEnv}>Edit variables</Button>
        {/snippet}
        {#snippet connected()}
            {#if application.sqlite}
                <p class="m-0" data-testid="sqlite-backups">
                    {application.sqlite.failing
                        ? "Its SQLite files aren't being backed up."
                        : application.sqlite.last
                          ? `Its SQLite files were last backed up ${application.sqlite.last}.`
                          : 'Coresmith backs up its SQLite files, and the first backup is on its way.'}
                    <Link
                        href={application.sqlite.href}
                        class="focus-ring rounded-sm text-primary-strong underline-offset-4 hover:underline"
                    >
                        {application.sqlite.failing ? 'See what went wrong' : 'See the backups'}
                    </Link>
                </p>
            {/if}
            {#if application.databases.length > 0}
                <p class="m-0" data-testid="connected-databases">
                    Connected to {#each application.databases as database, index (database.href)}{index === 0
                            ? ''
                            : index === application.databases.length - 1
                              ? ' and '
                              : ', '}<Link
                            href={database.href}
                            class="focus-ring rounded-sm font-mono text-primary-strong underline-offset-4 hover:underline"
                        >
                            {database.name}
                        </Link>{database.server ? ` on ${database.server}` : ''}{database.status === 'creating'
                            ? ' (being created)'
                            : database.status === 'failed'
                              ? ' (not created)'
                              : database.status === 'down'
                                ? ' (not running)'
                                : database.status === 'away'
                                  ? ' (unreachable)'
                                  : ''}{/each}. When {application.databases.length === 1 ? 'its' : 'a'} password or port changes,
                    Coresmith updates it here and restarts {application.name}.
                </p>
            {/if}
        {/snippet}
        <SectionCard
            title="Environment"
            titleId="app-environment"
            level={2}
            description="Kept out of the app's reach and handed to it at start. The app can't read its own env file."
            actions={can.manageEnvironment ? editVariables : undefined}
            footer={application.databases.length > 0 || application.sqlite ? connected : undefined}
            testid="environment-card"
        >
            <div class="flex flex-col gap-3.5 border-t border-border px-5.5 py-4">
                <OlderSettings
                    apps={[{ name: application.name, settings: application.settings }]}
                    href={application.settings_href}
                    reload={['application', 'processes']}
                    what="values"
                />
                {#if application.environment.length > 0}
                    <div class="font-mono text-[12.5px] leading-[1.8] text-muted-foreground" data-testid="env-preview">
                        {#each application.environment as line (line.key)}
                            <div class="truncate">
                                {line.key}={line.value}{#if line.empty}<span class="text-warning-strong">
                                        &nbsp;· not set
                                    </span>{:else if line.secret}<span>&nbsp;· redacted in logs</span>{/if}
                            </div>
                        {/each}
                    </div>
                {:else}
                    <p class="m-0 text-[12.5px] text-muted-foreground">No variables yet.</p>
                {/if}
            </div>
        </SectionCard>
    </section>

    {#if application.object_storage}
        <section id="storage" aria-labelledby="app-storage" class="max-sm:hidden">
            <ObjectStorageCard storage={application.object_storage} name={application.name} />
        </section>
    {/if}

    <section id="schedule" aria-labelledby="app-schedule" class="max-sm:hidden">
        <h2 id="app-schedule" class="sr-only">Schedule</h2>
        <CronJobsCard
            {cron}
            server={server.name}
            canUpdate={can.update}
            canViewLogs={can.viewLogs}
            busy={cronBusy}
            send={sendCron}
        />
    </section>

    {#if can.update || can.delete || can.move}
        <section id="danger" aria-labelledby="app-danger">
            {#snippet dangerActions()}
                {#if can.update && !application.stopped}
                    <Button variant="outline" size="sm" onclick={power}>Stop the app</Button>
                {/if}
                {#if canMove}
                    <Button variant="outline" size="sm" onclick={() => (moving = true)}>Move to another server</Button>
                {/if}
                {#if can.delete}
                    <Button
                        variant="outline"
                        size="sm"
                        class="text-destructive-strong"
                        onclick={() => (dialog = 'remove')}
                    >
                        Remove this app
                    </Button>
                {/if}
            {/snippet}
            <SectionCard
                title="Danger zone"
                titleId="app-danger"
                level={2}
                danger
                description="Stopping puts up the maintenance page and pauses cron jobs until you start it again. Moving deploys the app on another server, then sends visitors there once it's live. Removing stops the app and detaches it from this server. Its releases stay on disk for 7 days."
                actions={dangerActions}
            />
        </section>
    {/if}

    {#if move_href}
        <MoveDialog bind:open={moving} name={application.name} from={server.name} href={move_href} />
    {/if}
</div>

<Dialog.Root open={dialog === 'env'} onOpenChange={(open) => !open && (dialog = null)}>
    <Dialog.Content>
        <form onsubmit={saveEnv}>
            <Dialog.Header>
                <Dialog.Title>Edit environment</Dialog.Title>
                <Dialog.Description>
                    Values are handed to the app when it starts, and the app never reads the file itself. {application.restarts
                        ? `If ${application.name} doesn't start with the new ones, it goes back to the older ones.`
                        : application.starts_later
                          ? `${application.name} uses them when it starts.`
                          : 'They apply at the next deploy.'}
                </Dialog.Description>
            </Dialog.Header>
            <div class="mt-4">
                <Textarea
                    bind:value={envText}
                    oninput={() => (envError = null)}
                    rows={8}
                    class="font-mono text-[12.5px] leading-[1.7]"
                    aria-label="Environment variables"
                    aria-invalid={envError ? true : undefined}
                    spellcheck="false"
                />
                <FieldError message={envError} />
            </div>
            <Dialog.Footer>
                <Button variant="ghost" type="button" onclick={() => (dialog = null)}>Cancel</Button>
                {#if application.restarts}
                    <Button type="submit" value="save" variant="outline" disabled={working}>Save</Button>
                    <Button type="submit" disabled={working}>Save and restart</Button>
                {:else}
                    <Button type="submit" disabled={working}>Save</Button>
                {/if}
            </Dialog.Footer>
        </form>
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root open={dialog === 'drop-domain'} onOpenChange={(open) => !open && (dialog = null)}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Remove {droppingDomain}?</Dialog.Title>
            <Dialog.Description>
                {#if domains.length === 1}
                    {application.name} has no other domain, so it stops answering on the web until you add one.
                {:else if droppingDomain === application.default_domain}
                    {application.name} stops answering at {droppingDomain}. You can add the address back from this card.
                {:else}
                    Visitors to {droppingDomain} get an error once it's gone. Its DNS records stay where you made them.
                {/if}
            </Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" onclick={() => (dialog = null)}>Keep it</Button>
            <Button variant="destructive" disabled={working} onclick={dropDomain}>Remove</Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root open={dialog === 'domain'} onOpenChange={(open) => !open && (dialog = null)}>
    <Dialog.Content>
        {#if domainMode === 'address' && application.address_pick}
            {const pick = $derived(application.address_pick)}
            <form onsubmit={pickAddress} novalidate data-testid="address-pick">
                <Dialog.Header>
                    <Dialog.Title>Add a domain</Dialog.Title>
                    <Dialog.Description>
                        Type the name you want before <span class="font-mono text-[12.5px]">.{pick.domain}</span>.
                        {#if application.default_domain}
                            It replaces <span class="font-mono text-[12.5px]">
                                {@render dotted(application.default_domain)}
                            </span>, which stops working.
                        {:else}
                            Coresmith points it at this app and handles the certificate.
                        {/if}
                    </Dialog.Description>
                </Dialog.Header>
                <div class="mt-4">
                    <Label for="address-label" class="mb-1.5">Address</Label>
                    <div class="focus-ring-within flex min-w-0 items-stretch rounded-md">
                        <Input
                            id="address-label"
                            bind:value={labelInput}
                            oninput={() => (labelError = null)}
                            placeholder={pick.suggested || 'my-app'}
                            maxlength={63}
                            autocomplete="off"
                            autocapitalize="off"
                            spellcheck={false}
                            class="min-w-0 flex-1 rounded-r-none font-mono text-[13px] focus-visible:border-input focus-visible:shadow-none"
                            aria-invalid={labelError ? true : undefined}
                            aria-describedby="address-suffix address-hint"
                        />
                        <span
                            id="address-suffix"
                            class="flex shrink-0 items-center rounded-r-md border border-l-0 border-input bg-muted px-3 font-mono text-[13px] text-muted-foreground"
                        >
                            .{pick.domain}
                        </span>
                    </div>
                    <FieldError message={labelError} />
                    <p
                        id="address-hint"
                        class={['m-0 mt-1.5 text-[12.5px] text-muted-foreground', labelError !== null && 'sr-only']}
                    >
                        Letters, numbers and dashes.
                    </p>
                </div>
                <button
                    type="button"
                    class="focus-ring mt-4 inline-flex min-h-11 items-center rounded-sm text-[13px] font-medium text-primary-strong sm:min-h-0"
                    onclick={() => (domainMode = 'own')}
                >
                    Use your own domain instead
                </button>
                <Dialog.Footer>
                    <Button variant="ghost" type="button" onclick={() => (dialog = null)}>Cancel</Button>
                    <Button type="submit" disabled={working}>Save address</Button>
                </Dialog.Footer>
            </form>
        {:else}
            <form onsubmit={addDomain} novalidate>
                <Dialog.Header>
                    <Dialog.Title>Add a domain</Dialog.Title>
                    <Dialog.Description>
                        {#if application.dns_targets.length > 0}
                            Point the domain at this server with {addRecords.length === 1
                                ? 'this record'
                                : 'these records'}, then add it here. The certificate is handled for you.
                        {:else}
                            Point the domain at the server first: an A record for its IPv4 address, or an AAAA record
                            for IPv6. Once the app is live, Coresmith checks the domain from outside and shows the
                            record it needs. The certificate is handled for you.
                        {/if}
                    </Dialog.Description>
                </Dialog.Header>
                <div class="mt-4">
                    <Input
                        bind:value={domainInput}
                        oninput={() => (domainError = null)}
                        placeholder="app.example.com"
                        aria-label="Domain"
                        aria-invalid={domainError ? true : undefined}
                        autocomplete="off"
                    />
                    <FieldError message={domainError} />
                    {#if twin}
                        <div class="mt-3 flex items-center gap-2.5 max-sm:min-h-11" data-testid="redirect-twin">
                            <Checkbox id="add-domain-redirect" bind:checked={redirectTwin} />
                            <Label for="add-domain-redirect" class="block min-w-0 font-normal">
                                Redirect <span class="font-mono text-[12.5px] wrap-anywhere">{twin}</span> to
                                <span class="font-mono text-[12.5px] wrap-anywhere">
                                    {domainInput.trim().toLowerCase()}
                                </span>
                            </Label>
                        </div>
                    {/if}
                </div>
                {#if application.dns_targets.length > 0}
                    <div class="mt-3">
                        <DnsRecords records={addRecords} testid="domain-targets" />
                    </div>
                {/if}
                {#if application.address_pick}
                    <button
                        type="button"
                        class="focus-ring mt-4 inline-flex min-h-11 items-center rounded-sm text-[13px] font-medium text-primary-strong sm:min-h-0"
                        onclick={() => (domainMode = 'address')}
                    >
                        Use an address on {application.address_pick.domain} instead
                    </button>
                {/if}
                <Dialog.Footer>
                    <Button variant="ghost" type="button" onclick={() => (dialog = null)}>Cancel</Button>
                    <Button type="submit" disabled={working}>Add domain</Button>
                </Dialog.Footer>
            </form>
        {/if}
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root open={dialog === 'rename'} onOpenChange={(open) => !open && (dialog = null)}>
    <Dialog.Content>
        <form onsubmit={saveName}>
            <Dialog.Header>
                <Dialog.Title>Rename app</Dialog.Title>
                <Dialog.Description>
                    {#if !application.address_domain}
                        The name is only for Coresmith. Nothing on the server changes.
                    {:else if !renameAddress}
                        Use a letter or number, since the name becomes the app's address.
                    {:else if application.address_picked && application.default_domain}
                        Its address stays <span class="font-mono text-[12.5px]">
                            {@render dotted(application.default_domain)}
                        </span>.
                    {:else if renameAddress === application.default_domain}
                        Its address stays <span class="font-mono text-[12.5px]">{@render dotted(renameAddress)}</span>.
                    {:else if application.default_domain}
                        Its address moves to <span class="font-mono text-[12.5px]">
                            {@render dotted(renameAddress)}
                        </span>, and
                        <span class="font-mono text-[12.5px]">{@render dotted(application.default_domain)}</span> stops working.
                    {:else}
                        With this name it answers at <span class="font-mono text-[12.5px]">
                            {@render dotted(renameAddress)}
                        </span>, if no other app has that address.
                    {/if}
                </Dialog.Description>
            </Dialog.Header>
            <div class="mt-4">
                <Label for="app-name" class="mb-1.5">App name</Label>
                <Input
                    id="app-name"
                    bind:value={nameInput}
                    oninput={() => (nameError = null)}
                    required
                    maxlength={255}
                    autocomplete="off"
                    aria-invalid={nameError ? true : undefined}
                />
                <FieldError message={nameError} />
            </div>
            <Dialog.Footer>
                <Button variant="ghost" type="button" onclick={() => (dialog = null)}>Cancel</Button>
                <Button type="submit" disabled={working}>Save</Button>
            </Dialog.Footer>
        </form>
    </Dialog.Content>
</Dialog.Root>

{#if runtimeChoice}
    <Dialog.Root open={dialog === 'runtime'} onOpenChange={(open) => !open && (dialog = null)}>
        <Dialog.Content>
            <Form
                method="put"
                action={runtimeChoice.href}
                options={{ preserveScroll: true }}
                onSuccess={() => (dialog = null)}
            >
                {#snippet children({ processing, errors })}
                    <Dialog.Header>
                        <Dialog.Title>{`Change the ${runtimeChoice.label} version`}</Dialog.Title>
                        <Dialog.Description>Coresmith uses it from the next deploy.</Dialog.Description>
                    </Dialog.Header>
                    <div class="mt-4">
                        <input type="hidden" name="runtime" value={runtimeChoice.runtime} />
                        {#key runtimeChoice.runtime}
                            <RuntimeVersionPicker
                                runtime={runtimeChoice}
                                value={runtimeChoice.pin}
                                error={errors.runtime_version}
                            />
                        {/key}
                    </div>
                    <Dialog.Footer>
                        <Button variant="ghost" type="button" onclick={() => (dialog = null)}>Cancel</Button>
                        <Button type="submit" disabled={processing}>Save</Button>
                    </Dialog.Footer>
                {/snippet}
            </Form>
        </Dialog.Content>
    </Dialog.Root>
{/if}

<Dialog.Root open={dialog === 'remove'} onOpenChange={(open) => !open && (dialog = null)}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Remove {application.name}?</Dialog.Title>
            <Dialog.Description>
                The app is stopped and detached from {server.name}. Its releases stay on disk for 7 days in case you
                change your mind.
            </Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" onclick={() => (dialog = null)}>Keep it</Button>
            <Button variant="destructive" disabled={working} onclick={remove}>Remove the app</Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
