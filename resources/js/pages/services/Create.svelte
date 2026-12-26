<script module lang="ts">
    export const layout = { detail: true }
</script>

<script lang="ts">
    import AppHead from '@/components/AppHead.svelte'
    import BackLink from '@/components/BackLink.svelte'
    import FieldError from '@/components/FieldError.svelte'
    import PasswordInput from '@/components/PasswordInput.svelte'
    import PlanNote from '@/components/settings/PlanNote.svelte'
    import { Button } from '@/components/ui/button'
    import { Checkbox } from '@/components/ui/checkbox'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import { NativeSelect } from '@/components/ui/native-select'
    import * as RadioGroup from '@/components/ui/radio-group'
    import { Textarea } from '@/components/ui/textarea'
    import type { LocalNetwork, MemoryOption, ServiceKind } from '@/lib/services'
    import { networkNote } from '@/lib/services'
    import { cn } from '@/lib/utils'
    import { Form } from '@inertiajs/svelte'
    import { ChevronRight } from '@lucide/svelte'
    import { untrack } from 'svelte'

    let {
        server,
        kinds,
        memory,
        local_network,
        plan_note = null,
        ready
    }: {
        server: { id: string; name: string; href: string }
        kinds: ServiceKind[]
        memory: MemoryOption[]
        local_network: LocalNetwork
        plan_note?: string | null
        ready: boolean
    } = $props()

    const ABOUT: Record<string, string> = {
        command: "A bot, a worker or a script. Anything you'd start from a terminal.",
        amp: 'Start Amp threads on this server from ampcode.com or the Amp apps.',
        'claude-code':
            'Work with Claude Code on this server from claude.ai or the Claude app. Needs a Claude subscription.'
    }

    const KEEPS = $derived([
        ['A user of its own', "no root, and it can't read other apps or services"],
        ['A home folder that stays', 'through restarts, new settings and reboots'],
        ['A memory limit', "so it can't take the rest of the server down"],
        ['The runtimes on this server', 'the newest of each, ready to use'],
        ...(local_network.holds === false
            ? []
            : [['No way into your local network', 'it reaches the internet, not other machines nearby']])
    ])

    let kind = $state(untrack(() => kinds[0]?.value ?? 'command'))
    let limit = $state(untrack(() => String(kinds[0]?.memory_mb ?? '')))
    let allowed = $state(false)
    let more = $state(false)

    const chosen = $derived(kinds.find((option) => option.value === kind) ?? kinds[0])
    const agent = $derived(chosen.command !== null)

    function choose(value: string) {
        kind = value
        limit = String(kinds.find((option) => option.value === value)?.memory_mb ?? limit)
    }
</script>

<AppHead title="Add a service" />

<BackLink href={server.href} label={server.name} />

<h1 class="type-h1 m-0 mb-1.5">Add a service</h1>
<p class="type-body-sm mb-7 max-w-[68ch] text-muted-foreground">
    A program Coresmith keeps running on <span class="font-mono text-[13px]">{server.name}</span>. It starts again if it
    stops, and after a reboot.
</p>

