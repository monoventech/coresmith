<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import FieldError from '@/components/FieldError.svelte'
    import { Badge } from '@/components/ui/badge'
    import { Button } from '@/components/ui/button'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import { NativeSelect } from '@/components/ui/native-select'
    import type { AiModelPick, AiProviderRow, AiSettings } from '@/lib/ai'
    import { Form } from '@inertiajs/svelte'
    import { untrack } from 'svelte'

    let { ai }: { ai: AiSettings } = $props()

    function pick(choice: AiModelPick | null): string {
        return choice ? `${choice.provider_id}|${choice.model}` : ''
    }

    function group(provider: AiProviderRow): string {
        return provider.base_url ? `${provider.label}, ${new URL(provider.base_url).host}` : provider.label
    }

    function suggested(provider: AiProviderRow, slot: 'main' | 'small'): string | null {
        return ai.types.find((type) => type.value === provider.type)?.suggested[slot] ?? null
    }

    function starting(): string {
        if (ai.main) {
            return pick(ai.main)
        }

        const provider = ai.providers[0]
        const preferred = provider ? suggested(provider, 'main') : null
        const model = provider?.models.find((option) => option.id === preferred) ?? provider?.models[0]

        return provider && model ? `${provider.id}|${model.id}` : ''
    }

    let main = $state(untrack(starting))
    let small = $state(untrack(() => pick(ai.small)))
    let typing = $state(false)
    let typedProvider = $state(untrack(() => ai.providers[0]?.id ?? ''))
    let typedModel = $state('')

    const [mainProvider, mainModel] = $derived(typing ? [typedProvider, typedModel.trim()] : main.split('|'))
    const [smallProvider, smallModel] = $derived(small === '' ? ['', ''] : small.split('|'))
    const chosen = $derived(ai.providers.find((provider) => provider.id === mainProvider))
    const isSuggested = $derived(!typing && chosen !== undefined && suggested(chosen, 'main') === mainModel)
    const providerOptions = $derived(ai.providers.map((provider) => ({ value: provider.id, label: provider.label })))

    function label(choice: AiModelPick | null): string {
        const provider = ai.providers.find((row) => row.id === choice?.provider_id)
        const model = provider?.models.find((option) => option.id === choice?.model)

        return choice && provider ? `${model?.label ?? choice.model} · ${group(provider)}` : 'None'
    }
</script>

<section
    class="rounded-xl border border-border bg-card px-5.5 pt-4 pb-5 max-sm:px-4"
    aria-labelledby="ai-models-heading"
    data-testid="ai-models-card"
>
    <h2 id="ai-models-heading" class="type-h3 m-0">Models</h2>
    {#if ai.can_manage}
        <p class="mt-1 mb-4 text-[12.5px] text-muted-foreground">
            Coresmith sends each model a short test question before it saves.
        </p>
        <Form method="put" action={route('settings.ai.update')} options={{ preserveScroll: true }}>
            {#snippet children({ errors, processing })}
                <input type="hidden" name="main_provider_id" value={mainProvider} />
                <input type="hidden" name="main_model" value={mainModel} />
                {#if smallProvider}
                    <input type="hidden" name="small_provider_id" value={smallProvider} />
                    <input type="hidden" name="small_model" value={smallModel} />
                {/if}
                <div class="grid grid-cols-2 gap-4 max-md:grid-cols-1">
                    <div>
                        <div class="mb-1.5 flex items-center gap-2">
                            <Label for="ai-main">Main model</Label>
                            {#if isSuggested}
                                <Badge variant="outline">Suggested</Badge>
                            {/if}
                        </div>
                        {#if typing}
                            <div class="flex flex-col gap-2">
                                <NativeSelect
                                    id="ai-main-provider"
                                    options={providerOptions}
                                    bind:value={typedProvider}
                                    aria-label="Provider for the model"
                                />
                                <Input
                                    id="ai-main"
                                    bind:value={typedModel}
                                    placeholder="Model ID, as the provider names it"
                                    autocomplete="off"
                                    spellcheck="false"
                                    class="font-mono text-[13px]"
                                    aria-invalid={errors.main_model ? true : undefined}
                                />
                            </div>
                        {:else}
                            <NativeSelect
                                id="ai-main"
                                bind:value={main}
                                aria-invalid={errors.main_model ? true : undefined}
                                aria-describedby="ai-main-help"
                            >
                                {#each ai.providers as provider (provider.id)}
                                    <optgroup label={group(provider)}>
                                        {#each provider.models as model (model.id)}
                                            <option value="{provider.id}|{model.id}">
                                                {model.label}{suggested(provider, 'main') === model.id
                                                    ? ' (suggested)'
                                                    : ''}
                                            </option>
                                        {/each}
                                    </optgroup>
                                {/each}
                            </NativeSelect>
                        {/if}
                        <FieldError message={errors.main_model ?? errors.main_provider_id} />
                        <p id="ai-main-help" class="mt-2 mb-0 text-[12px] text-muted-foreground">
                            Explains deploys, errors and slow queries, suggests setup values and writes SQL.
                        </p>
                    </div>
                    <div>
                        <Label for="ai-small" class="mb-1.5">Small jobs</Label>
                        <NativeSelect
                            id="ai-small"
                            bind:value={small}
                            aria-invalid={errors.small_model ? true : undefined}
                            aria-describedby="ai-small-help"
                        >
                            <option value="">Same as main model</option>
                            {#each ai.providers as provider (provider.id)}
                                <optgroup label={group(provider)}>
                                    {#each provider.models as model (model.id)}
                                        <option value="{provider.id}|{model.id}">
                                            {model.label}{suggested(provider, 'small') === model.id
                                                ? ' (suggested)'
                                                : ''}
                                        </option>
                                    {/each}
                                </optgroup>
                            {/each}
                        </NativeSelect>
                        <FieldError message={errors.small_model ?? errors.small_provider_id} />
                        <p id="ai-small-help" class="mt-2 mb-0 text-[12px] text-muted-foreground">
                            Writes cron schedules. A cheaper, faster model does this well.
                        </p>
                    </div>
                </div>
                <div class="mt-4 flex flex-wrap items-center gap-3">
                    <button
                        type="button"
                        class="focus-ring min-h-11 cursor-pointer rounded-sm bg-transparent px-0 text-[13px] font-medium text-primary-strong underline-offset-2 hover:underline sm:min-h-0"
                        aria-expanded={typing}
                        onclick={() => (typing = !typing)}
                    >
                        {typing ? 'Pick from the list instead' : "Use a model that isn't listed"}
                    </button>
                    <Button type="submit" class="ml-auto max-sm:w-full" disabled={processing || !mainModel}>
                        {processing ? 'Checking the models…' : 'Save'}
                    </Button>
                </div>
            {/snippet}
        </Form>
    {:else}
        <dl
            class="m-0 mt-3 grid grid-cols-[max-content_1fr] gap-x-6 gap-y-2 text-[13.5px] max-sm:grid-cols-1 max-sm:gap-y-0.5"
        >
            <dt class="text-muted-foreground">Main model</dt>
            <dd class="m-0 max-sm:mb-2">{label(ai.main)}</dd>
            <dt class="text-muted-foreground">Small jobs</dt>
            <dd class="m-0">{ai.small ? label(ai.small) : 'Same as main model'}</dd>
        </dl>
    {/if}
</section>
