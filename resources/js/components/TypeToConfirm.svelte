<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import FieldError from '@/components/FieldError.svelte'
    import { Button } from '@/components/ui/button'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import { cn } from '@/lib/utils'

    let {
        id,
        name,
        expected,
        label,
        noun = 'name',
        hideLabel = false,
        error,
        value = $bindable('')
    }: {
        id: string
        name?: string
        expected: string
        label: string
        noun?: string
        hideLabel?: boolean
        error?: string | null
        value?: string
    } = $props()

    let outcome = $state<'copied' | 'blocked' | null>(null)
    let timer: ReturnType<typeof setTimeout> | undefined

    async function copy() {
        clearTimeout(timer)

        try {
            await navigator.clipboard.writeText(expected)
            outcome = 'copied'
            timer = setTimeout(() => (outcome = null), 2000)
        } catch {
            outcome = 'blocked'
        }
    }

    $effect(() => () => clearTimeout(timer))
</script>

<div class="mb-1.5 flex flex-wrap items-center gap-x-3 gap-y-1.5">
    <Label for={id} class={cn('min-w-0 wrap-anywhere', hideLabel && 'sr-only')}>{label}</Label>
    <Button variant="outline" size="xs" class="max-sm:h-11 max-sm:px-3.5" onclick={copy}
        >{outcome === 'copied' ? 'Copied' : `Copy ${noun}`}</Button
    >
</div>
<Input
    {id}
    {name}
    autocomplete="off"
    spellcheck={false}
    bind:value
    aria-invalid={error ? true : undefined}
    aria-describedby={outcome === 'blocked' ? `${id}-blocked` : undefined}
/>
<FieldError message={error} />
{#if outcome === 'blocked'}
    <p id="{id}-blocked" class="m-0 mt-1.5 text-[12.5px] text-muted-foreground" role="status">
        This browser blocked copying. Type the {noun} instead.
    </p>
{/if}
<span class="sr-only" role="status">{outcome === 'copied' ? `Copied ${expected}.` : ''}</span>
