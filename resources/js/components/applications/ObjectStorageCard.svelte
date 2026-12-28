<script module lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    export type ObjectStorage = {
        declared: string[]
        default_folder: string
        connected: {
            endpoint: string | null
            region: string
            bucket: string
            prefix: string | null
            public_base_url: string | null
            folders: string[]
        } | null
        update_href: string | null
        destroy_href: string | null
    }

    export function bucketList(names: string[]): string {
        return names.length < 2 ? (names[0] ?? '') : `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`
    }
</script>

<script lang="ts">
    import FieldError from '@/components/FieldError.svelte'
    import SectionCard, { bandX } from '@/components/SectionCard.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import { Form, router } from '@inertiajs/svelte'

    let { storage, name }: { storage: ObjectStorage; name: string } = $props()

    let editing = $state(false)
    let removing = $state(false)
    let working = $state(false)

    const connected = $derived(storage.connected)
    const endpointHost = $derived.by(() => {
        try {
            return connected?.endpoint ? new URL(connected.endpoint).host : null
        } catch {
            return connected?.endpoint ?? null
        }
    })
    const description = $derived.by(() => {
        const declares = `The service declares ${storage.declared.length === 1 ? 'the bucket' : 'the buckets'} ${bucketList(storage.declared)}.`

        if (!connected) {
            return `${declares} Connect an S3 bucket and Coresmith gives each one a folder of its own in it.`
        }

        return storage.declared.length === 0
            ? `The service declares no buckets now, so it doesn't use ${connected.bucket}.`
            : `${declares} Each one has a folder of its own in ${connected.bucket}.`
    })

    function disconnect() {
        if (!storage.destroy_href) {
            return
        }

        working = true
        router.delete(storage.destroy_href, {
            preserveScroll: true,
            onFinish: () => ((working = false), (removing = false))
        })
    }
</script>

