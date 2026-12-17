import { openAtAnchor } from '@/lib/anchor'
import { initializeFlashToast } from '@/lib/flash-toast'
import { pageLayout } from '@/lib/page-layout'
import { startSentry } from '@/lib/sentry'
import { initializeTheme } from '@/lib/theme.svelte'
import { refreshVisit } from '@/lib/visits'
import { createInertiaApp } from '@inertiajs/svelte'

void startSentry()

openAtAnchor()

createInertiaApp({
    layout: pageLayout,
    progress: {
        color: 'oklch(0.74 0.16 45)'
    },
    defaults: {
        visitOptions: refreshVisit
    }
})

initializeTheme()

initializeFlashToast()
