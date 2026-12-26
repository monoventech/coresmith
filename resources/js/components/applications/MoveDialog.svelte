<script lang="ts">
    import FieldError from '@/components/FieldError.svelte'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import * as RadioGroup from '@/components/ui/radio-group'
    import { Spinner } from '@/components/ui/spinner'
    import type { MovePreview } from '@/lib/app-moves'
    import { cn } from '@/lib/utils'
    import { router } from '@inertiajs/svelte'
    import { TriangleAlert } from '@lucide/svelte'
    import { untrack } from 'svelte'

    let {
        open = $bindable(false),
        name,
        from,
        href
    }: { open: boolean; name: string; from: string; href: string } = $props()

    const HEADERS = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }

    let preview = $state<MovePreview | null>(null)
    let loading = $state(false)
    let failed = $state(false)
    let picked = $state('')
    let working = $state(false)
    let error = $state<string | null>(null)

    const target = $derived(preview?.servers.find((server) => server.id === picked && server.usable) ?? null)
    const blocked = $derived(preview?.refusal ?? preview?.data ?? null)
    const movable = $derived(preview !== null && blocked === null && preview.servers.some((server) => server.usable))

    $effect(() => {
        if (open) {
            untrack(() => void load())
        }
    })

    async function load() {
        loading = true
        failed = false
        error = null
        picked = ''

        try {
            const response = await fetch(href, { headers: HEADERS, credentials: 'same-origin' })

            if (!response.ok) {
                failed = true

                return
            }

            const body = (await response.json()) as MovePreview
            const usable = body.servers.filter((server) => server.usable)

            preview = body
            picked = usable.length === 1 && body.refusal === null && body.data === null ? usable[0].id : ''
        } catch {
            failed = true
        } finally {
            loading = false
        }
    }

    function move(event: SubmitEvent) {
        event.preventDefault()

        if (target === null) {
            error = `Pick the server ${name} moves to.`

            return
        }

        working = true
        router.post(
            href,
            { server: target.id },
            {
                preserveScroll: 'errors',
                preserveState: 'errors',
                onError: (errors) => (error = errors.server ?? "Coresmith couldn't start the move. Try again."),
                onSuccess: () => (open = false),
                onFinish: () => (working = false)
            }
        )
    }
</script>