{#snippet actions()}
    {#if storage.update_href}
        {#if connected}
            <Button variant="ghost" size="sm" onclick={() => (editing = true)}>Change</Button>
            <Button variant="ghost" size="sm" onclick={() => (removing = true)}>Disconnect</Button>
        {:else}
            <Button variant="outline" size="sm" onclick={() => (editing = true)}>Connect a bucket</Button>
        {/if}
    {/if}
{/snippet}

<SectionCard
    title="Object storage"
    titleId="app-storage"
    level={2}
    {description}
    actions={storage.update_href ? actions : undefined}
    testid="object-storage-card"
>
    {#if connected}
        <div class="flex flex-col gap-1 border-t border-border py-4 {bandX}" data-testid="object-storage-connected">
            <span class="truncate font-mono text-[12.5px]">s3://{connected.bucket}</span>
            <span class="truncate font-mono text-[12.5px] text-muted-foreground">
                {connected.region}{endpointHost ? ` · ${endpointHost}` : ''}
            </span>
            {#if storage.declared.length > 0}
                <ul class="m-0 mt-2 flex list-none flex-col gap-1 p-0" aria-label="Folders">
                    {#each storage.declared as bucket, index (bucket)}
                        <li class="flex min-w-0 flex-wrap gap-x-2 text-[12.5px]">
                            <span class="font-mono">{bucket}</span>
                            <span class="text-muted-foreground">in</span>
                            <span class="truncate font-mono text-muted-foreground">{connected.folders[index]}</span>
                        </li>
                    {/each}
                </ul>
            {/if}
            {#if connected.public_base_url}
                <span class="mt-2 truncate text-[12.5px] text-muted-foreground">
                    Public files at <span class="font-mono">{connected.public_base_url}</span>
                </span>
            {/if}
        </div>
    {/if}
</SectionCard>

{#if storage.update_href}
    <Dialog.Root bind:open={editing}>
        <Dialog.Content>
            <Form
                method="put"
                action={storage.update_href}
                options={{ preserveScroll: true }}
                onSuccess={() => (editing = false)}
            >
                {#snippet children({ errors, processing })}
                    <Dialog.Header>
                        <Dialog.Title>{connected ? 'Change the bucket' : 'Connect a bucket'}</Dialog.Title>
                        <Dialog.Description>
                            Use an S3 bucket, or one at an S3-compatible provider, with an access key that reaches only
                            that bucket. Coresmith seals the key and never shows it again.
                        </Dialog.Description>
                    </Dialog.Header>
                    <div class="mt-4 flex flex-col gap-3">
                        <div>
                            <Label for="storage-endpoint" class="mb-1.5">Endpoint</Label>
                            <Input
                                id="storage-endpoint"
                                name="endpoint"
                                value={connected?.endpoint ?? ''}
                                placeholder="Leave empty for AWS"
                                autocomplete="off"
                                spellcheck="false"
                                class="font-mono text-[13px]"
                                aria-invalid={errors.endpoint ? true : undefined}
                            />
                            <FieldError message={errors.endpoint} />
                        </div>
                        <div class="grid grid-cols-2 gap-3 max-sm:grid-cols-1">
                            <div>
                                <Label for="storage-region" class="mb-1.5">Region</Label>
                                <Input
                                    id="storage-region"
                                    name="region"
                                    value={connected?.region ?? ''}
                                    required
                                    placeholder="eu-central-1"
                                    autocomplete="off"
                                    spellcheck="false"
                                    class="font-mono text-[13px]"
                                    aria-invalid={errors.region ? true : undefined}
                                />
                                <FieldError message={errors.region} />
                            </div>
                            <div>
                                <Label for="storage-bucket" class="mb-1.5">Bucket</Label>
                                <Input
                                    id="storage-bucket"
                                    name="bucket"
                                    value={connected?.bucket ?? ''}
                                    required
                                    autocomplete="off"
                                    spellcheck="false"
                                    class="font-mono text-[13px]"
                                    aria-invalid={errors.bucket ? true : undefined}
                                />
                                <FieldError message={errors.bucket} />
                            </div>
                        </div>
                        <div>
                            <Label for="storage-prefix" class="mb-1.5">Folder</Label>
                            <Input
                                id="storage-prefix"
                                name="prefix"
                                value={connected?.prefix ?? ''}
                                placeholder={storage.default_folder}
                                autocomplete="off"
                                spellcheck="false"
                                class="font-mono text-[13px]"
                                aria-describedby="storage-prefix-hint"
                                aria-invalid={errors.prefix ? true : undefined}
                            />
                            <FieldError message={errors.prefix} />
                            <p id="storage-prefix-hint" class="m-0 mt-1.5 text-[12px] text-muted-foreground">
                                Each bucket the service declares gets a folder inside this one. Leave it empty to use
                                {storage.default_folder}.
                            </p>
                        </div>
                        <div>
                            <Label for="storage-access-key" class="mb-1.5">Access key ID</Label>
                            <Input
                                id="storage-access-key"
                                name="access_key_id"
                                required={!connected}
                                placeholder={connected ? 'Saved, never shown' : ''}
                                autocomplete="off"
                                spellcheck="false"
                                class="font-mono text-[13px]"
                                aria-invalid={errors.access_key_id ? true : undefined}
                            />
                            <FieldError message={errors.access_key_id} />
                        </div>
                        <div>
                            <Label for="storage-secret" class="mb-1.5">Secret access key</Label>
                            <Input
                                id="storage-secret"
                                name="secret_access_key"
                                type="password"
                                required={!connected}
                                placeholder={connected ? 'Saved, never shown' : ''}
                                autocomplete="new-password"
                                class="font-mono text-[13px]"
                                aria-invalid={errors.secret_access_key ? true : undefined}
                            />
                            <FieldError message={errors.secret_access_key} />
                        </div>
                        <div>
                            <Label for="storage-public" class="mb-1.5">Public address</Label>
                            <Input
                                id="storage-public"
                                name="public_base_url"
                                value={connected?.public_base_url ?? ''}
                                placeholder="https://cdn.example.com"
                                autocomplete="off"
                                spellcheck="false"
                                class="font-mono text-[13px]"
                                aria-describedby="storage-public-hint"
                                aria-invalid={errors.public_base_url ? true : undefined}
                            />
                            <FieldError message={errors.public_base_url} />
                            <p id="storage-public-hint" class="m-0 mt-1.5 text-[12px] text-muted-foreground">
                                Only for buckets the service makes public. Coresmith adds each folder to it.
                            </p>
                        </div>
                    </div>
                    <Dialog.Footer>
                        <Button variant="ghost" type="button" onclick={() => (editing = false)}>Cancel</Button>
                        <Button type="submit" disabled={processing}>{connected ? 'Save' : 'Connect'}</Button>
                    </Dialog.Footer>
                {/snippet}
            </Form>
        </Dialog.Content>
    </Dialog.Root>

    <Dialog.Root bind:open={removing}>
        <Dialog.Content>
            <Dialog.Header>
                <Dialog.Title>Disconnect {connected?.bucket}?</Dialog.Title>
                <Dialog.Description>
                    {storage.declared.length === 0
                        ? 'Its files stay where they are.'
                        : `Its files stay where they are, and ${name} can't reach them until you connect a bucket again.`}
                </Dialog.Description>
            </Dialog.Header>
            <Dialog.Footer>
                <Button variant="ghost" onclick={() => (removing = false)}>Keep it</Button>
                <Button variant="destructive" disabled={working} onclick={disconnect}>Disconnect</Button>
            </Dialog.Footer>
        </Dialog.Content>
    </Dialog.Root>
{/if}
