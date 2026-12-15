<script module lang="ts">
    export const layout = { detail: true }
</script>

<script lang="ts">
    import AppHead from '@/components/AppHead.svelte'
    import BackLink from '@/components/BackLink.svelte'
    import LogExplorer from '@/components/logs/LogExplorer.svelte'
    import type { ComponentProps } from 'svelte'

    type Explorer = ComponentProps<typeof LogExplorer>

    let {
        server,
        service,
        sources,
        windows,
        filters
    }: {
        server: { name: string }
        service: { name: string; href: string; lines_href: string }
        sources: Explorer['sources']
        windows: Explorer['windows']
        filters: Explorer['filters']
    } = $props()
</script>

<AppHead title="Logs · {service.name}" />

<BackLink href={service.href} label={service.name} />

<LogExplorer
    linesHref={service.lines_href}
    place={server.name}
    kicker="{service.name} on {server.name}"
    description="What {service.name} prints, and each time it starts or stops."
    label="Logs for {service.name}"
    {sources}
    processes={[]}
    {windows}
    {filters}
/>
