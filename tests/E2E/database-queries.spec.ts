// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { Page } from '@playwright/test'
import {
    blockingViolations,
    dialog,
    expect,
    gotoDatabase,
    noSidewaysScroll,
    test,
    useTheme,
    withProps
} from './support/fixtures'

const query = (id: string, sql: string, props: Record<string, unknown> = {}) => ({
    id,
    sql,
    calls: '1,204',
    average: '340 ms',
    total: '6m 49s',
    share: 62,
    rows: '12',
    hint: null,
    ...props
})

const slow = query(
    '11',
    'SELECT entries.id, entries.account_id, entries.amount, entries.posted_at, accounts.name\nFROM entries\nJOIN accounts ON accounts.id = entries.account_id\nWHERE entries.posted_at > $1\nORDER BY entries.posted_at DESC\nLIMIT $2'
)

const summary = {
    state: 'read',
    engine: 'PostgreSQL',
    since: 'Dec 12, 14:03',
    count: 24,
    rows: [
        slow,
        query('12', 'UPDATE accounts SET balance = $1 WHERE id = $2', { share: 21, average: '4.1 ms' }),
        query('13', 'SELECT * FROM accounts WHERE email = $1', { share: 9 })
    ],
    can_turn_on: false,
    turns_on: true
}

const list = {
    ...summary,
    sort: 'total',
    sorts: [
        { value: 'total', label: 'Total time' },
        { value: 'average', label: 'Average' },
        { value: 'calls', label: 'Runs' }
    ],
    pages: { current: 1, last: 1, from: 1, to: 3, total: 3, newer: null, older: null, links: [] },
    most: 100
}

const PAGE = /\/databases\/[\w.-]+$/
const QUERIES = /\/databases\/[\w.-]+\/queries(\?.*)?$/

async function cardShowing(page: Page, queries: Record<string, unknown> = {}, props: Record<string, unknown> = {}) {
    await withProps(page, PAGE, (current) => {
        current.queries = { ...summary, ...queries }
        Object.assign(current, props)
    })
}

async function listShowing(page: Page, queries: Record<string, unknown> = {}, ai: Record<string, unknown> = {}) {
    await withProps(page, QUERIES, (current) => {
        current.queries = { ...list, ...queries }
        current.ai = { href: null, off: null, upgrade: null, ...ai }
    })
}

async function gotoQueries(page: Page) {
    await page.goto('/servers/forge-01/databases/ledger_production/queries')
    await expect(page.getByRole('heading', { level: 1, name: 'Slow queries' })).toBeVisible()
}

