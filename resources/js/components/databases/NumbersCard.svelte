<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import TrendChart from '@/components/databases/TrendChart.svelte'
    import { Button } from '@/components/ui/button'
    import type { DatabaseNumbers, NumberName } from '@/lib/numbers'
    import { fileSize, fromMemory, growth, readings, rows, shown, trimmed, valuesOf } from '@/lib/numbers'
    import { cn } from '@/lib/utils'

    let {
        numbers,
        type,
        serverName,
        canRaise = false
    }: {
        numbers: DatabaseNumbers
        type: string
        serverName: string
        canRaise?: boolean
    } = $props()

    const RANGES = [
        { key: 'day', label: '24 hours', row: 3600 },
        { key: 'week', label: '7 days', row: 86_400 }
    ] as const
    const ENOUGH_FROM_MEMORY = 90
    const ENOUGH_READINGS = 12

    let range = $state<'day' | 'week'>('day')
    let picked = $state<number | null>(null)
    let table = $state(false)

    const month = new Intl.DateTimeFormat('en-GB', { month: 'short' })
    const clock = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit' })
    const day = (moment: Date) => `${month.format(moment)} ${moment.getDate()}`

    const chosen = $derived(RANGES.find((each) => each.key === range) ?? RANGES[0])
    const current = $derived(trimmed(numbers[range]))
    const slots = $derived(current.values.bytes.length)
    const moment = (slot: number) => new Date((current.from + slot * current.step) * 1000)
    const said = (at: Date) => `${day(at)}, ${clock.format(at)}`
    const starts = $derived(range === 'day' ? clock.format(moment(0)) : day(moment(0)))
    const enough = $derived(readings(numbers.week) > 1 || readings(numbers.day) > 1)
    const redis = $derived(type === 'redis')
    const charts = $derived<{ name: NumberName; label: string }[]>(
        redis
            ? [
                  { name: 'bytes', label: 'Memory' },
                  { name: 'keys', label: 'Keys' },
                  { name: 'per_second', label: 'Commands a second' },
                  { name: 'from_memory', label: 'Hit rate' }
              ]
            : [
                  { name: 'bytes', label: 'Size' },
                  { name: 'connections', label: 'Connections' },
                  { name: 'per_second', label: type === 'postgresql' ? 'Transactions a second' : 'Queries a second' },
                  { name: 'from_memory', label: 'Reads from memory' }
              ]
    )
    const grown = $derived(growth(current.values.bytes))
    const grew = $derived(
        redis || grown === null
            ? null
            : grown === 0
              ? 'No change'
              : `${grown > 0 ? 'Grew' : 'Shrank'} ${fileSize(Math.abs(grown))}`
    )
    const series = $derived(
        Object.fromEntries(charts.map((chart) => [chart.name, valuesOf(current, chart.name)])) as Record<
            NumberName,
            (number | null)[]
        >
    )
    const share = $derived(fromMemory(current.values.hits, current.values.misses))
    const short = $derived(
        !redis &&
            share !== null &&
            share < ENOUGH_FROM_MEMORY &&
            series.from_memory.filter((value) => value !== null).length >= ENOUGH_READINGS
    )
    const notes = $derived(
        [
            numbers.shared ? `Every app on ${serverName} shares this Redis, so these cover all of them.` : null,
            numbers.whole_engine
                ? `Queries and reads from memory cover every database in ${numbers.engine} on ${serverName}.`
                : null,
            redis && !numbers.shared ? 'The hit rate is how often a key an app asked for was there.' : null,
            short
                ? `Fewer than ${ENOUGH_FROM_MEMORY}% of reads came from memory, so ${numbers.engine} often waits for the disk.${canRaise ? ' Give it more under Memory and connections.' : ''}`
                : null
        ].filter((note) => note !== null)
    )
    const reading = $derived(
        picked === null
            ? 'Now'
            : `${said(moment(picked))}: ${charts
                  .map((chart) => {
                      const value = series[chart.name][picked ?? 0]

                      return `${chart.label} ${value === null ? 'no reading' : shown(chart.name, value)}`
                  })
                  .join(', ')}`
    )

    function choose(key: 'day' | 'week') {
        range = key
        picked = null
    }

    function step(event: KeyboardEvent) {
        const last = slots - 1
        const from = picked ?? last
        const to = {
            ArrowLeft: from - 1,
            ArrowDown: from - 1,
            ArrowRight: from + 1,
            ArrowUp: from + 1,
            PageUp: from + 12,
            PageDown: from - 12,
            Home: 0,
            End: last
        }[event.key]

        if (to === undefined) {
            return
        }

        event.preventDefault()
        picked = Math.min(last, Math.max(0, to))
    }
