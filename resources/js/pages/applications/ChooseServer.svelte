<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import ServerPicker from '@/components/servers/ServerPicker.svelte'
    import type { Pages } from '@/lib/paging'
    import type { ServerChoice } from '@/lib/servers'

    let { servers, pages, can }: { servers: ServerChoice[]; pages: Pages; can: { createServer: boolean } } = $props()
</script>

<ServerPicker
    title="Add an app"
    empty={{
        title: 'No server can take an app yet.',
        description: 'Apps run on a server Coresmith has set up. Provision one, or connect a server you already have.'
    }}
    {servers}
    {pages}
    {can}
/>
