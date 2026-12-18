<script lang="ts">
    import AiUpgradeLink from '@/components/ai/AiUpgradeLink.svelte'
    import AppHead from '@/components/AppHead.svelte'
    import AiModelsCard from '@/components/settings/AiModelsCard.svelte'
    import AiProvidersCard from '@/components/settings/AiProvidersCard.svelte'
    import AiUsageCard from '@/components/settings/AiUsageCard.svelte'
    import ToggleRow from '@/components/ToggleRow.svelte'
    import type { AiSettings } from '@/lib/ai'
    import { router } from '@inertiajs/svelte'

    let { ai }: { ai: AiSettings } = $props()

    let busy = $state(false)

    const ready = $derived(ai.main !== null)
    const description = $derived(
        !ready
            ? 'Connect a provider and pick a main model to turn it on.'
            : ai.enabled
              ? 'Explains failed deploys, app errors and slow queries, suggests setup values, and writes cron schedules and SQL, with the model you pick below.'
              : 'Off. Nobody on the team sees AI help.'
    )

    function change(on: boolean) {
        busy = true
        router.put(
            route('settings.ai.update'),
            { enabled: on },
            { preserveScroll: true, onFinish: () => (busy = false) }
        )
    }
</script>

<AppHead title="AI" />

<div class="flex flex-col gap-6 max-sm:gap-4">
    {#if !ai.can_manage}
        <p role="note" class="m-0 rounded-lg bg-muted px-4 py-3 text-[13px]" data-testid="ai-read-only">
            Only owners can change AI help.
        </p>
    {/if}

    {#if ai.source}
        <div class="rounded-xl border border-border bg-card px-5.5 py-1.5 max-sm:px-4" data-testid="ai-source-card">
            <ToggleRow
                label="Use your own provider"
                description={ai.source.description}
                checked={ai.enabled}
                {busy}
                disabled={!ai.can_manage || (!ai.enabled && (ai.source.locked || !ready))}
                onchange={change}
                bordered="none"
                testid="ai-own"
            />
            {#if ai.source.upgrade}
                <p class="mt-0 mb-3.5 text-[13px]" data-testid="ai-source-upgrade">
                    <AiUpgradeLink upgrade={ai.source.upgrade} />
                </p>
            {/if}
        </div>
    {:else}
        <div class="rounded-xl border border-border bg-card px-5.5 py-1.5 max-sm:px-4" data-testid="ai-help-card">
            <ToggleRow
                label="AI help"
                {description}
                checked={ai.enabled}
                {busy}
                disabled={!ai.can_manage || (!ready && !ai.enabled)}
                onchange={change}
                bordered="none"
                testid="ai-enabled"
            />
        </div>
    {/if}

    {#if !(ai.source?.locked && ai.providers.length === 0)}
        <AiProvidersCard {ai} />
    {/if}

    {#if ai.providers.length > 0}
        <AiModelsCard {ai} />
    {/if}

    {#if ai.providers.length > 0 || ai.usage.length > 0}
        <AiUsageCard usage={ai.usage} providers={ai.providers} />
    {/if}

    <section class="border-t border-border pt-4" aria-labelledby="ai-sends-heading">
        <h2 id="ai-sends-heading" class="type-h3 m-0">What Coresmith sends</h2>
        <p class="mt-1 mb-0 max-w-[70ch] text-[13px] text-muted-foreground">
            The part of a log or the setup files a question is about, with secrets taken out. Variable values, passwords
            and keys never leave Coresmith.
        </p>
    </section>
</div>
