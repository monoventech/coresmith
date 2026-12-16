// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

export type NumberName = 'bytes' | 'connections' | 'keys' | 'per_second' | 'from_memory'
export type NumbersRange = { from: number; step: number; values: Record<NumberName, (number | null)[]> }
export type DatabaseNumbers = {
    engine: string
    whole_engine: boolean
    shared: boolean
    day: NumbersRange
    week: NumbersRange
}
export type NumbersRow = { at: number; values: Record<NumberName, number | null> }

const NAMES: NumberName[] = ['bytes', 'connections', 'keys', 'per_second', 'from_memory']
const UNITS = ['B', 'KB', 'MB', 'GB', 'TB', 'PB']
const FEWEST_SLOTS = 12
const STEPS = [1, 2, 5, 10, 20, 50, 100, 200, 500, 1024]

const tenths = new Intl.NumberFormat('en-GB', { maximumFractionDigits: 1 })
const hundredths = new Intl.NumberFormat('en-GB', { maximumFractionDigits: 2 })

export function fileSize(bytes: number): string {
    let value = Math.abs(bytes)
    let unit = 0

    while (value / 1024 > 0.9 && unit < UNITS.length - 1) {
        value /= 1024
        unit++
    }

    return `${bytes < 0 ? '-' : ''}${tenths.format(value)}\u00a0${UNITS[unit]}`
}

export function shown(name: NumberName, value: number): string {
    switch (name) {
        case 'bytes':
            return fileSize(value)
        case 'per_second':
            return value < 10 ? hundredths.format(value) : tenths.format(value)
        case 'from_memory':
            return `${tenths.format(value)}%`
        default:
            return tenths.format(value)
    }
}

export function ceiling(name: NumberName, values: (number | null)[]): number {
    const most = Math.max(0, ...values.map((value) => value ?? 0))

    if (name === 'from_memory') {
        return 100
    }

    if (most === 0) {
        return 1
    }

    const base =
        name === 'bytes' ? 1024 ** Math.floor(Math.log(most) / Math.log(1024)) : 10 ** Math.floor(Math.log10(most))
    const step = STEPS.find((each) => each * base >= most) ?? 1024
    const least = name === 'connections' || name === 'keys' ? 5 : 0

    return Math.max(step * base, least)
}

export function trimmed(range: NumbersRange): NumbersRange {
    const slots = range.values.bytes.length
    const first = Array.from({ length: slots }, (_, slot) => slot).find((slot) =>
        NAMES.some((name) => range.values[name][slot] !== null)
    )
    const start = Math.max(0, Math.min(first ?? slots, slots - FEWEST_SLOTS))

    return {
        from: range.from + start * range.step,
        step: range.step,
        values: Object.fromEntries(NAMES.map((name) => [name, range.values[name].slice(start)])) as Record<
            NumberName,
            (number | null)[]
        >
    }
}

export function latest(values: (number | null)[]): number | null {
    return values.findLast((value) => value !== null) ?? null
}

export function readings(range: NumbersRange): number {
    return range.values.bytes.filter((_, slot) => NAMES.some((name) => range.values[name][slot] !== null)).length
}

export function growth(values: (number | null)[]): number | null {
    const known = values.filter((value) => value !== null)

    return known.length < 2 ? null : known[known.length - 1] - known[0]
}

export function average(values: (number | null)[]): number | null {
    const known = values.filter((value) => value !== null)

    return known.length === 0 ? null : known.reduce((sum, value) => sum + value, 0) / known.length
}

export function rows(range: NumbersRange, seconds: number): NumbersRow[] {
    const found = new Map<number, number[]>()

    range.values.bytes.forEach((_, slot) => {
        const moment = new Date((range.from + slot * range.step) * 1000)
        moment.setMinutes(0, 0, 0)

        if (seconds >= 86_400) {
            moment.setHours(0)
        }

        const at = moment.getTime() / 1000
        found.set(at, [...(found.get(at) ?? []), slot])
    })

    return [...found.entries()]
        .map(([at, slots]) => {
            const of = (name: NumberName) => slots.map((slot) => range.values[name][slot])
            const most = of('connections').filter((value) => value !== null)

            return {
                at,
                values: {
                    bytes: latest(of('bytes')),
                    connections: most.length === 0 ? null : Math.max(...most),
                    keys: latest(of('keys')),
                    per_second: average(of('per_second')),
                    from_memory: average(of('from_memory'))
                }
            }
        })
        .filter((row) => NAMES.some((name) => row.values[name] !== null))
        .reverse()
}
