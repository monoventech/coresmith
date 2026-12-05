<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { Input } from '@/components/ui/input'
    import Eye from '@lucide/svelte/icons/eye'
    import EyeOff from '@lucide/svelte/icons/eye-off'

    let {
        id,
        required = false,
        placeholder,
        invalid = false,
        describedby
    }: { id: string; required?: boolean; placeholder?: string; invalid?: boolean; describedby?: string } = $props()

    let shown = $state(false)
</script>

<div class="relative">
    <Input
        {id}
        name="api_key"
        type={shown ? 'text' : 'password'}
        autocomplete="off"
        spellcheck="false"
        autocapitalize="off"
        {required}
        {placeholder}
        class="pr-11 font-mono text-[13px]"
        aria-invalid={invalid ? true : undefined}
        aria-describedby={describedby}
    />
    <button
        type="button"
        onclick={() => (shown = !shown)}
        class="focus-ring absolute inset-y-1 right-1 flex cursor-pointer items-center rounded-md bg-transparent px-2.5 text-muted-foreground transition-colors duration-(--dur-fast) hover:text-foreground max-sm:inset-y-0"
        aria-label={shown ? 'Hide key' : 'Show key'}
        aria-pressed={shown}
    >
        {#if shown}
            <EyeOff class="size-4" />
        {:else}
            <Eye class="size-4" />
        {/if}
    </button>
</div>
