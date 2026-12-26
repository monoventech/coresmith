<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import type { NumberName } from '@/lib/numbers'
    import { ceiling, latest, shown } from '@/lib/numbers'

    let {
        name,
        label,
        note = null,
        values,
        picked,
        starts,
        onpick
    }: {
        name: NumberName
        label: string
        note?: string | null
        values: (number | null)[]
        picked: number | null
        starts: string
        onpick: (slot: number | null) => void
    } = $props()

    const WIDTH = 300
    const HEIGHT = 72

    const top = $derived(ceiling(name, values))
    const x = (slot: number) => (slot / Math.max(1, values.length - 1)) * WIDTH
    const y = (value: number) => HEIGHT - (value / top) * HEIGHT
    const runs = $derived.by(() => {
        const found: { slot: number; value: number }[][] = []

        values.forEach((value, slot) => {
            if (value === null) {
                return
            }

            const run = found.at(-1)

            if (run && slot - run[run.length - 1].slot <= 2) {
                run.push({ slot, value })
            } else {
                found.push([{ slot, value }])
            }
        })

        return found
    })
    const line = $derived(
        runs
            .map((run) =>
                (run.length === 1 ? [run[0], { ...run[0], slot: run[0].slot + 0.01 }] : run)
                    .map(
                        (point, index) => `${index ? 'L' : 'M'}${x(point.slot).toFixed(1)} ${y(point.value).toFixed(1)}`
                    )
                    .join('')
            )
            .join('')
    )
    const area = $derived(
        runs
            .filter((run) => run.length > 1)
            .map(
                (run) =>
                    `M${x(run[0].slot).toFixed(1)} ${HEIGHT}${run.map((point) => `L${x(point.slot).toFixed(1)} ${y(point.value).toFixed(1)}`).join('')}L${x(run[run.length - 1].slot).toFixed(1)} ${HEIGHT}Z`
            )
            .join('')
    )
    const value = $derived(picked === null ? latest(values) : values[picked])

    function point(event: PointerEvent & { currentTarget: HTMLElement }) {
        const box = event.currentTarget.getBoundingClientRect()
        const share = Math.min(1, Math.max(0, (event.clientX - box.left) / box.width))
        onpick(Math.round(share * (values.length - 1)))
    }
</script>

<div class="min-w-0" data-testid="trend-{name.replace('_', '-')}">
    <div class="flex items-baseline justify-between gap-3">
        <h4 class="m-0 min-w-0 truncate text-[12px] font-normal text-muted-foreground">{label}</h4>
        <span class="shrink-0 text-[13.5px] font-medium" data-testid="trend-value">
            {value === null ? 'No reading' : shown(name, value)}
        </span>
    </div>
    <span class="mt-1 block text-[11px] leading-4 text-muted-foreground" aria-hidden="true">{shown(name, top)}</span>
    <div
        class="relative h-18 touch-pan-y"
        role="presentation"
        onpointerdown={point}
        onpointermove={point}
        onpointerleave={() => onpick(null)}
    >
        <svg
            class="block size-full overflow-visible"
            viewBox="0 0 {WIDTH} {HEIGHT}"
            preserveAspectRatio="none"
            aria-hidden="true"
        >
            <path
                d="M0 0H{WIDTH}M0 {HEIGHT}H{WIDTH}"
                fill="none"
                stroke="var(--border)"
                vector-effect="non-scaling-stroke"
            />
            <path d={area} fill="var(--primary)" fill-opacity="0.1" />
            <path
                d={line}
                fill="none"
                stroke="var(--primary)"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
                vector-effect="non-scaling-stroke"
            />
        </svg>
        {#if picked !== null}
            <span
                class="pointer-events-none absolute inset-y-0 w-px bg-muted-foreground/50"
                style:left="{(x(picked) / WIDTH) * 100}%"
                aria-hidden="true"
            ></span>
            {#if values[picked] !== null}
                <span
                    class="pointer-events-none absolute size-2 -translate-x-1/2 -translate-y-1/2 rounded-full bg-primary ring-2 ring-card"
                    style:left="{(x(picked) / WIDTH) * 100}%"
                    style:top="{(y(values[picked]) / HEIGHT) * 100}%"
                    aria-hidden="true"
                    data-testid="trend-dot"
                ></span>
            {/if}
        {/if}
    </div>
    <div class="mt-1 flex justify-between gap-3 text-[11px] text-muted-foreground" aria-hidden="true">
        <span>{starts}</span>
        <span>Now</span>
    </div>
    {#if note}
        <p class="m-0 mt-0.5 text-[12px] text-muted-foreground">{note}</p>
    {/if}
</div>
