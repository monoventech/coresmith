<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import { Lightbulb, TriangleAlert } from '@lucide/svelte'
    import CodeText from '@/components/CodeText.svelte'
    import type { DeployScriptFinding } from '@/lib/deployScript'
    import { cn } from '@/lib/utils'

    let {
        findings,
        testid,
        class: className
    }: { findings: DeployScriptFinding[]; testid?: string; class?: string } = $props()

    const problems = $derived(findings.filter((finding) => finding.level === 'problem').length)
    const suggestions = $derived(findings.length - problems)
    const summary = $derived(
        [
            problems > 0 ? `${problems} ${problems === 1 ? 'problem' : 'problems'}` : null,
            suggestions > 0 ? `${suggestions} ${suggestions === 1 ? 'suggestion' : 'suggestions'}` : null
        ]
            .filter((part) => part !== null)
            .join(' and ')
    )
</script>

<div class={cn('text-[12.5px]', className)} data-testid={testid}>
    <p class={cn('m-0', findings.length === 0 ? 'text-muted-foreground' : 'font-medium')} role="status">
        {findings.length === 0 ? "Coresmith's checks found nothing to change." : `Coresmith's checks found ${summary}.`}
    </p>
    {#if findings.length > 0}
        <ul class="m-0 mt-2 flex list-none flex-col gap-2.5 p-0">
            {#each findings as finding (`${finding.rule}:${finding.line}`)}
                <li class="flex gap-2.5" data-testid="deploy-script-finding">
                    {#if finding.level === 'problem'}
                        <TriangleAlert class="mt-px size-4 shrink-0 text-destructive-strong" aria-hidden="true" />
                    {:else}
                        <Lightbulb class="mt-px size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
                    {/if}
                    <div class="min-w-0">
                        <p class="m-0">
                            <span class="font-medium"
                                >{finding.level === 'problem' ? 'Problem' : 'Suggestion'} on line {finding.line}:</span
                            >
                            <code class="rounded-sm bg-muted px-1 py-px font-mono text-[12px] wrap-anywhere"
                                >{finding.text}</code
                            >
                        </p>
                        <p class="m-0 mt-0.5 text-pretty text-muted-foreground"><CodeText text={finding.message} /></p>
                    </div>
                </li>
            {/each}
        </ul>
    {/if}
</div>
