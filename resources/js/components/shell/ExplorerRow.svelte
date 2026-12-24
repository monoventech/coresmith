<script lang="ts">
    import AppTags from '@/components/projects/AppTags.svelte'
    import { stillDot } from '@/lib/panel'
    import { cn } from '@/lib/utils'
    import { Link } from '@inertiajs/svelte'
    import { Database } from '@lucide/svelte'

    let {
        href,
        name,
        detail,
        rowKey,
        note = null,
        noteTone = '',
        tags = [],
        tone = '',
        database = false,
        indent = false,
        current = false,
        tabindex = -1
    }: {
        href: string
        name: string
        detail: string
        rowKey: string
        note?: string | null
        noteTone?: string
        tags?: string[]
        tone?: string
        database?: boolean
        indent?: boolean
        current?: boolean
        tabindex?: number
    } = $props()

    const label = $derived.by(() => {
        const parts = detail ? detail.split(', ') : []

        if (!note) {
            const more = tags.length > 1 ? [`+${tags.length - 1} more: ${tags.slice(1).join(', ')}`] : []

            return [name, ...tags.slice(0, 1), ...more, ...parts].join(', ')
        }

        const wanted = note.toLowerCase()
        const whole = detail.toLowerCase()

        if (whole === wanted || whole.endsWith(`, ${wanted}`)) {
            const rest = detail.slice(0, detail.length - note.length).replace(/,\s*$/, '')

            return [name, detail.slice(detail.length - note.length), ...tags, rest].filter(Boolean).join(', ')
        }

        const lead = parts.find((part) => part.toLowerCase().startsWith(wanted))

        return [name, lead ?? note, ...tags, ...parts.filter((part) => part !== lead)].join(', ')
    })

    const noteClass = $derived.by(() => {
        switch (noteTone) {
            case 'accent':
                return 'text-primary-strong'
            case 'warning':
                return 'text-warning-strong'
            case 'destructive':
                return 'text-destructive-strong'
            default:
                return 'text-muted-foreground'
        }
    })
</script>

<Link
    {href}
    {tabindex}
    aria-label={label}
    title={[name, ...tags, detail].join(' · ')}
    aria-current={current ? 'page' : undefined}
    data-explorer-row={rowKey}
    class={cn(
        'focus-ring relative flex h-7.5 min-w-0 items-center gap-2 rounded-md pr-2 no-underline transition-colors duration-(--dur-fast) pointer-coarse:h-11',
        indent ? 'pl-9.5' : 'pl-3.5',
        current ? 'bg-accent font-medium text-foreground' : 'text-foreground hover:bg-muted'
    )}
>
    {#if current}
        <span class="absolute top-1.5 bottom-1.5 left-0 w-0.75 rounded-r-sm bg-primary" aria-hidden="true"></span>
    {/if}
    {#if database}
        <Database class="size-3.5 shrink-0 text-muted-foreground" aria-hidden="true" />
    {:else}
        <span class={cn('size-2 shrink-0 rounded-full', stillDot(tone))} aria-hidden="true"></span>
    {/if}
    <span class="min-w-0 truncate font-mono text-[13px]">{name}</span>
    {#if tags.length > 0 && !note}
        <span class="flex min-w-0 shrink-0" aria-hidden="true">
            <AppTags {tags} limit={1} class="flex-nowrap" chipClass="max-w-20" />
        </span>
    {/if}
    {#if note}
        <span class={cn('ml-auto max-w-32 shrink-0 truncate pl-2 text-xs', noteClass)} aria-hidden="true">{note}</span>
    {/if}
</Link>
