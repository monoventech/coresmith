<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import CronJobDialog from '@/components/applications/CronJobDialog.svelte'
    import SectionCard from '@/components/SectionCard.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import type { CronCard, CronJob, CronSend } from '@/lib/cron'
    import { cn } from '@/lib/utils'
    import { REFRESH_HEADERS } from '@/lib/visits'
    import { router } from '@inertiajs/svelte'
    import { TriangleAlert, X } from '@lucide/svelte'
    import { untrack } from 'svelte'

    let {
        cron,
        server,
        canUpdate,
        canViewLogs,
        busy,
        send,
        class: className = undefined
    }: {
        cron: CronCard
        server: string
        canUpdate: boolean
        canViewLogs: boolean
        busy: boolean
        send: CronSend
        class?: string
    } = $props()

    const dots = {
        succeeded: 'bg-success',
        failed: 'bg-destructive',
        missed: 'bg-warning',
        running: 'bg-primary',
        none: 'bg-muted-foreground/40'
    } as const

    const own = $derived(cron.jobs.filter((job) => !job.declared).length)
    let editing = $state<CronJob | null>(null)
    let editor = $state(false)
    let removing = $state<CronJob | null>(null)
    let open = $state(false)
    let output = $state<{ lines: string[]; error: string | null; loading: boolean }>({
        lines: [],
        error: null,
        loading: true
    })
    let panel = $state<HTMLDivElement | null>(null)
    let shown = ''

    $effect(() => {
        if (!open) {
            return
        }

        const href = untrack(() => cron.log_href)
        let closed = false

        async function read() {
            try {
                const response = await fetch(href, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...REFRESH_HEADERS }
                })
                const body = (await response.json()) as { lines?: string[]; error?: string | null; pending?: boolean }

                if (!closed) {
                    output = {
                        lines: body.lines ?? [],
                        error: body.error ?? (response.ok ? null : unreadable()),
                        loading: Boolean(body.pending)
                    }
                }
            } catch {
                if (!closed) {
                    output = { lines: [], error: unreadable(), loading: false }
                }
            }
        }

        output = { lines: [], error: null, loading: true }
        shown = ''
        void read()

        const timer = setInterval(() => {
            if (document.visibilityState === 'visible') {
                void read()
            }
        }, 10_000)

        return () => {
            closed = true
            clearInterval(timer)
        }
    })

    $effect(() => {
        const text = output.lines.join('\n')

        if (panel && text !== shown) {
            shown = text
            panel.scrollTop = panel.scrollHeight
        }
    })

    function unreadable() {
        return `Couldn't read the scheduler log on ${server}.`
    }

    function add() {
        editing = null
        editor = true
    }

    function edit(job: CronJob) {
        editing = { ...job }
        editor = true
    }

    function remove() {
        const target = removing

        if (!target) {
            return
        }

        send((finish) =>
            router.delete(target.href, { preserveScroll: true, onSuccess: () => (removing = null), onFinish: finish })
        )
    }
</script>