<div class="grid grid-cols-[1.25fr_1fr] items-start gap-4 max-[900px]:grid-cols-1">
    <div class="rounded-xl border border-border bg-card p-6 max-sm:p-4">
        {#if !ready}
            <p class="m-0 text-[14px]" data-testid="service-needs-server">
                <span class="font-mono text-[13px]">{server.name}</span> isn't set up yet. Add services once it's ready.
            </p>
        {:else}
            <Form method="post" action={route('servers.services.store', server.id)} data-testid="service-form">
                {#snippet children({ errors, processing })}
                    {const opened = $derived(more || Boolean(errors.folder || errors.variables))}
                    <div class="flex flex-col gap-5">
                        <fieldset class="m-0 border-0 p-0">
                            <legend class="mb-2 p-0 text-[13px] font-medium">What should it run?</legend>
                            <input type="hidden" name="kind" value={kind} />
                            <RadioGroup.Root
                                value={kind}
                                onValueChange={choose}
                                aria-label="What should it run?"
                                class="gap-2"
                            >
                                {#each kinds as option (option.value)}
                                    <label
                                        class={cn(
                                            'flex items-start gap-3 rounded-md border px-3.5 py-3',
                                            option.included ? 'cursor-pointer hover:bg-muted' : 'cursor-not-allowed',
                                            kind === option.value ? 'option-selected' : 'border-border'
                                        )}
                                        data-testid="service-kind-{option.value}"
                                    >
                                        <RadioGroup.Item
                                            value={option.value}
                                            disabled={!option.included}
                                            class="mt-0.5"
                                            aria-labelledby="kind-{option.value}"
                                            aria-describedby="kind-{option.value}-about"
                                        />
                                        <span class="flex min-w-0 flex-col gap-0.5">
                                            <span
                                                id="kind-{option.value}"
                                                class={cn(
                                                    'text-[13.5px] font-medium',
                                                    !option.included && 'text-muted-foreground'
                                                )}
                                            >
                                                {option.label}
                                            </span>
                                            <span
                                                id="kind-{option.value}-about"
                                                class="text-[12.5px] text-muted-foreground"
                                            >
                                                {ABOUT[option.value]}
                                            </span>
                                        </span>
                                    </label>
                                {/each}
                            </RadioGroup.Root>
                            {#if plan_note}
                                <div class="mt-2"><PlanNote note={plan_note} /></div>
                            {/if}
                            <FieldError message={errors.kind} />
                        </fieldset>

                        <div>
                            <Label for="name" class="mb-1.5">Name</Label>
                            <Input
                                id="name"
                                name="name"
                                required
                                maxlength={60}
                                autocomplete="off"
                                aria-invalid={errors.name ? true : undefined}
                                aria-describedby="name-hint"
                            />
                            <p id="name-hint" class="m-0 mt-1.5 text-[12.5px] text-muted-foreground">
                                {kind === 'amp'
                                    ? 'Amp lists the runner under this name.'
                                    : kind === 'claude-code'
                                      ? 'Claude lists the session under this name.'
                                      : 'What you call it in Coresmith.'}
                            </p>
                            <FieldError message={errors.name} />
                        </div>

                        {#if !agent}
                            <div>
                                <Label for="command" class="mb-1.5">Command</Label>
                                <Textarea
                                    id="command"
                                    name="command"
                                    required
                                    rows={3}
                                    spellcheck={false}
                                    class="font-mono text-[13px]"
                                    placeholder="node bot.js"
                                    aria-invalid={errors.command ? true : undefined}
                                    aria-describedby="command-hint"
                                />
                                <p id="command-hint" class="m-0 mt-1.5 text-[12.5px] text-muted-foreground">
                                    Runs in bash and has to stay in the foreground. After you add it, open a terminal as
                                    the service to put its files in place.
                                </p>
                                <FieldError message={errors.command} />
                            </div>
                        {/if}

                        {#if chosen.token}
                            <div>
                                <Label for="token" class="mb-1.5">Amp access token, optional</Label>
                                <PasswordInput
                                    id="token"
                                    name="token"
                                    autocomplete="off"
                                    aria-invalid={errors.token ? true : undefined}
                                    aria-describedby="token-hint"
                                />
                                <p id="token-hint" class="m-0 mt-1.5 text-[12.5px] text-muted-foreground">
                                    Make one at ampcode.com, under Settings, Security, and the runner starts by itself.
                                    Leave it empty to sign in from a terminal once Amp is installed.
                                </p>
                                <FieldError message={errors.token} />
                            </div>
                        {/if}

                        <div>
                            <Label for="memory_mb" class="mb-1.5">Memory limit</Label>
                            <NativeSelect
                                id="memory_mb"
                                name="memory_mb"
                                bind:value={limit}
                                options={memory}
                                aria-invalid={errors.memory_mb ? true : undefined}
                                aria-describedby="memory-hint"
                            />
                            <p id="memory-hint" class="m-0 mt-1.5 text-[12.5px] text-muted-foreground">
                                {agent
                                    ? 'Covers the agent and everything it starts, such as builds and tests.'
                                    : 'It starts again if it goes over.'}
                            </p>
                            <FieldError message={errors.memory_mb} />
                        </div>

                        <div>
                            <button
                                type="button"
                                class="focus-ring inline-flex min-h-8 cursor-pointer items-center gap-1 rounded-md bg-transparent p-0 text-[13px] font-medium max-sm:min-h-11"
                                aria-expanded={opened}
                                aria-controls="service-more"
                                onclick={() => (more = !opened)}
                            >
                                <ChevronRight
                                    class={cn(
                                        'size-3.5 transition-transform duration-150 motion-reduce:transition-none',
                                        opened && 'rotate-90'
                                    )}
                                    aria-hidden="true"
                                />
                                Folder, variables and network
                            </button>
                            <div id="service-more" hidden={!opened} class={cn('mt-4 flex-col gap-5', opened && 'flex')}>
                                <div>
                                    <Label for="folder" class="mb-1.5">Folder</Label>
                                    <Input
                                        id="folder"
                                        name="folder"
                                        autocomplete="off"
                                        spellcheck={false}
                                        class="font-mono text-[13px]"
                                        placeholder={agent ? 'code' : ''}
                                        aria-invalid={errors.folder ? true : undefined}
                                        aria-describedby="folder-hint"
                                    />
                                    <p id="folder-hint" class="m-0 mt-1.5 text-[12.5px] text-muted-foreground">
                                        Where it starts, inside its home folder. {agent
                                            ? 'Put your repositories here.'
                                            : 'Leave it empty to start in the home folder itself.'}
                                    </p>
                                    <FieldError message={errors.folder} />
                                </div>
                                <div>
                                    <Label for="variables" class="mb-1.5">Variables</Label>
                                    <Textarea
                                        id="variables"
                                        name="variables"
                                        rows={4}
                                        spellcheck={false}
                                        class="font-mono text-[13px]"
                                        placeholder="API_KEY=…"
                                        aria-invalid={errors.variables ? true : undefined}
                                        aria-describedby="variables-hint"
                                    />
                                    <p id="variables-hint" class="m-0 mt-1.5 text-[12.5px] text-muted-foreground">
                                        One KEY=value on each line. They're stored encrypted.
                                    </p>
                                    <FieldError message={errors.variables} />
                                </div>
                                <div class="flex items-start gap-3" data-testid="service-local-network">
                                    <input type="hidden" name="local_network" value={allowed ? 1 : 0} />
                                    <Checkbox
                                        id="local_network"
                                        bind:checked={allowed}
                                        disabled={!local_network.can_change || local_network.holds === false}
                                        class="mt-0.5"
                                        aria-describedby="local-network-hint"
                                    />
                                    <div class="min-w-0">
                                        <Label for="local_network">Let it reach the local network</Label>
                                        <p id="local-network-hint" class="m-0 mt-1 text-[12.5px] text-muted-foreground">
                                            {networkNote(server.name, local_network)}
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <Button type="submit" class="w-full" disabled={processing}>Add the service</Button>
                    </div>
                {/snippet}
            </Form>
        {/if}
    </div>

    <div class="rounded-xl border border-border bg-card p-6 max-sm:p-4">
        <h2 class="type-h3 m-0 mb-1">What it gets</h2>
        <p class="mb-4 text-[12.5px] text-muted-foreground">The same for every service.</p>
        <ol class="m-0 flex list-none flex-col gap-0.5 p-0">
            {#each KEEPS as [name, about], index (name)}
                <li class="flex items-baseline gap-3 py-1.75">
                    <span class="w-4 flex-none font-mono text-[12px] text-primary-strong">{index + 1}</span>
                    <span class="text-[13.5px]">
                        <span class="font-medium">{name}</span><span class="text-muted-foreground">{`, ${about}`}</span>
                    </span>
                </li>
            {/each}
        </ol>
    </div>
</div>
