<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import FieldError from '@/components/FieldError.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import type { EngineSettings } from '@/lib/databases'
    import { megabytes } from '@/lib/databases'
    import { router } from '@inertiajs/svelte'

    let { engine, serverName, href }: { engine: EngineSettings; serverName: string; href: string } = $props()

    const memoryNow = $derived(engine.memory_mb)
    const connectionsNow = $derived(engine.max_connections)
    let memory = $derived<number | null>(memoryNow)
    let connections = $derived<number | null>(connectionsNow)
    let asking = $state(false)
    let saving = $state(false)
    let errors = $state<Record<string, string>>({})

    const changed = $derived(memory !== memoryNow || connections !== connectionsNow)

    function save() {
        router.put(
            href,
            { memory_mb: memory, max_connections: connections },
            {
                preserveScroll: true,
                onStart: () => (saving = true),
                onSuccess: () => (errors = {}),
                onError: (failed: Record<string, string>) => (errors = failed),
                onFinish: () => ((saving = false), (asking = false))
            }
        )
    }

    function submit(event: SubmitEvent) {
        event.preventDefault()

        if (engine.restarts) {
            asking = true
        } else {
            save()
        }
    }
</script>

<div class="rounded-xl border border-border bg-card px-5.5 py-5" data-testid="engine-card">
    <h3 class="type-h3 m-0 mb-1">Memory and connections</h3>
    <p class="m-0 text-[12.5px] text-muted-foreground">
        Every {engine.name} database on {serverName} shares these.
    </p>

    {#if engine.error && !engine.changing}
        <p class="tint-destructive m-0 mt-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="alert">
            {engine.error}
        </p>
    {:else if engine.changing}
        <p class="tint-primary m-0 mt-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="status">
            {engine.restarts
                ? `${engine.name} is restarting with the new settings.`
                : `${engine.name} is taking the new settings.`} If a backup is running, Coresmith waits for it first.
        </p>
    {/if}

    {#if engine.can_change}
        <form class="mt-4 flex flex-col gap-4" onsubmit={submit}>
            <div class="flex flex-col gap-1.5">
                <Label for="engine-memory">Memory</Label>
                <div class="flex flex-wrap items-center gap-2">
                    <Input
                        id="engine-memory"
                        type="number"
                        inputmode="numeric"
                        min={engine.smallest_mb}
                        max={engine.largest_mb}
                        step={engine.step_mb}
                        bind:value={memory}
                        disabled={engine.changing || engine.upgrading}
                        class="w-32"
                        aria-describedby="engine-memory-hint"
                        aria-invalid={errors.memory_mb ? 'true' : undefined}
                    />
                    <span class="text-[13px] text-muted-foreground">MB</span>
                    {#if memory !== engine.suggested_mb && !engine.changing && !engine.upgrading}
                        <Button
                            variant="outline"
                            size="sm"
                            type="button"
                            onclick={() => (memory = engine.suggested_mb)}
                        >
                            Use {megabytes(engine.suggested_mb)}
                        </Button>
                    {/if}
                </div>
                <p id="engine-memory-hint" class="m-0 text-[12px] text-muted-foreground">
                    How much of its data {engine.name} keeps in memory, so it reads less from disk. Coresmith suggests {megabytes(
                        engine.suggested_mb
                    )} for {serverName}. The most is {megabytes(engine.largest_mb)}.
                </p>
                <FieldError message={errors.memory_mb} />
            </div>

            <div class="flex flex-col gap-1.5">
                <Label for="engine-connections">Connections</Label>
                <Input
                    id="engine-connections"
                    type="number"
                    inputmode="numeric"
                    min={engine.fewest}
                    max={engine.most}
                    bind:value={connections}
                    disabled={engine.changing || engine.upgrading}
                    class="w-32"
                    aria-describedby="engine-connections-hint"
                    aria-invalid={errors.max_connections ? 'true' : undefined}
                />
                <p id="engine-connections-hint" class="m-0 text-[12px] text-muted-foreground">
                    How many can be open at once, across every app on {serverName}. Each one takes some memory. The most
                    is {engine.most}.{engine.pooling ? ` Connection pooling needs at least ${engine.fewest}.` : ''}
                </p>
                <FieldError message={errors.max_connections} />
            </div>

            <div>
                <Button type="submit" size="sm" disabled={!changed || saving || engine.changing || engine.upgrading}>
                    Save
                </Button>
            </div>
        </form>
    {:else}
        <p class="m-0 mt-3 text-[12.5px] text-muted-foreground">
            {engine.name} keeps up to {megabytes(memoryNow)} of data in memory and takes
            {connectionsNow} connections at once. Owners, Admins and whoever added {serverName}
            can change that.
        </p>
    {/if}
</div>

<Dialog.Root bind:open={asking}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>
                Restart {engine.name} on
                <span class="inline-block max-w-full wrap-break-word">{serverName}?</span>
            </Dialog.Title>
            <Dialog.Description>
                It takes a few seconds. Until it's back, apps can't reach their {engine.name} databases and visitors may see
                errors.
            </Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" type="button" onclick={() => (asking = false)}>Cancel</Button>
            <Button type="button" disabled={saving} onclick={save}>Save and restart</Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