{#snippet description()}
    <p class="m-0">
        {`Each job runs in the current release with the app's permissions and environment. Saving changes what runs on ${server} straight away, without a deploy.`}
    </p>
    {#if cron.note}
        <p class="m-0 mt-1.5" data-testid="cron-note">
            {cron.note === 'paused'
                ? 'Paused while the app is stopped. The jobs run again when you start it.'
                : 'Nothing is live yet, so these jobs start with the first deploy.'}
        </p>
    {/if}
    {#if cron.state}
        <p class="m-0 mt-1.5 flex items-center gap-2" role="status" data-testid="cron-status">
            {#if cron.state === 'applying'}
                <span class="status-dot-working size-2 shrink-0 rounded-full bg-primary" aria-hidden="true"></span>
                <span>{`Writing the cron file on ${server}…`}</span>
            {:else}
                <TriangleAlert class="size-3.5 shrink-0 text-warning" aria-hidden="true" />
                <span>
                    {`Still waiting to reach ${server}. Coresmith's queue may be stopped, and the next deploy writes the cron file too.`}
                </span>
            {/if}
        </p>
    {/if}
{/snippet}

{#snippet cronActions()}
    {#if canViewLogs && cron.live}
        <Button
            variant="ghost"
            size="sm"
            aria-expanded={open}
            aria-controls={open ? 'scheduler-log' : undefined}
            onclick={() => (open = !open)}
        >
            {open ? 'Hide output' : 'Show output'}
        </Button>
    {/if}
    {#if canUpdate}
        <Button variant="outline" size="sm" disabled={own >= cron.limit} onclick={add}>Add cron job</Button>
    {/if}
{/snippet}

{#snippet notes()}
    {#if canUpdate && own >= cron.limit}
        <p class="m-0">{`${own} of ${cron.limit} jobs. Remove one to add another.`}</p>
    {/if}
    <p class="m-0">
        Times are {cron.zone}, the server's clock. Every job writes to
        <span class="font-mono">shared/logs/scheduler.log</span>.
    </p>
{/snippet}

<SectionCard
    title="Cron jobs"
    {description}
    actions={canUpdate || (canViewLogs && cron.live) ? cronActions : undefined}
    footer={notes}
    class={cn('max-sm:hidden', className)}
    testid="cron-jobs"
>
    {#each cron.jobs as job, index (`${index}:${job.id}`)}
        <div class="flex min-h-14 items-center gap-3 border-t border-border px-5.5 py-2" data-testid="cron-job">
            {#if job.run}
                <span class={cn('size-2 shrink-0 rounded-full', dots[job.run.state])} aria-hidden="true"></span>
            {/if}
            <div class="min-w-0 flex-1">
                <div
                    class={job.title_is_command
                        ? 'truncate font-mono text-[13px] font-medium'
                        : 'truncate text-[14px] font-medium'}
                >
                    {job.title}
                </div>
                <div class="mt-0.5 truncate text-[12.5px] text-muted-foreground">
                    {job.sentence ?? 'Custom schedule'}{#if !job.every}
                        · <span class="font-mono text-[12px]">{job.schedule}</span>{/if}
                    {#if job.declared}· <span class="font-mono text-[12px]">POST {job.path}</span>
                    {:else if !job.title_is_command}· <span class="font-mono text-[12px]">
                            {job.command_summary}
                        </span>{/if}
                </div>
                {#if job.run}
                    <div
                        class={cn(
                            'mt-0.5 text-[12.5px]',
                            job.run.state === 'failed' || job.run.state === 'missed'
                                ? 'text-foreground'
                                : 'text-muted-foreground'
                        )}
                        data-testid="cron-run"
                    >
                        {job.run.text}
                    </div>
                {/if}
            </div>
            {#if job.run?.state === 'failed' && canViewLogs && cron.live}
                <Button variant="outline" size="sm" onclick={() => (open = true)}>Read the log</Button>
            {/if}
            {#if job.declared}
                <span class="shrink-0 text-[12.5px] text-muted-foreground">From the service's code</span>
            {:else if canUpdate}
                <Button variant="ghost" size="sm" aria-label={`Edit ${job.title}`} onclick={() => edit(job)}>
                    Edit
                </Button>
                <button
                    type="button"
                    class="focus-ring inline-flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-md bg-transparent text-muted-foreground transition-colors duration-(--dur-fast) hover:bg-muted"
                    aria-label={`Remove ${job.title}`}
                    title={`Remove ${job.title}`}
                    onclick={() => (removing = { ...job })}
                >
                    <X class="size-4" />
                </button>
            {/if}
        </div>
    {:else}
        <p class="m-0 border-t border-border px-5.5 py-3.5 text-[12.5px] text-muted-foreground">
            No cron jobs yet. Add one to run a command on a schedule.
        </p>
    {/each}

    {#if open}
        <div class="border-t border-border px-5.5 py-4">
            <!-- svelte-ignore a11y_no_noninteractive_tabindex -->
            <div
                bind:this={panel}
                id="scheduler-log"
                class="terminal focus-ring h-40 overflow-y-auto px-3.5 py-2.5 text-[11.5px] leading-[1.7]"
                tabindex="0"
                role="log"
                aria-live="polite"
                aria-label="Scheduler log"
                data-testid="scheduler-log"
            >
                {#if output.error}
                    <div class="opacity-70">{output.error}</div>
                {:else if output.loading}
                    <div class="opacity-60">reading the scheduler log…</div>
                {:else if output.lines.length === 0}
                    <div class="opacity-60">
                        Nothing in the scheduler log yet. Output appears here after a job runs.
                    </div>
                {:else}
                    {#each output.lines as line, index (index)}
                        <div class="break-all whitespace-pre-wrap">{line}</div>
                    {/each}
                {/if}
            </div>
            <p class="mt-1.5 text-[12px] text-muted-foreground">
                The last 50 lines from every job, newest at the bottom.
            </p>
        </div>
    {/if}
</SectionCard>

{#if canUpdate}
    <CronJobDialog
        bind:open={editor}
        job={editing}
        storeHref={cron.store_href}
        example={cron.example}
        zone={cron.zone}
        aiHref={cron.ai_href}
        aiOff={cron.ai_off}
        aiUpgrade={cron.ai_upgrade}
        {busy}
        {send}
    />

    <Dialog.Root open={removing !== null} onOpenChange={(next) => !next && (removing = null)}>
        <Dialog.Content>
            <Dialog.Header>
                <Dialog.Title>Remove this cron job?</Dialog.Title>
                <Dialog.Description>
                    {removing?.scheduler
                        ? `Laravel's scheduled tasks stop running on ${server}, and the Scheduler toggle turns off.`
                        : `${removing?.title} stops running on ${server} as soon as the change reaches it.`}
                </Dialog.Description>
            </Dialog.Header>
            <Dialog.Footer>
                <Button variant="ghost" onclick={() => (removing = null)}>Keep it</Button>
                <Button variant="destructive" disabled={busy} onclick={remove}>Remove the job</Button>
            </Dialog.Footer>
        </Dialog.Content>
    </Dialog.Root>
{/if}
