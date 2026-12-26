<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import FieldError from '@/components/FieldError.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import * as RadioGroup from '@/components/ui/radio-group'
    import * as ToggleGroup from '@/components/ui/toggle-group'
    import type { BillingPeriod, PeriodSwitch, PlanOption, SelfHosting } from '@/lib/billing'
    import { cn } from '@/lib/utils'
    import { Link, router } from '@inertiajs/svelte'
    import { untrack } from 'svelte'

    const SELF_HOSTED = 'self-hosted'

    const periodChip =
        'h-8 rounded-md border border-border px-3 text-[12.5px] font-medium text-muted-foreground max-sm:h-11 data-[state=on]:border-primary data-[state=on]:bg-primary/8 data-[state=on]:text-foreground'

    let {
        open = $bindable(false),
        selected = $bindable(''),
        plans,
        interval = null,
        yearlyNote = null,
        switchNote = null,
        selfHosting,
        choosing,
        tax = false
    }: {
        open?: boolean
        selected?: string
        plans: PlanOption[]
        interval?: BillingPeriod | null
        yearlyNote?: string | null
        switchNote?: PeriodSwitch | null
        selfHosting: SelfHosting
        choosing: boolean
        tax?: boolean
    } = $props()

    let error = $state<string | undefined>(undefined)
    let processing = $state(false)
    let code = $state('')
    let period = $state<BillingPeriod>('month')

    const plan = $derived(plans.find((option) => option.key === selected) ?? null)
    const yearly = $derived(interval === 'year' || plans.some((option) => option.yearly_available))
    const billed = $derived(
        `Billed ${period === 'year' ? 'yearly' : 'monthly'}, per team${tax ? ', plus tax where it applies' : ''}.`
    )
    const selfHosted = $derived(selected === SELF_HOSTED)
    const moving = $derived(selfHosted && code.trim() !== '')
    const action = $derived(
        moving
            ? 'Download move file'
            : selfHosted
              ? selfHosting.has_subscription
                  ? 'End Cloud plan'
                  : null
              : selfHosting.has_subscription
                ? 'Save'
                : 'Continue to Stripe'
    )
    const blocked = $derived(
        selfHosted ? false : plan === null || isCurrent(plan) || !isAvailable(plan) || plan.blockers.length > 0
    )
    const periodNote = $derived.by(() => {
        if (plan === null || !isAvailable(plan) || isCurrent(plan)) {
            return null
        }

        if (period === (interval ?? 'month')) {
            return plan.change_note
        }

        return switchNote !== null && period === switchNote.to ? switchNote.note : null
    })

    $effect(() => {
        if (open) {
            error = undefined
            code = ''
            period = untrack(() => interval) ?? 'month'
        }
    })

    function isCurrent(option: PlanOption) {
        return option.current && period === (interval ?? 'month')
    }

    function isAvailable(option: PlanOption) {
        return period === 'year' ? option.yearly_available : option.available
    }

    function choosePeriod(value: string) {
        if (value === 'month' || value === 'year') {
            period = value
            error = undefined
        }
    }

    function choose(value: string) {
        selected = value
        error = undefined
    }

    function submit() {
        const options = {
            preserveScroll: true,
            onStart: () => (processing = true),
            onSuccess: () => (open = false),
            onError: (errors: Record<string, string>) => (error = errors.plan ?? errors.interval),
            onFinish: () => (processing = false)
        }

        if (moving) {
            router.post(
                route('settings.billing.move.store'),
                { code: code.trim() },
                {
                    preserveScroll: true,
                    onStart: () => (processing = true),
                    onSuccess: () => {
                        open = false
                        window.location.assign(route('settings.billing.move.file'))
                    },
                    onError: (errors: Record<string, string>) => (error = errors.code),
                    onFinish: () => (processing = false)
                }
            )

            return
        }

        if (selfHosted) {
            router.delete(route('settings.billing.plan.destroy'), options)

            return
        }

        router.put(route('settings.billing.plan.update'), { plan: selected, interval: period }, options)
    }
</script>

