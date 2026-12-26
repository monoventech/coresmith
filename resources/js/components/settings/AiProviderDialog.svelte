<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import AiKeyInput from '@/components/ai/AiKeyInput.svelte'
    import FieldError from '@/components/FieldError.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import { NativeSelect } from '@/components/ui/native-select'
    import type { AiProviderRow, AiProviderTypeOption } from '@/lib/ai'
    import { Form } from '@inertiajs/svelte'

    let {
        open = $bindable(false),
        types,
        provider = null,
        cloud = false
    }: { open?: boolean; types: AiProviderTypeOption[]; provider?: AiProviderRow | null; cloud?: boolean } = $props()

    let chosen = $state('anthropic')

    const type = $derived(types.find((option) => option.value === (provider?.type ?? chosen)) ?? types[0])
    const options = $derived(types.map((option) => ({ value: option.value, label: option.label })))
    const editing = $derived(provider !== null)
    const title = $derived(
        provider === null
            ? 'Connect a provider'
            : type.needs_address
              ? `Edit ${provider.label}`
              : `Replace the key for ${provider.label}`
    )
    const description = $derived(
        provider === null
            ? "Coresmith checks the key by listing the provider's models, which costs nothing."
            : type.needs_address
              ? 'Coresmith checks the address again and refreshes its list of models.'
              : 'Coresmith checks the new key before it replaces the old one.'
    )
    const target = $derived(type.value === 'openai_compatible' ? 'your model server' : type.name)
    const placeholder = $derived(
        cloud
            ? type.value === 'ollama'
                ? 'https://ollama.example.com'
                : 'https://models.example.com/v1'
            : type.value === 'ollama'
              ? 'http://10.0.0.12:11434'
              : 'http://10.0.0.12:8000/v1'
    )
    const addressHelp = $derived(
        type.value === 'ollama'
            ? cloud
                ? 'The address your Ollama answers on.'
                : 'The address Ollama listens on, with its port.'
            : 'The address of the server, ending in /v1.'
    )
</script>

<Dialog.Root bind:open>
    <Dialog.Content>
        <Form
            method={editing ? 'put' : 'post'}
            action={provider
                ? route('settings.ai.providers.update', provider.id)
                : route('settings.ai.providers.store')}
            options={{ preserveScroll: true }}
            onSuccess={() => (open = false)}
        >
            {#snippet children({ errors, processing })}
                <Dialog.Header>
                    <Dialog.Title>{title}</Dialog.Title>
                    <Dialog.Description>{description}</Dialog.Description>
                </Dialog.Header>
                <div class="mt-4 flex flex-col gap-3.5" data-testid="ai-provider-fields">
                    {#if !editing}
                        <div>
                            <Label for="ai-type" class="mb-1.5">Provider</Label>
                            <NativeSelect
                                id="ai-type"
                                name="type"
                                {options}
                                bind:value={chosen}
                                aria-invalid={errors.type ? true : undefined}
                            />
                            <FieldError message={errors.type} />
                        </div>
                    {/if}
                    {#if type.needs_address}
                        <div>
                            <Label for="ai-address" class="mb-1.5">Address</Label>
                            <Input
                                id="ai-address"
                                name="base_url"
                                type="url"
                                inputmode="url"
                                autocomplete="off"
                                spellcheck="false"
                                required
                                value={provider?.base_url ?? ''}
                                {placeholder}
                                class="font-mono text-[13px]"
                                aria-invalid={errors.base_url ? true : undefined}
                                aria-describedby="ai-address-help"
                            />
                            <FieldError message={errors.base_url} />
                            <p id="ai-address-help" class="mt-2 mb-0 text-[12px] text-muted-foreground">
                                {addressHelp}
                                {cloud
                                    ? 'Coresmith Cloud reaches it over the internet, so it needs https.'
                                    : 'Coresmith must be able to reach it from this machine.'}
                            </p>
                        </div>
                    {/if}
                    <div>
                        <Label for="ai-key" class="mb-1.5">
                            {type.key === 'optional' ? 'API key, if the server asks for one' : 'API key'}
                        </Label>
                        <AiKeyInput
                            id="ai-key"
                            required={type.key === 'required'}
                            placeholder={editing && type.key === 'optional'
                                ? 'Leave empty to keep the current key'
                                : undefined}
                            invalid={Boolean(errors.api_key)}
                            describedby="ai-key-help"
                        />
                        <FieldError message={errors.api_key} />
                        <p id="ai-key-help" class="mt-2 mb-0 text-[12px] text-muted-foreground">
                            Stored encrypted, and sent only to {target}.
                            {#if type.keys_url}
                                <a
                                    class="focus-ring rounded-sm font-medium text-primary-strong underline-offset-2 hover:underline"
                                    href={type.keys_url}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    Get a key from {type.name}
                                </a>
                            {/if}
                        </p>
                    </div>
                </div>
                <Dialog.Footer>
                    <Button variant="ghost" type="button" onclick={() => (open = false)}>
                        {editing && !type.needs_address ? 'Keep the current key' : 'Cancel'}
                    </Button>
                    <Button type="submit" disabled={processing}>
                        {processing
                            ? 'Checking…'
                            : editing
                              ? type.needs_address
                                  ? 'Save'
                                  : 'Replace key'
                              : `Connect ${target}`}
                    </Button>
                </Dialog.Footer>
            {/snippet}
        </Form>
    </Dialog.Content>
</Dialog.Root>
