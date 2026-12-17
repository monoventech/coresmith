<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import FieldError from '@/components/FieldError.svelte'
    import { Label } from '@/components/ui/label'
    import { NativeSelect } from '@/components/ui/native-select'
    import type { RestorePlace } from '@/lib/databases'

    let {
        id,
        places,
        value = $bindable(''),
        error,
        class: className
    }: {
        id: string
        places: RestorePlace[]
        value?: string
        error?: string
        class?: string
    } = $props()

    const options = $derived(
        places.map((place) => ({
            value: place.id,
            label: place.reason === null ? place.name : `${place.name} (${place.reason})`,
            disabled: place.reason !== null
        }))
    )
</script>

{#if places.length > 1}
    <div class={className}>
        <Label for={id} class="mb-1.5">Make it on</Label>
        <NativeSelect
            {id}
            bind:value
            {options}
            aria-invalid={error ? true : undefined}
        />
        <FieldError message={error} />
    </div>
{/if}