{#snippet summary(id: string, text: string)}
    {const items = $derived(text.split(' · '))}
    <span {id} class="text-[12px] text-muted-foreground">
        {#each items as item, index (index)}<span class="inline-block" data-testid="plan-summary-item">
                {item}{#if index < items.length - 1}&nbsp;·&nbsp;{/if}
            </span>{/each}
    </span>
{/snippet}

<Dialog.Root bind:open>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>{choosing ? 'Choose a plan' : 'Change plan'}</Dialog.Title>
            <Dialog.Description class="text-pretty">{billed}</Dialog.Description>
        </Dialog.Header>

        {#if yearly}
            <ToggleGroup.Root
                type="single"
                bind:value={() => period, choosePeriod}
                spacing={2}
                aria-label="Billing period"
                class="mt-4 flex-wrap"
            >
                <ToggleGroup.Item value="month" class={periodChip}>Monthly</ToggleGroup.Item>
                <ToggleGroup.Item value="year" class={periodChip}>
                    Yearly {#if yearlyNote}<span class="font-normal text-muted-foreground">· {yearlyNote}</span>{/if}
                </ToggleGroup.Item>
            </ToggleGroup.Root>
        {/if}

        <RadioGroup.Root value={selected} onValueChange={choose} aria-label="Plans" class="mt-4 gap-2">
            {#each plans as option (option.key)}
                {const available = $derived(isAvailable(option))}
                <label
                    class={cn(
                        'flex items-center gap-3 rounded-md border px-3.5 py-3',
                        available ? 'cursor-pointer hover:bg-muted' : 'cursor-not-allowed',
                        selected === option.key ? 'option-selected' : 'border-border'
                    )}
                >
                    <RadioGroup.Item
                        value={option.key}
                        disabled={!available}
                        aria-labelledby={`plan-${option.key}-label`}
                        aria-describedby={`plan-${option.key}-summary`}
                    />
                    <span class="flex min-w-0 flex-1 flex-col">
                        <span id={`plan-${option.key}-label`} class="text-[14px] font-medium">{option.label}</span>
                        {@render summary(
                            `plan-${option.key}-summary`,
                            period === 'year' ? option.yearly_summary : option.summary
                        )}
                    </span>
                    {#if isCurrent(option)}
                        <span class="text-[12px] font-medium text-primary-strong">current</span>
                    {:else if !available}
                        <span class="text-[12px] text-muted-foreground">Not available yet</span>
                    {/if}
                </label>
            {/each}
            <label
                class={cn(
                    'flex cursor-pointer items-center gap-3 rounded-md border px-3.5 py-3 hover:bg-muted',
                    selfHosted ? 'option-selected' : 'border-border'
                )}
            >
                <RadioGroup.Item
                    value={SELF_HOSTED}
                    aria-labelledby="plan-self-hosted-label"
                    aria-describedby="plan-self-hosted-summary"
                />
                <span class="flex min-w-0 flex-1 flex-col">
                    <span id="plan-self-hosted-label" class="text-[14px] font-medium">Self-hosted</span>
                    {@render summary(
                        'plan-self-hosted-summary',
                        'On your own server · you install, update and back it up'
                    )}
                </span>
            </label>
        </RadioGroup.Root>

        <div aria-live="polite" class="mt-3 flex flex-col gap-2 text-[12.5px]" data-testid="plan-consequences">
            {#if selfHosted}
                <div class="rounded-md border border-border px-3.5 py-3">
                    {#if selfHosting.has_subscription}
                        <p class="m-0">
                            {selfHosting.ends_on
                                ? `Coresmith Cloud stops on ${selfHosting.ends_on}, when this period ends.`
                                : 'Coresmith Cloud stops when this period ends.'}
                            Your servers and apps keep running.
                        </p>
                    {:else}
                        <p class="m-0">
                            There is nothing to cancel.
                            {#if selfHosting.trial_ends_on}The trial ends on its own on {selfHosting.trial_ends_on}.{/if}
                            To run Coresmith yourself, install it on your own server.
                        </p>
                    {/if}
                    <a
                        href={selfHosting.guide}
                        target="_blank"
                        rel="noopener noreferrer"
                        class="focus-ring mt-1.5 inline-block rounded-sm font-medium text-primary-strong no-underline underline-offset-4 hover:underline max-sm:inline-flex max-sm:min-h-11 max-sm:items-center"
                    >
                        Read how to self-host
                    </a>
                    <div class="mt-3 flex flex-col gap-1.5 border-t border-border pt-3">
                        <Label for="move-code">Move code</Label>
                        <p class="m-0 text-muted-foreground" id="move-code-hint">
                            To bring this team's servers and apps along, create a move code in Settings, General on your
                            self-hosted Coresmith and paste it here. Downloading the move file pauses this team on
                            Coresmith Cloud.
                        </p>
                        <Input
                            id="move-code"
                            bind:value={code}
                            aria-describedby="move-code-hint"
                            autocomplete="off"
                            spellcheck={false}
                        />
                    </div>
                </div>
            {:else if plan}
                {#each plan.blockers as blocker (blocker.message)}
                    <div class="tint-destructive rounded-md border px-3.5 py-3" data-testid="plan-blocker">
                        <p class="m-0">{blocker.message}</p>
                        <div class="mt-1.5 flex flex-wrap gap-x-3 gap-y-1">
                            {#each blocker.links as link (link.href)}
                                <Link
                                    href={link.href}
                                    class="focus-ring rounded-sm font-medium text-primary-strong no-underline underline-offset-4 hover:underline max-sm:inline-flex max-sm:min-h-11 max-sm:items-center"
                                >
                                    {link.label}
                                </Link>
                            {/each}
                        </div>
                    </div>
                {/each}
                {#each plan.notes as note (note)}
                    <p class="m-0 text-muted-foreground">{note}</p>
                {/each}
                {#if periodNote}
                    <p class="m-0 text-muted-foreground" data-testid="period-note">{periodNote}</p>
                {/if}
            {/if}
        </div>
        <FieldError message={error} />

        <Dialog.Footer>
            <Button variant="ghost" type="button" onclick={() => (open = false)}>Cancel</Button>
            {#if action}
                <Button
                    type="button"
                    variant={selfHosted && !moving ? 'destructive' : 'default'}
                    disabled={blocked || processing}
                    onclick={submit}
                >
                    {action}
                </Button>
            {/if}
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
