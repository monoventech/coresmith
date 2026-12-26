<script lang="ts">
    import FieldError from '@/components/FieldError.svelte'
    import { Button } from '@/components/ui/button'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import * as RadioGroup from '@/components/ui/radio-group'
    import type { RedisSettings } from '@/lib/databases'
    import { megabytes } from '@/lib/databases'
    import { cn } from '@/lib/utils'
    import { router } from '@inertiajs/svelte'
    import { untrack } from 'svelte'

    let {
        redis,
        serverName,
        href
    }: {
        redis: RedisSettings
        serverName: string
        href: string
    } = $props()

    let memory = $state<number | null>(untrack(() => redis.memory_mb))
    let role = $state(untrack(() => redis.role))
    let saving = $state(false)
    let errors = $state<Record<string, string>>({})

    const changed = $derived(memory !== redis.memory_mb || role !== redis.role)
    const share = $derived(
        redis.used_mb === null ? 0 : Math.min(100, Math.round((redis.used_mb / Math.max(1, redis.memory_mb)) * 100))
    )
    const current = $derived(redis.roles.find((option) => option.value === redis.role) ?? null)

    function save(event: SubmitEvent) {
        event.preventDefault()
        router.put(
            href,
            { memory_mb: memory, role },
            {
                preserveScroll: true,
                onStart: () => (saving = true),
                onSuccess: () => (errors = {}),
                onError: (failed: Record<string, string>) => (errors = failed),
                onFinish: () => (saving = false)
            }
        )
    }
</script>

<div class="rounded-xl border border-border bg-card px-5.5 py-5" data-testid="redis-memory">
    <h3 class="type-h3 m-0 mb-1">Memory</h3>
    <p class="mb-3 text-[12.5px] text-muted-foreground">
        How much memory this Redis may use on {serverName}, and what it drops when it's full.
    </p>

    <div class="mb-4" data-testid="redis-usage">
        {#if !redis.read}
            <p class="m-0 text-[12.5px] text-muted-foreground">Checking how much it uses.</p>
        {:else if redis.used_mb === null}
            <p class="m-0 text-[12.5px] text-muted-foreground">Coresmith couldn't read how much it uses right now.</p>
        {:else}
            <p class="m-0 text-[13px]">
                <span class="font-mono">{megabytes(redis.used_mb)}</span>
                <span class="text-muted-foreground">of {megabytes(redis.memory_mb)} used</span>
            </p>
            <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-muted" aria-hidden="true">
                <div
                    class={cn('h-full rounded-full', share >= 90 ? 'bg-destructive' : 'bg-primary')}
                    style={`width: ${share}%`}
                ></div>
            </div>
        {/if}
    </div>

    {#if redis.error}
        <p class="tint-destructive mb-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="alert">
            {redis.error}
        </p>
    {:else if !redis.applied}
        <p class="tint-primary mb-3 rounded-lg border px-3.5 py-2.5 text-[12.5px]" role="status">
            Not on {serverName} yet. Coresmith writes these settings there within a few minutes.
        </p>
    {/if}

    {#if redis.can_change}
        <form class="flex flex-col gap-4" onsubmit={save}>
            <div class="flex flex-col gap-1.5">
                <Label for="redis-memory-limit">Memory limit</Label>
                <div class="flex items-center gap-2">
                    <Input
                        id="redis-memory-limit"
                        type="number"
                        inputmode="numeric"
                        min={redis.smallest_mb}
                        max={redis.largest_mb}
                        bind:value={memory}
                        class="w-32"
                        aria-describedby="redis-memory-hint"
                        aria-invalid={errors.memory_mb ? 'true' : undefined}
                    />
                    <span class="text-[13px] text-muted-foreground">MB</span>
                </div>
                <p id="redis-memory-hint" class="m-0 text-[12px] text-muted-foreground">
                    Up to {megabytes(redis.largest_mb)} on {serverName}. A new Redis starts at {megabytes(
                        redis.default_mb
                    )}.
                </p>
                <FieldError message={errors.memory_mb} />
            </div>

            <div class="flex flex-col gap-1.5">
                <p id="redis-role-label" class="m-0 text-[13px] font-medium">What it holds</p>
                <RadioGroup.Root bind:value={role} aria-labelledby="redis-role-label" class="gap-2">
                    {#each redis.roles as option (option.value)}
                        <label
                            class={cn(
                                'flex cursor-pointer items-start gap-3 rounded-md border px-3.5 py-3 hover:bg-muted',
                                role === option.value ? 'option-selected' : 'border-border'
                            )}
                        >
                            <RadioGroup.Item
                                value={option.value}
                                class="mt-0.5"
                                aria-labelledby={`redis-role-${option.value}`}
                                aria-describedby={`redis-role-${option.value}-note`}
                            />
                            <span class="flex min-w-0 flex-col gap-0.5">
                                <span id={`redis-role-${option.value}`} class="text-[13.5px] font-medium">
                                    {option.label}
                                </span>
                                <span id={`redis-role-${option.value}-note`} class="text-[12px] text-muted-foreground">
                                    {option.description}
                                </span>
                            </span>
                        </label>
                    {/each}
                </RadioGroup.Root>
                <FieldError message={errors.role} />
            </div>

            <div>
                <Button type="submit" size="sm" disabled={(!changed && !redis.error) || saving}>Save</Button>
            </div>
        </form>
    {:else}
        <p class="m-0 text-[12.5px] text-muted-foreground">
            Up to <span class="font-mono">{megabytes(redis.memory_mb)}</span>, for {current?.label.toLowerCase() ??
                'cache, queues and sessions'}.
        </p>
    {/if}
</div>
