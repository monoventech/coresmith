<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import type { SqliteFiles } from '@/lib/databases'

    let { sqlite, name, serverName }: { sqlite: SqliteFiles; name: string; serverName: string } = $props()

    const one = $derived(sqlite.files.length === 1)
</script>

<div class="rounded-xl border border-border bg-card px-5.5 py-5" data-testid="sqlite-card">
    <h3 class="type-h3 m-0 mb-1">{one ? 'File' : 'Files'}</h3>
    {#if sqlite.files.length === 0}
        <p class="m-0 text-[12.5px] text-muted-foreground" data-testid="sqlite-missing">
            Coresmith found none of {sqlite.app}'s SQLite files on {serverName}.
        </p>
    {:else}
        <p class="mb-3 text-[12.5px] text-muted-foreground">
            {name} is Coresmith's name for {one ? 'this file' : 'these files'}. {sqlite.app} keeps {one ? 'it' : 'them'}
            through every deploy, and each backup has a copy{one ? '' : ' of every one'}.
        </p>
        <dl class="m-0 flex flex-col">
            {#each sqlite.files as file (file.path)}
                <div
                    class="flex min-h-9 items-center justify-between gap-3 border-t border-border font-mono text-[12.5px]"
                    data-testid="sqlite-file"
                >
                    <dt class="min-w-0 break-all">{file.path}</dt>
                    <dd class="m-0 shrink-0 text-muted-foreground">{file.size}</dd>
                </div>
            {/each}
        </dl>
        {#if sqlite.more > 0}
            <p class="m-0 border-t border-border pt-2.5 text-[12.5px] text-muted-foreground">And {sqlite.more} more.</p>
        {/if}
        {#if sqlite.rails}
            <p class="m-0 mt-3 text-[12.5px] text-muted-foreground" data-testid="sqlite-rails">
                Rails' cache and cable databases aren't backed up, because Rails can make them again.
            </p>
        {/if}
    {/if}
</div>
