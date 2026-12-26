<script lang="ts">
    import FieldError from '@/components/FieldError.svelte'
    import { Button } from '@/components/ui/button'
    import { Checkbox } from '@/components/ui/checkbox'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import type { MoveAway } from '@/lib/moves'
    import { router } from '@inertiajs/svelte'

    let { away }: { away: MoveAway } = $props()

    let code = $state('')
    let handOver = $state(false)
    let working = $state(false)
    let error = $state<string | undefined>(undefined)
    let handOverError = $state<string | undefined>(undefined)

    const moving = $derived(away.moving)
    const machine = $derived(away.machine)

    function start(event: SubmitEvent) {
        event.preventDefault()
        error = undefined
        handOverError = undefined
        router.post(
            route('settings.moving.store'),
            { code: code.trim(), hand_over: machine !== null && handOver },
            {
                preserveScroll: true,
                onStart: () => (working = true),
                onFinish: () => (working = false),
                onSuccess: () => {
                    code = ''
                    handOver = false
                    window.location.assign(route('settings.moving.file'))
                },
                onError: (errors: Record<string, string>) => {
                    error = errors.code
                    handOverError = errors.hand_over
                }
            }
        )
    }

    function cancel() {
        error = undefined
        router.delete(route('settings.moving.destroy'), {
            preserveScroll: true,
            onStart: () => (working = true),
            onFinish: () => (working = false),
            onError: (errors: Record<string, string>) => (error = errors.move)
        })
    }
</script>

<div class="flex h-full flex-col rounded-xl border border-border bg-card px-5.5 py-5" data-testid="move-away-card">
    {#if moving}
        <h3 class="type-h3 m-0 mb-1">Moving to {moving.to}</h3>
        <p class="mb-3 text-[12.5px] text-muted-foreground">
            Since {moving.since}, Coresmith has stopped managing this team's servers, and they keep running. Upload the
            move file {moving.where} to finish, or cancel the move to keep the team here.
        </p>
        {#if machine}
            <p class="mb-3 text-[12.5px] text-muted-foreground" data-testid="move-away-remove">
                Once Coresmith Cloud has taken {machine} over, use Remove Coresmith in the danger zone below. Its apps keep
                running.
            </p>
        {/if}
        <FieldError message={error} />
        <div class="mt-auto flex flex-wrap gap-2.5 pt-3">
            {#if moving.file}
                <Button size="sm" href={moving.file} download>Download move file</Button>
            {/if}
            {#if moving.can_cancel}
                <Button variant="ghost" size="sm" disabled={working} onclick={cancel}>Cancel the move</Button>
            {/if}
        </div>
    {:else}
        <h3 class="type-h3 m-0 mb-1">Move this team to Coresmith Cloud</h3>
        <p class="mb-3 text-[12.5px] text-muted-foreground">
            Coresmith Cloud runs Coresmith for you. Bring this team's servers, apps, databases and services there
            without setting the servers up again. Their apps keep serving the whole time.
            {#if away.check_ins}
                Check-in links stay here, so add new ones there and put them on your machines.
            {/if}
        </p>
        <form class="mt-auto border-t border-border pt-3" onsubmit={start}>
            <Label for="move-away-code" class="mb-1.5">Move code</Label>
            <Input
                id="move-away-code"
                bind:value={code}
                required
                autocomplete="off"
                spellcheck="false"
                class="font-mono"
                aria-describedby="move-away-hint"
                aria-invalid={error ? true : undefined}
            />
            <p id="move-away-hint" class="mt-1.5 mb-0 text-[12px] text-muted-foreground">
                Create one in Coresmith Cloud, under Settings, General.
            </p>
            <FieldError message={error} />
            {#if machine}
                <div class="mt-2" data-testid="move-away-hand-over">
                    <div class="flex min-h-11 items-center gap-2.5">
                        <Checkbox
                            id="move-away-hand-over"
                            bind:checked={handOver}
                            aria-describedby="move-away-hand-over-hint"
                            aria-invalid={handOverError ? true : undefined}
                        />
                        <Label
                            for="move-away-hand-over"
                            class="flex min-h-11 flex-1 items-center text-[13px] font-normal"
                        >
                            Hand {machine} over to Coresmith Cloud
                        </Label>
                    </div>
                    <p id="move-away-hand-over-hint" class="m-0 -mt-1.5 pl-6.5 text-[12px] text-muted-foreground">
                        {machine} is the machine this Coresmith runs on. Coresmith Cloud signs in to it as root with a key,
                        from its own addresses only, so SSH must be open to them. It then manages {machine}'s SSH like
                        any server's and turns password logins off, so add your SSH key in Coresmith Cloud first.
                        Afterwards, remove this Coresmith from {machine}. Its apps keep running.
                    </p>
                    <div class="pl-6.5"><FieldError message={handOverError} /></div>
                </div>
            {/if}
            <div class="pt-3">
                <Button type="submit" variant="outline" size="sm" disabled={working}>Download move file</Button>
            </div>
        </form>
    {/if}
</div>
