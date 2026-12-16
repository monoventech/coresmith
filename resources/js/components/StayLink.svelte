<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { router } from '@inertiajs/svelte'
    import type { Snippet } from 'svelte'
    import type { HTMLAnchorAttributes } from 'svelte/elements'

    let {
        href,
        only,
        onfollow,
        children,
        ...rest
    }: Omit<HTMLAnchorAttributes, 'href' | 'onclick'> & {
        href: string
        only: string[]
        onfollow?: () => void
        children: Snippet
    } = $props()

    function follow(event: MouseEvent) {
        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return
        }

        event.preventDefault()
        onfollow?.()
        router.get(href, {}, { only, preserveState: true, preserveScroll: true })
    }
</script>

<a {href} {...rest} onclick={follow}>{@render children()}</a>
