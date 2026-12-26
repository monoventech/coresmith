<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import type { AiProviderRow, AiUsageRow } from '@/lib/ai'

    let { usage, providers }: { usage: AiUsageRow[]; providers: AiProviderRow[] } = $props()

    const number = new Intl.NumberFormat('en')
    const consoles = $derived(providers.filter((provider) => provider.console_url !== null))
</script>

<section aria-labelledby="ai-usage-heading" data-testid="ai-usage-card">
    <h2 id="ai-usage-heading" class="type-h3 m-0 mb-3">This month</h2>
    {#if usage.length === 0}
        <p
            class="m-0 rounded-xl border border-border bg-card px-5.5 py-4 text-[13px] text-muted-foreground max-sm:px-4"
        >
            No answers yet this month.
        </p>
    {:else}
        <div class="overflow-x-auto rounded-xl border border-border bg-card">
            <table class="w-full border-collapse text-[13.5px]">
                <thead>
                    <tr class="text-left text-[12px] text-muted-foreground">
                        <th scope="col" class="px-5.5 py-2.5 font-medium max-sm:px-4">Model</th>
                        <th scope="col" class="px-3 py-2.5 text-right font-medium">Answers</th>
                        <th scope="col" class="px-3 py-2.5 text-right font-medium">Tokens in</th>
                        <th scope="col" class="px-5.5 py-2.5 text-right font-medium max-sm:px-4">Tokens out</th>
                    </tr>
                </thead>
                <tbody>
                    {#each usage as row (row.model)}
                        <tr class="border-t border-border" data-testid="ai-usage-row">
                            <th scope="row" class="px-5.5 py-3 text-left font-medium whitespace-nowrap max-sm:px-4">
                                {row.label}
                            </th>
                            <td class="px-3 py-3 text-right font-mono text-[12.5px]">{number.format(row.answers)}</td>
                            <td class="px-3 py-3 text-right font-mono text-[12.5px]">{number.format(row.input)}</td>
                            <td class="px-5.5 py-3 text-right font-mono text-[12.5px] max-sm:px-4">
                                {number.format(row.output)}
                            </td>
                        </tr>
                    {/each}
                </tbody>
            </table>
        </div>
    {/if}
    <p class="mt-2.5 mb-0 text-[12.5px] text-muted-foreground">
        Your providers bill these tokens.
        {#each consoles as provider, index (provider.id)}
            {index > 0 ? ' ' : ''}<a
                class="focus-ring rounded-sm font-medium text-primary-strong underline-offset-2 hover:underline"
                href={provider.console_url}
                target="_blank"
                rel="noopener noreferrer"
            >
                See the cost in your {provider.name} account
            </a>{index < consoles.length - 1 ? '.' : ''}
        {/each}
    </p>
</section>