</script>

<div class="@container rounded-xl border border-border bg-card px-5.5 py-5" data-testid="numbers-card">
    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
        <h3 class="type-h3 m-0">Over time</h3>
        {#if enough}
            <div class="flex items-center gap-3">
                <span
                    class={cn(
                        'focus-ring rounded-sm text-[12.5px] text-muted-foreground',
                        picked === null && 'opacity-0 focus-visible:opacity-100'
                    )}
                    role="slider"
                    tabindex="0"
                    aria-label="Moment"
                    aria-valuemin={0}
                    aria-valuemax={slots - 1}
                    aria-valuenow={picked ?? slots - 1}
                    aria-valuetext={reading}
                    title="Use the arrow keys to read another moment"
                    onkeydown={step}
                    onblur={() => (picked = null)}
                    data-testid="numbers-moment"
                >
                    {picked === null ? 'Now' : said(moment(picked))}
                </span>
                <div
                    role="group"
                    aria-label="How far back"
                    class="inline-flex overflow-hidden rounded-md border border-border"
                >
                    {#each RANGES as each, index (each.key)}
                        <button
                            type="button"
                            aria-pressed={range === each.key}
                            class={cn(
                                'focus-ring h-8 cursor-pointer px-3 text-[12.5px] font-medium whitespace-nowrap text-muted-foreground aria-pressed:bg-muted aria-pressed:text-foreground max-sm:h-11',
                                index > 0 && 'border-l border-border'
                            )}
                            onclick={() => choose(each.key)}
                        >
                            {each.label}
                        </button>
                    {/each}
                </div>
            </div>
        {/if}
    </div>

    {#if !enough}
        <p class="m-0 mt-1 text-[12.5px] text-muted-foreground" data-testid="numbers-waiting">
            Coresmith reads {numbers.engine} every 5 minutes. The first charts show here after two readings.
        </p>
    {:else}
        <div class="mt-4 grid grid-cols-2 gap-x-6 gap-y-5 max-sm:grid-cols-1 @3xl:grid-cols-4">
            {#each charts as chart (chart.name)}
                <TrendChart
                    name={chart.name}
                    label={chart.label}
                    values={series[chart.name]}
                    note={chart.name === 'bytes' ? grew : null}
                    {picked}
                    {starts}
                    onpick={(slot) => (picked = slot)}
                />
            {/each}
        </div>
        {#each notes as note (note)}
            <p class="m-0 mt-4 text-[12.5px] text-muted-foreground" data-testid="numbers-note">{note}</p>
        {/each}
        <div class="mt-3">
            <Button
                variant="ghost"
                size="sm"
                class="-ml-3"
                aria-expanded={table}
                aria-controls="numbers-table"
                onclick={() => (table = !table)}
            >
                {table ? 'Hide the table' : 'Show as a table'}
            </Button>
        </div>
        {#if table}
            <!-- svelte-ignore a11y_no_noninteractive_tabindex -->
            <div
                id="numbers-table"
                class="focus-ring mt-1 overflow-x-auto rounded-sm"
                role="region"
                aria-label="The numbers as a table"
                tabindex="0"
                data-testid="numbers-table"
            >
                <table class="w-full border-collapse text-[12.5px]">
                    <caption class="sr-only">{range === 'day' ? 'Hour by hour' : 'Day by day'}, newest first</caption>
                    <thead>
                        <tr class="text-left align-bottom text-muted-foreground">
                            <th scope="col" class="py-1.5 pr-3 font-normal">{range === 'day' ? 'Hour' : 'Day'}</th>
                            {#each charts as chart (chart.name)}
                                <th scope="col" class="py-1.5 pl-3 text-right font-normal max-sm:pl-2">
                                    {chart.label}
                                </th>
                            {/each}
                        </tr>
                    </thead>
                    <tbody>
                        {#each rows(current, chosen.row) as row (row.at)}
                            <tr class="border-t border-border">
                                <th scope="row" class="py-1.5 pr-3 text-left font-normal whitespace-nowrap">
                                    {(range === 'day' ? clock.format : day)(new Date(row.at * 1000))}
                                </th>
                                {#each charts as chart (chart.name)}
                                    {const value = $derived(row.values[chart.name])}
                                    <td class="py-1.5 pl-3 text-right whitespace-nowrap tabular-nums max-sm:pl-2">
                                        {value === null ? 'None' : shown(chart.name, value)}
                                    </td>
                                {/each}
                            </tr>
                        {/each}
                    </tbody>
                </table>
            </div>
        {/if}
    {/if}
</div>