<Dialog.Root bind:open>
    <Dialog.Content class="sm:max-w-136" data-testid="move-dialog">
        <form onsubmit={move} novalidate>
            <Dialog.Header>
                <Dialog.Title>Move {name} to another server</Dialog.Title>
                <Dialog.Description>
                    {#if preview === null || loading}
                        Coresmith checks what {name} keeps on {from} first.
                    {:else if blocked}
                        Coresmith checked what {name} keeps on {from}.
                    {:else if preview.check.away && preview.deployed}
                        Coresmith deploys {preview.commit ? `commit ${preview.commit}` : 'the live release'} on the server
                        you pick.
                    {:else if preview.copies.length > 0 && !preview.deployed}
                        Coresmith copies {name}'s data to the server you pick. {name} hasn't been deployed yet, so nothing
                        goes offline.
                    {:else if preview.copies.length > 0}
                        Coresmith copies {name}'s data and deploys {preview.commit
                            ? `commit ${preview.commit}`
                            : 'the live release'} on the server you pick. Visitors see the maintenance page on {from} meanwhile.
                    {:else if !preview.deployed}
                        {name} hasn't been deployed yet, so it moves at once.
                    {:else}
                        Coresmith deploys {preview.commit ? `commit ${preview.commit}` : 'the live release'} on the server
                        you pick. Visitors keep reaching {name} on {from} until it's live there.
                    {/if}
                </Dialog.Description>
            </Dialog.Header>

            <div class="mt-4 flex flex-col gap-4">
                {#if loading}
                    <p class="m-0 flex items-center gap-2 text-[13px] text-muted-foreground" role="status">
                        <Spinner role="presentation" aria-hidden="true" />
                        Checking what {name} keeps on {from}…
                    </p>
                {:else if failed || preview === null}
                    <div class="flex flex-wrap items-center gap-3 text-[13px]" role="alert">
                        <span class="min-w-0 flex-1">Coresmith couldn't load the servers {name} can move to.</span>
                        <Button type="button" variant="outline" size="sm" class="max-sm:h-11" onclick={load}>
                            Try again
                        </Button>
                    </div>
                {:else if preview.refusal}
                    <div
                        class="tint-warning flex items-start gap-2.5 rounded-xl border px-3.5 py-3 text-[13px]"
                        data-testid="move-refusal"
                    >
                        <TriangleAlert class="mt-0.5 size-4 shrink-0 text-warning" aria-hidden="true" />
                        <span>{preview.refusal}</span>
                    </div>
                {:else if preview.data}
                    <div
                        class="tint-warning flex items-start gap-2.5 rounded-xl border px-3.5 py-3 text-[13px]"
                        data-testid="move-data"
                    >
                        <TriangleAlert class="mt-0.5 size-4 shrink-0 text-warning" aria-hidden="true" />
                        <span>{preview.data}</span>
                    </div>
                {:else}
                    <div>
                        <p id="move-target-label" class="m-0 mb-2 text-[13px] font-medium">Move it to</p>
                        {#if preview.servers.length === 0}
                            <p class="m-0 text-[13px] text-muted-foreground" data-testid="move-no-servers">
                                No other server in this team can take {name}. Add a server first.
                            </p>
                        {:else}
                            <RadioGroup.Root
                                value={picked}
                                onValueChange={(value) => {
                                    picked = value
                                    error = null
                                }}
                                aria-labelledby="move-target-label"
                                class="max-h-64 gap-2 overflow-y-auto p-0.5"
                            >
                                {#each preview.servers as server (server.id)}
                                    <label
                                        class={cn(
                                            'flex min-h-11 items-start gap-3 rounded-xl border px-3.5 py-3',
                                            server.usable ? 'cursor-pointer hover:bg-muted' : 'cursor-not-allowed',
                                            picked === server.id ? 'option-selected' : 'border-border'
                                        )}
                                        data-testid="move-target"
                                    >
                                        <RadioGroup.Item
                                            value={server.id}
                                            disabled={!server.usable}
                                            aria-labelledby={`move-target-${server.id}`}
                                            aria-describedby={server.reason || server.note
                                                ? `move-target-${server.id}-detail`
                                                : undefined}
                                            class="mt-0.5"
                                        />
                                        <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                                            <span
                                                id={`move-target-${server.id}`}
                                                class={cn(
                                                    'font-mono text-[13px] font-medium break-all',
                                                    !server.usable && 'text-muted-foreground'
                                                )}
                                            >
                                                {server.name}
                                            </span>
                                            {#if server.reason || server.note}
                                                <span
                                                    id={`move-target-${server.id}-detail`}
                                                    class={cn(
                                                        'text-[12.5px]',
                                                        server.reason ? 'text-muted-foreground' : 'text-warning-strong'
                                                    )}
                                                >
                                                    {server.reason ?? server.note}
                                                </span>
                                            {/if}
                                        </span>
                                    </label>
                                {/each}
                            </RadioGroup.Root>
                        {/if}
                        <FieldError message={error} />
                    </div>

                    {#if preview.copies.length > 0}
                        <div>
                            <p class="m-0 mb-1.5 text-[13px] font-medium">
                                {preview.check.away ? 'Its data' : 'What Coresmith copies'}
                            </p>
                            <ul class="m-0 flex list-disc flex-col gap-1 pl-5 text-[12.5px]" data-testid="move-copies">
                                {#each preview.copies as line (line)}
                                    <li>{line}</li>
                                {/each}
                            </ul>
                        </div>
                    {/if}

                    {#each preview.stays as line (line)}
                        <p class="m-0 text-[12.5px] text-muted-foreground" data-testid="move-stays">{line}</p>
                    {/each}

                    {#if !preview.check.read && preview.check.error}
                        <p class="m-0 text-[12.5px] text-muted-foreground" data-testid="move-unchecked">
                            {preview.check.error}
                        </p>
                    {/if}

                    {#if preview.domains.length > 0}
                        <div>
                            <p class="m-0 mb-1.5 text-[13px] font-medium">Domains</p>
                            <ul class="m-0 flex list-none flex-col gap-1.5 p-0" data-testid="move-domains">
                                {#each preview.domains as domain (domain.host)}
                                    <li class="text-[12.5px]">
                                        <span class="font-mono break-all">{domain.host}</span>
                                        <span class="text-muted-foreground">
                                            · {domain.coresmith
                                                ? 'Coresmith moves its DNS record.'
                                                : 'Point it at the new server after the move. The Domains card shows the record.'}
                                        </span>
                                    </li>
                                {/each}
                            </ul>
                        </div>
                    {/if}

                    {#if preview.deployed}
                        <p class="m-0 text-[12.5px] text-muted-foreground">
                            Deploy history stays. Releases built on {from} can't be rolled back to on the new server, but
                            you can deploy their commits again.
                        </p>
                    {/if}
                {/if}
            </div>

            <Dialog.Footer class="mt-6">
                <Button type="button" variant="ghost" onclick={() => (open = false)}>
                    {movable ? 'Cancel' : 'Close'}
                </Button>
                {#if movable}
                    <Button type="submit" disabled={working || target === null}>
                        {target ? `Move to ${target.name}` : 'Move'}
                    </Button>
                {/if}
            </Dialog.Footer>
        </form>
    </Dialog.Content>
</Dialog.Root>
