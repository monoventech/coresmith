<script lang="ts">
    import PageTabs from '@/components/PageTabs.svelte'
    import type { PlanOption } from '@/lib/billing'
    import type { PanelProps } from '@/lib/panel'
    import { appPath } from '@/lib/panel'
    import { page } from '@inertiajs/svelte'
    import type { Snippet } from 'svelte'

    let { children }: { children?: Snippet } = $props()

    const path = $derived(appPath(page.url, (page.props.panel as PanelProps | null)?.base))

    const tabs = $derived([
        { label: 'General', href: route('settings.general'), current: path === '/settings' },
        {
            label: 'Team',
            href: route('teams.index'),
            current: path.startsWith('/settings/team') || path.startsWith('/teams')
        },
        { label: 'Git', href: route('source-providers.index'), current: path.startsWith('/settings/git') },
        {
            label: 'Cloud providers',
            href: route('cloud-providers.index'),
            current: path.startsWith('/settings/cloud-providers')
        },
        { label: 'AI', href: route('settings.ai'), current: path.startsWith('/settings/ai') },
        {
            label: 'Notifications',
            href: route('settings.notifications'),
            current: path.startsWith('/settings/notifications')
        },
        { label: 'API tokens', href: route('api-tokens.index'), current: path.startsWith('/settings/api-tokens') },
        ...(page.props.edition === 'cloud'
            ? [{ label: 'Billing', href: route('settings.billing'), current: path.startsWith('/settings/billing') }]
            : [])
    ])

    const description = $derived.by(() => {
        if (path.startsWith('/settings/git')) {
            return 'A GitHub App, installed only on the repositories you choose.'
        }

        if (path.startsWith('/settings/cloud-providers')) {
            return 'Accounts at Hetzner Cloud, DigitalOcean, Vultr and Linode that Coresmith can create servers in.'
        }

        if (path.startsWith('/settings/ai')) {
            return page.props.edition === 'cloud'
                ? "Coresmith AI answers your team's questions, or you can connect your own provider."
                : 'Connect an AI provider, and Coresmith can explain failed deploys and app errors.'
        }

        if (path.startsWith('/settings/billing')) {
            return (page.props.plans as PlanOption[] | undefined)?.some((plan) => plan.yearly_available)
                ? 'Coresmith Cloud plans are billed per team, monthly or yearly.'
                : 'Coresmith Cloud plans are billed monthly, per team.'
        }

        return page.props.edition === 'cloud'
            ? 'Team and notification preferences.'
            : 'Installation, team and notification preferences for Coresmith.'
    })
</script>

<h1 class="type-h1 m-0">Settings</h1>
<p class="type-body-sm mt-1.5 text-muted-foreground">{description}</p>
<div class="mt-5.5 mb-9">
    <PageTabs {tabs} label="Settings" />
</div>
{@render children?.()}
