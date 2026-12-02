export type DnsRecord = { type: string; name: string; value: string; note?: string | null }

export type DnsTarget = { type: string; value: string; closed: boolean; note?: string | null }

export type DnsRow = { type: string; name?: string | null; value: string; closed?: boolean; note?: string | null }

export function namedTargets(targets: DnsTarget[], domain: string): DnsRow[] {
    const name = domain.trim().toLowerCase() || null

    return targets.map((target) => ({ ...target, name }))
}

export function pairedTwin(twin: string | null, domain: string): string | null {
    return twin !== null && (twin === `www.${domain}` || `www.${twin}` === domain) ? twin : null
}

export async function domainTwin(href: string, domain: string, signal: AbortSignal): Promise<string | null> {
    try {
        const response = await fetch(`${href}?${new URLSearchParams({ domain })}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            signal
        })

        return response.ok ? (((await response.json()) as { twin: string | null }).twin ?? null) : null
    } catch {
        return null
    }
}

export function addressLabel(name: string): string {
    return name
        .normalize('NFKD')
        .replace(/[̀-ͯ]/g, '')
        .replace(/\./g, ' ')
        .replace(/_/g, '-')
        .replace(/@/g, '-at-')
        .toLowerCase()
        .replace(/[^a-z0-9\s-]+/g, '')
        .replace(/[\s-]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 63)
        .replace(/-+$/g, '')
}