test.describe('slow queries', () => {
    test('the database page shows the three that took the most, and leads to the rest', async ({ page }) => {
        await cardShowing(page)
        await listShowing(page)
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        const card = page.getByTestId('queries-card')
        await expect(card).toContainText('What took the most time since Dec 12, 14:03.')
        await expect(card.getByTestId('query-row')).toHaveCount(3)
        await expect(card.getByTestId('query-row').first()).toContainText('340 ms each · 1,204 runs · 62% of the time')

        await card.getByRole('link', { name: 'See all 24' }).click()
        await expect(page.getByRole('heading', { level: 1, name: 'Slow queries' })).toBeVisible()
        await expect(page.getByTestId('query')).toHaveCount(3)
        await noSidewaysScroll(page)

        await page.getByRole('link', { name: 'ledger_production' }).first().click()
        await expect(page.getByRole('heading', { level: 1, name: 'ledger_production' })).toBeVisible()
    })

    test('a long query opens in full, and sorting keeps the address', async ({ page }) => {
        await listShowing(page)
        await gotoQueries(page)

        const first = page.getByTestId('query').first()
        const show = first.getByRole('button', { name: 'Show it all' })
        await expect(show).toHaveAttribute('aria-expanded', 'false')
        await show.click()
        await expect(first.getByRole('button', { name: 'Show less' })).toHaveAttribute('aria-expanded', 'true')
        await expect(first).toContainText('LIMIT $2')

        await page.getByLabel('Sort by').selectOption('average')
        await expect(page).toHaveURL(/\?sort=average$/)
    })

    test('an engine that keeps no numbers is turned on after saying it restarts', async ({ page }) => {
        await cardShowing(page, { state: 'off', rows: [], count: 0, can_turn_on: true })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        const off = page.getByTestId('queries-off')
        await expect(off).toContainText("PostgreSQL isn't keeping track of its queries yet.")
        await off.getByRole('button', { name: 'Keep track of queries' }).click()
        await expect(dialog(page).getByRole('heading', { name: 'Restart PostgreSQL on forge-01?' })).toBeVisible()

        const sent = page.waitForRequest(
            (request) => request.url().endsWith('/queries/on') && request.method() === 'POST'
        )
        await page.route('**/queries/on', (route) =>
            route.fulfill({ status: 409, headers: { 'x-inertia-location': page.url() } })
        )
        const loaded = page.waitForEvent('load')
        await dialog(page).getByRole('button', { name: 'Restart PostgreSQL' }).click()
        await sent
        await loaded
    })

    test("somebody else's engine is left alone, and says what to turn on", async ({ page }) => {
        await cardShowing(page, { state: 'off', rows: [], count: 0, turns_on: false })
        await gotoDatabase(page, 'forge-01', 'legacy_reports')

        await expect(page.getByTestId('queries-off')).toContainText(
            "This PostgreSQL was already on forge-01, so Coresmith doesn't change its settings."
        )
        await expect(page.getByRole('button', { name: 'Keep track of queries' })).toHaveCount(0)
    })

    test('asking AI shows why, and an index to copy', async ({ page }) => {
        await listShowing(page, {}, { href: '/servers/forge-01/databases/ledger_production/queries/ai' })
        await page.route('**/queries/ai', (route) =>
            route.fulfill({
                json: {
                    id: 'ai-1',
                    status: 'done',
                    answer: {
                        cause: 'It sorts every row in `entries` to find the newest ones.',
                        steps: ['Add an index on `posted_at`.'],
                        index: 'CREATE INDEX CONCURRENTLY entries_posted_at ON entries (posted_at DESC);'
                    },
                    model: 'Claude Sonnet 5.5',
                    seconds: 4,
                    error: null,
                    rating: null,
                    off: null
                }
            })
        )
        await gotoQueries(page)

        const first = page.getByTestId('query').first()
        const sent = page.waitForRequest((request) => request.url().endsWith('/queries/ai'))
        await first.getByRole('button', { name: "Ask AI why it's slow" }).click()
        expect((await sent).postDataJSON()).toEqual({ query: '11', again: false })
        await expect(first.getByTestId('query-answer')).toContainText('It sorts every row in entries')
        await expect(first.getByTestId('query-index')).toContainText('CREATE INDEX CONCURRENTLY entries_posted_at')
        await noSidewaysScroll(page)
    })

    test('a plan without AI says where it is', async ({ page }) => {
        await listShowing(
            page,
            {},
            { off: 'AI help is on Pro and Business.', upgrade: { label: 'Switch to Pro', href: '/settings/billing' } }
        )
        await gotoQueries(page)

        await expect(page.getByText('AI can say why one is slow. AI help is on Pro and Business.')).toBeVisible()
        await expect(page.getByRole('link', { name: 'Switch to Pro' })).toBeVisible()
        await expect(page.getByRole('button', { name: "Ask AI why it's slow" })).toHaveCount(0)
    })

    test('starting again says what it clears', async ({ page }) => {
        await listShowing(page)
        await gotoQueries(page)

        await page.getByRole('button', { name: 'Start again' }).click()
        await expect(dialog(page)).toContainText('It clears the numbers of ledger_production, and nothing else.')
        await dialog(page).getByRole('button', { name: 'Cancel' }).click()
        await expect(dialog(page)).toHaveCount(0)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the list and the card have no serious or critical violations in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await listShowing(page, {
                rows: [{ ...slow, hint: 'Reads 120,000 rows to return 2, without an index.' }, ...summary.rows.slice(1)]
            })
            await gotoQueries(page)
            await expect(page.getByTestId('query-hint')).toBeVisible()
            expect(await blockingViolations(page), `the list in ${theme}`).toEqual([])

            await cardShowing(page)
            await gotoDatabase(page, 'forge-01', 'ledger_production')
            await expect(page.getByTestId('queries-card')).toBeVisible()
            expect(await blockingViolations(page), `the card in ${theme}`).toEqual([])
        })
    }
})
