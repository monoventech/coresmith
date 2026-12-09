<script lang="ts">
    import FieldError from '@/components/FieldError.svelte'
    import { Badge } from '@/components/ui/badge'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Label } from '@/components/ui/label'
    import { NativeSelect } from '@/components/ui/native-select'
    import * as RadioGroup from '@/components/ui/radio-group'
    import type { RuntimeChoices, RuntimeOption } from '@/lib/runtimes'
    import { untrack } from 'svelte'

    let {
        runtime,
        error,
        value = null,
        detected = null
    }: { runtime: RuntimeChoices; error?: string; value?: string | null; detected?: string | null } = $props()

    const REPOSITORY = 'repository'
    const NEWEST = ''

    const pinned = untrack(() => value)
    const pinnedLine = untrack(() =>
        pinned === null
            ? null
            : (runtime.options.find((option) => pinned === option.line || pinned.startsWith(`${option.line}.`))?.line ??
              null)
    )

    let selected = $state(pinnedLine ?? REPOSITORY)
    let previous = pinnedLine ?? REPOSITORY
    let exact = $state(pinned !== null && pinned !== pinnedLine ? pinned : NEWEST)
    let acknowledged = $state(false)
    let pending = $state<RuntimeOption | null>(null)
    let group = $state<HTMLElement | null>(null)

    const line = $derived(runtime.options.find((option) => option.line === selected) ?? null)
    const releases = $derived.by(() => {
        if (line === null) {
            return []
        }

        const kept =
            pinned !== null && pinned !== line.line && line.line === pinnedLine && !line.versions.includes(pinned)
        const versions = kept ? [pinned, ...line.versions] : line.versions

        return [
            { value: NEWEST, label: `The newest (${line.version} today)` },
            ...versions.map((version) => ({ value: version, label: version }))
        ]
    })

    function changed(value: string) {
        acknowledged = false

        const option = runtime.options.find((candidate) => candidate.line === value)

        if (option?.status.state === 'eol') {
            pending = option

            return
        }

        previous = value
        exact = NEWEST
    }

    function keep() {
        acknowledged = true
        previous = selected
        exact = NEWEST
        pending = null
    }

    function revert() {
        selected = previous
        pending = null
    }

    function restoreFocus(event: Event) {
        event.preventDefault()
        group?.querySelector<HTMLElement>(`[data-value="${selected}"]`)?.focus()
    }
</script>

<div>
    <Label id="runtime-version-label" class="mb-1.5">{`${runtime.label} version`}</Label>
    <RadioGroup.Root
        bind:ref={group}
        bind:value={selected}
        onValueChange={changed}
        aria-labelledby="runtime-version-label"
        class="gap-0 overflow-hidden rounded-lg border border-border"
    >
        <label class="flex cursor-pointer items-center gap-3 border-b border-border px-3.5 py-2.5 hover:bg-muted">
            <RadioGroup.Item value={REPOSITORY} aria-labelledby="runtime-version-repository" />
            <span id="runtime-version-repository" class="flex min-w-0 flex-col">
                <span class="text-[13.5px] font-medium">From the repository</span>
                <span class="text-[12px] text-muted-foreground">{detected ?? runtime.sources}</span>
            </span>
        </label>
        {#each runtime.options as option (option.line)}
            <label
                class="flex cursor-pointer items-center gap-3 border-b border-border px-3.5 py-2.5 last:border-b-0 hover:bg-muted"
            >
                <RadioGroup.Item value={option.line} aria-labelledby={`runtime-version-${option.line}`} />
                <span
                    id={`runtime-version-${option.line}`}
                    class="flex min-w-0 flex-1 flex-wrap items-center gap-x-2.5 gap-y-1"
                >
                    <span class="font-mono text-[13px]">{option.version}</span>
                    {#if option.line === runtime.recommended}<span class="text-[12px] text-muted-foreground"
                            >recommended</span
                        >{/if}
                    {#if option.status.label}<Badge variant={option.status.tone}>{option.status.label}</Badge>{/if}
                </span>
            </label>
        {/each}
    </RadioGroup.Root>
    {#if line}
        <div class="mt-3">
            <Label for="runtime-version-release" class="mb-1.5">{`${runtime.label} ${line.line} release`}</Label>
            <NativeSelect
                id="runtime-version-release"
                bind:value={exact}
                options={releases}
                aria-describedby="runtime-version-release-help"
            />
            <p id="runtime-version-release-help" class="mt-1.5 text-[12px] text-muted-foreground">
                The newest moves up as releases come out. A release you pick stays until you change it.
            </p>
        </div>
    {/if}
    <p class="mt-1.5 text-[12px] text-muted-foreground">
        Used as long as the repository's own version files allow it. If they don't, the deploy stops and says why.
    </p>
    <input type="hidden" name="runtime_version" value={selected === REPOSITORY ? '' : exact || selected} />
    <input type="hidden" name="acknowledge_eol" value={acknowledged ? '1' : '0'} />
    <FieldError message={error} />
</div>

<Dialog.Root open={pending !== null} onOpenChange={(open) => !open && pending !== null && revert()}>
    <Dialog.Content onCloseAutoFocus={restoreFocus}>
        <Dialog.Header>
            <Dialog.Title>{`Use ${runtime.label} ${pending?.line ?? ''}?`}</Dialog.Title>
            <Dialog.Description>
                {`${runtime.label} ${pending?.line ?? ''} no longer gets security fixes, so known exploits stay open. It is your server, but a supported version is safer.`}
            </Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" onclick={revert}>Pick another version</Button>
            <Button onclick={keep}>{`Use ${runtime.label} ${pending?.line ?? ''}`}</Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>
