<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { Link } from '@inertiajs/svelte'
    import type { AiUpgrade } from '@/lib/ai'

    let { upgrade }: { upgrade: AiUpgrade } = $props()
</script>

<Link
    href={upgrade.href}
    class="focus-ring rounded-sm font-medium text-primary-strong no-underline underline-offset-2 hover:underline max-sm:inline-flex max-sm:min-h-11 max-sm:items-center"
    data-testid="ai-upgrade-link">{upgrade.label}</Link
>
