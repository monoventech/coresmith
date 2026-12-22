<script lang="ts">
    import Pager from '@/components/Pager.svelte'
    import type { DeletedDatabaseRow } from '@/lib/databases'
    import type { Pages } from '@/lib/paging'
    import { ENGINES } from '@/lib/projects'
    import { cn } from '@/lib/utils'
    import { Link } from '@inertiajs/svelte'

    let { deleted, pages }: { deleted: DeletedDatabaseRow[]; pages: Pages } = $props()

    const columns = 'grid grid-cols-[1.3fr_1fr_1fr_1fr] gap-3 max-sm:grid-cols-[1fr_auto]'
</script>

<section
    id="deleted"
    aria-labelledby="deleted-heading"
    class="mt-6 scroll-mt-6 overflow-hidden rounded-xl border border-border bg-card"
    data-testid="deleted-databases"
>
    <div class="px-5.5 py-4 max-sm:px-4">
        <h2 id="deleted-heading" class="type-h3 m-0">Deleted databases</h2>
        <p class="m-0 mt-1 text-[12.5px] text-muted-foreground">
            Coresmith keeps a deleted database's backups for 7 days. Open one to bring it back.
        </p>
    </div>
    {#each deleted as database (database.id)}
        <Link
            href={database.href}
            class={cn(
                columns,
                'focus-ring min-h-13 w-full items-center border-t border-border px-5.5 py-2 text-left text-[13.5px] text-foreground no-underline transition-colors duration-(--dur-fast) hover:bg-muted max-sm:px-4'
            )}
            data-testid="deleted-database"
        >
            <span class="truncate font-mono text-[14px] font-medium">{database.name}</span>
            <span class="text-[12.5px] text-muted-foreground max-sm:hidden"
                >{ENGINES[database.type] ?? database.type}</span
            >
            <span class="text-[12.5px] whitespace-nowrap text-muted-foreground">Deleted {database.deleted_on}</span>
            <span class="text-[12.5px] whitespace-nowrap text-muted-foreground max-sm:hidden"
                >Backups until {database.kept_until}</span
            >
        </Link>
    {/each}
    <Pager
        {pages}
        label="Deleted database pages"
        noun="deleted databases"
        only={['deleted', 'deleted_pages']}
        preserveScroll
        class="border-t border-border px-5.5 py-3 max-sm:px-4"
    />
</section>
