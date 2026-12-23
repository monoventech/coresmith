// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

let message = $state('')
let timers: ReturnType<typeof setTimeout>[] = []

export function announcement(): string {
    return message
}

export function announce(text: string): void {
    timers.forEach(clearTimeout)
    message = ''
    timers = [setTimeout(() => (message = text), 150), setTimeout(() => (message = ''), 3150)]
}
