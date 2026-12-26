<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import AiProviderDialog from '@/components/settings/AiProviderDialog.svelte'
    import { Badge } from '@/components/ui/badge'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import type { AiProviderRow, AiSettings } from '@/lib/ai'
    import { count } from '@/lib/ai'
    import { router } from '@inertiajs/svelte'
    import { X } from '@lucide/svelte'

    let { ai }: { ai: AiSettings } = $props()

    let connecting = $state(false)
    let editing = $state<AiProviderRow | null>(null)
    let editOpen = $state(false)
    let removing = $state<AiProviderRow | null>(null)
    let removeOpen = $state(false)
    let working = $state(false)

    const total = $derived(count(ai.providers.length, 'provider', 'providers'))

    function askEdit(provider: AiProviderRow) {
        editing = provider
        editOpen = true
    }

    function askRemove(provider: AiProviderRow) {
        removing = provider
        removeOpen = true
    }

    function remove() {
        if (!removing) {
            return
        }

        working = true
        router.delete(route('settings.ai.providers.destroy', removing.id), {
            preserveScroll: true,
            onFinish: () => ((working = false), (removeOpen = false))
        })
    }
</script>

<section
    class="overflow-hidden rounded-xl border border-border bg-card"
    aria-labelledby="ai-providers-heading"
    data-testid="ai-providers-card"
>
    <div class="px-5.5 pt-4 pb-3 max-sm:px-4">
        <div class="flex flex-wrap items-center gap-2.5">
            <h2 id="ai-providers-heading" class="type-h3 m-0">Providers</h2>
            <span class="font-mono text-[12px] text-muted-foreground">{total}</span>
            {#if ai.can_manage && ai.providers.length > 0}
                <span class="max-sm:basis-full sm:ml-auto">
                    <Button variant="ghost" size="sm" class="max-sm:-ml-3" onclick={() => (connecting = true)}>
                        Connect a provider
                    </Button>
                </span>
            {/if}
        </div>
        <p class="mt-1 mb-0 text-[12.5px] text-muted-foreground">
            Coresmith checks each key by listing the provider's models, which costs nothing. It stores keys encrypted
            and never shows them again.
        </p>
    </div>

    {#if ai.providers.length === 0}
        <div class="flex flex-col items-start gap-1 border-t border-border px-5.5 py-5 max-sm:px-4">
            <p class="m-0 text-[13.5px] font-medium">No provider yet.</p>
            {#if ai.can_manage}
                <p class="m-0 text-[12.5px] text-muted-foreground">
                    Connect one with an API key, or point Coresmith at a model you run yourself.
                </p>
                <Button class="mt-2 max-sm:w-full" onclick={() => (connecting = true)}>Connect a provider</Button>
            {:else}
                <p class="m-0 text-[12.5px] text-muted-foreground">
                    An owner can connect one with an API key, or point Coresmith at a model the team runs itself.
                </p>
            {/if}
        </div>
    {:else}
        <ul class="m-0 list-none p-0">
            {#each ai.providers as provider (provider.id)}
                <li
                    class="flex min-h-12 flex-wrap items-center gap-x-3 gap-y-1 border-t border-border px-5.5 py-1.5 text-[13.5px] max-sm:px-4 max-sm:py-2.5"
                    data-testid="ai-provider-row"
                >
                    <span class="flex min-w-0 flex-1 flex-wrap items-center gap-x-3 gap-y-0.5">
                        <span class="font-medium whitespace-nowrap">{provider.label}</span>
                        <span class="min-w-0 font-mono text-[12.5px] wrap-anywhere text-muted-foreground">
                            {provider.key_hint ? `Key ending ${provider.key_hint}` : provider.base_url}
                            · {count(provider.models.length, 'model', 'models')}{provider.checked_on
                                ? ` · Checked ${provider.checked_on}`
                                : ''}
                        </span>
                    </span>
                    <span class="flex items-center gap-2.5">
                        {#if provider.refused}
                            <Badge variant="destructive">Key refused</Badge>
                        {:else}
                            <Badge variant="success">Connected</Badge>
                        {/if}
                    </span>
                    {#if ai.can_manage}
                        <span
                            class="flex items-center gap-1 max-sm:-ml-3 max-sm:basis-full"
                            data-testid="ai-provider-actions"
                        >
                            <Button variant="ghost" size="sm" onclick={() => askEdit(provider)}>
                                {provider.base_url ? 'Edit' : 'Replace key'}
                            </Button>
                            <button
                                type="button"
                                class="focus-ring inline-flex size-8 cursor-pointer items-center justify-center rounded-md bg-transparent text-muted-foreground transition-colors duration-(--dur-fast) hover:bg-muted max-sm:ml-auto max-sm:size-11"
                                aria-label="Remove {provider.label}"
                                title="Remove {provider.label}"
                                onclick={() => askRemove(provider)}
                            >
                                <X class="size-4" />
                            </button>
                        </span>
                    {/if}
                </li>
            {/each}
        </ul>
    {/if}
</section>

{#if ai.can_manage}
    <AiProviderDialog bind:open={connecting} types={ai.types} cloud={ai.cloud} />
    {#if editing}
        <AiProviderDialog bind:open={editOpen} types={ai.types} provider={editing} cloud={ai.cloud} />
    {/if}

    <Dialog.Root bind:open={removeOpen}>
        <Dialog.Content>
            <Dialog.Header>
                <Dialog.Title>Remove {removing?.label}?</Dialog.Title>
                <Dialog.Description>
                    AI help stops using its models.{removing?.key_hint
                        ? ` Revoke the key at ${removing.name} too.`
                        : ''}
                </Dialog.Description>
            </Dialog.Header>
            <Dialog.Footer>
                <Button variant="ghost" onclick={() => (removeOpen = false)}>Keep it</Button>
                <Button variant="destructive" disabled={working} onclick={remove}>Remove provider</Button>
            </Dialog.Footer>
        </Dialog.Content>
    </Dialog.Root>
{/if}
