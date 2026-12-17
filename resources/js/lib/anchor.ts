// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import { router } from '@inertiajs/svelte'

export function openAtAnchor() {
    const asked = window.location.hash.slice(1)
    const [load] = performance.getEntriesByType('navigation') as PerformanceNavigationTiming[]

    if (asked === '' || load?.type !== 'navigate') {
        return
    }

    const stop = router.on('navigate', () => {
        stop()
        requestAnimationFrame(() => document.getElementById(asked)?.scrollIntoView())
    })
}
