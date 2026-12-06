// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

export type DiffLine = { kind: 'same' | 'added' | 'removed'; text: string }

function lines(text: string): string[] {
    return text === '' ? [] : text.replace(/\n$/, '').split('\n')
}

export function lineDiff(before: string, after: string): DiffLine[] {
    const a = lines(before)
    const b = lines(after)
    const common = Array.from({ length: a.length + 1 }, () => new Array<number>(b.length + 1).fill(0))

    for (let i = a.length - 1; i >= 0; i--) {
        for (let j = b.length - 1; j >= 0; j--) {
            common[i][j] = a[i] === b[j] ? common[i + 1][j + 1] + 1 : Math.max(common[i + 1][j], common[i][j + 1])
        }
    }

    const diff: DiffLine[] = []
    let i = 0
    let j = 0

    while (i < a.length && j < b.length) {
        if (a[i] === b[j]) {
            diff.push({ kind: 'same', text: a[i] })
            i++
            j++
        } else if (common[i + 1][j] >= common[i][j + 1]) {
            diff.push({ kind: 'removed', text: a[i] })
            i++
        } else {
            diff.push({ kind: 'added', text: b[j] })
            j++
        }
    }

    for (; i < a.length; i++) {
        diff.push({ kind: 'removed', text: a[i] })
    }

    for (; j < b.length; j++) {
        diff.push({ kind: 'added', text: b[j] })
    }

    return diff
}
