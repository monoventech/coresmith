<script lang="ts">
    import FieldError from '@/components/FieldError.svelte'
    import { Checkbox } from '@/components/ui/checkbox'
    import { Label } from '@/components/ui/label'
    import type { RestoreApp } from '@/lib/databases'

    let {
        id,
        apps,
        legend = 'Stop while it loads:',
        stop = $bindable([]),
        errors = {}
    }: {
        id: string
        apps: RestoreApp[]
        legend?: string
        stop: string[]
        errors?: Record<string, string>
    } = $props()

    const running = $derived(apps.filter((app) => app.running))

    function tick(app: string, on: boolean) {
        stop = on ? [...stop.filter((each) => each !== app), app] : stop.filter((each) => each !== app)
    }
</script>

{#if running.length > 0}
    <fieldset class="m-0 mt-4 border-0 p-0" data-testid="{id}-apps">
        <legend class="mb-1.5 p-0 text-[13px] font-medium">{legend}</legend>
        {#each running as app (app.id)}
            <div class="flex min-h-9 items-center gap-2.5">
                <Checkbox
                    id="{id}-stop-{app.id}"
                    checked={stop.includes(app.id)}
                    onCheckedChange={(on) => tick(app.id, on === true)}
                />
                <Label for="{id}-stop-{app.id}" class="font-mono text-[13px] font-normal">{app.name}</Label>
            </div>
        {/each}
        <p class="m-0 mt-1.5 text-[12.5px] text-muted-foreground">
            Visitors see the maintenance page and workers stop until it's done.
        </p>
        <FieldError message={Object.entries(errors).find(([key]) => key.startsWith('stop'))?.[1]} />
    </fieldset>
{/if}
