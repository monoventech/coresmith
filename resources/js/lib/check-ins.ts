// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { EntityState } from '@/lib/fleet'
import type { Pages } from '@/lib/paging'

export type CheckInRow = { id: string; name: string; state: EntityState; last: string | null; waits: string }

export type CheckInSettingsRow = CheckInRow & {
    quiet_after_minutes: number
    only_creator: boolean
    creator: string | null
    link: string | null
}

export type CheckInSettings = {
    rows: CheckInSettingsRow[]
    pages: Pages
    waits: { value: string; label: string }[]
    can_add: boolean
    most: number
    opened: string | null
}

export type Watches = 'machine' | 'program' | 'job'

function pattern(program: string): string {
    const [first = '', ...rest] = program.trim().replace(/'/g, '.')
    const tail = rest.join('').replace(/[.*+?^${}()|[\]\\]/g, '\\$&')

    return /[\w/]/.test(first) ? `[${first}]${tail}` : `\\${first}${tail}`
}

export function cronLine(link: string, watches: Watches, program: string): string {
    const call = `curl -fsS -m 10 --retry 2 -o /dev/null ${link}`
    const line =
        watches === 'machine'
            ? `* * * * * ${call}`
            : watches === 'program'
              ? `* * * * * pgrep -f '${pattern(program || 'my-program')}' > /dev/null && ${call}`
              : `0 3 * * * ${program.trim() || '/path/to/your-job'} && ${call}`

    return line.replace(/%/g, '\\%')
}
