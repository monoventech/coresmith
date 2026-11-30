export type DnsRecord = { type: string; name: string; value: string; note?: string | null }

export type DnsTarget = { type: string; value: string; closed: boolean; note?: string | null }

export type DnsRow = { type: string; name?: string | null; value: string; closed?: boolean; note?: string | null }

export function namedTargets(targets: DnsTarget[], domain: string): DnsRow[] {
    const name = domain.trim().toLowerCase() || null

    return targets.map((target) => ({ ...target, name }))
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
