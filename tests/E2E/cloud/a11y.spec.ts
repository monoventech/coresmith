import type { Page } from '@playwright/test'
import { asGuest, blockingViolations, expect, gotoApplication, test, useTheme } from '../support/fixtures'

test.use({ reducedMotion: 'reduce' })

type Visit = (page: Page) => Promise<void>

const direct =
    (path: string): Visit =>
    async (page) => {
        await page.goto(path)
    }

const STARTER_ERRORS = {
    pending: false,
    error: null,
    capped: false,
    entries: [
        {
            id: 'e1',
            at: Date.now() - 60_000,
            source: 'framework',
            process: null,
            level: 'error',
            text: 'Undefined variable $cart',
            more: [],
            request: null,
            href: null
        }
    ],
    sources: [{ key: 'framework', label: 'Laravel log', count: 1 }],
    stats: null,
    processes: []
}

const PAGES: [string, Visit][] = [
    ['General settings', direct('/monoven/settings')],
    ['Fleet', direct('/monoven/dashboard')],
    ['Billing on Pro', direct('/monoven/settings/billing')],
    [
        'Add server with a private address',
        async (page) => {
            await page.goto('/monoven/servers/create')
            await page.getByLabel('Provider').selectOption('manual')
            await page.getByLabel('Server name').fill('office-nas')
            await page.getByLabel('IP address').fill('192.168.0.248')
            await page.getByRole('button', { name: 'Add server' }).click()
            await expect(page.getByLabel('IP address')).toHaveAttribute('aria-invalid', 'true')
        }
    ]
]

const OTHER_TEAM_PAGES: [string, Visit][] = [
    ['Fleet on a trial', direct('/trial/dashboard')],
    ['Lapsed team', direct('/expired/dashboard')],
    ['Failed payment', direct('/overdue/dashboard')],
    ['Starter team settings', direct('/solo/settings/team')],
    ['Billing on Starter, offering Pro for AI help', direct('/solo/settings/billing')],
    [
        'Logs on Starter, offering Pro beside the errors',
        async (page) => {
            await page.route(/\/logs\/lines/, (route) => route.fulfill({ json: STARTER_ERRORS }))
            await gotoApplication(page, 'solo-01', 'solo-shop', 'solo')
            await page.goto(`${page.url()}/logs`)
            await expect(page.getByTestId('ai-off')).toContainText('Switch to Pro')
        }
    ],
    ['Billing on a trial', direct('/trial/settings/billing')],
    ['Billing waiting for stripe', direct('/trial/settings/billing?checkout=success')],
    ['Billing on an older price', direct('/old-price/settings/billing')],
    ['Billing with no card on file', direct('/no-card/settings/billing')],
    ['Team settings after the plan ended', direct('/ended-business/settings/team')],
    ['Billing on a lapsed team', direct('/expired/settings/billing')],
    ['Billing on a free plan', direct('/free/settings/billing')],
    ['Billing on a team that is moving', direct('/moved-away/settings/billing')],
    ['Fleet on a team that is moving', direct('/moved-away/dashboard')],
    [
        'Move to self-host with a move code',
        async (page) => {
            await page.goto('/trial/settings/billing')
            await page.getByRole('button', { name: 'Move to self-host' }).click()
            await expect(page.getByRole('dialog').getByLabel('Move code')).toBeVisible()
        }
    ],
    ['Fleet on a free plan that is ending', direct('/free-soon/dashboard')],
    ['Moving a self-hosted team into a trial that is too small', direct('/arriving-big/settings')],
    ['Setup with the way in from self-hosted', direct('/arriving-big/setup')],
    ['General settings on a team its owner can delete', direct('/trial/settings')],
    [
        'Delete team dialog',
        async (page) => {
            await page.goto('/trial/settings')
            await page.getByTestId('danger-zone').getByRole('button', { name: 'Delete this team' }).click()
            await expect(page.getByRole('dialog').getByLabel('Type Forge Trial to confirm')).toBeVisible()
        }
    ],
    [
        'Database backups to S3 dialog on Business',
        async (page) => {
            await page.goto('/atelier/settings/team')
            await page.getByTestId('offsite-backups-card').getByRole('button', { name: 'Change' }).click()
            await expect(page.getByRole('dialog').getByLabel('Bucket')).toBeVisible()
        }
    ],
    [
        'Database backups to S3 dialog on Pro',
        async (page) => {
            await page.goto('/monoven/settings/team')
            await page.getByTestId('offsite-backups-card').getByRole('button', { name: 'Set up' }).click()
            await expect(page.getByRole('dialog').getByTestId('offsite-nightly')).toBeVisible()
        }
    ],
    ['Team settings sending backups to S3', direct('/atelier/settings/team')],
    [
        'Change plan dialog',
        async (page) => {
            await page.goto('/fleet/settings/billing')
            await page.getByRole('button', { name: 'Change plan' }).click()
            await page.getByRole('dialog').getByRole('radio', { name: 'Starter', exact: true }).click()
            await expect(page.getByRole('dialog').getByTestId('plan-blocker').first()).toBeVisible()
        }
    ],
    [
        'Change plan dialog billed yearly',
        async (page) => {
            await page.goto('/fleet/settings/billing')
            await page.getByRole('button', { name: 'Change plan' }).click()
            await page.getByRole('dialog').getByRole('radio', { name: /^Yearly/ }).click()
            await expect(page.getByRole('dialog').getByTestId('period-note')).toBeVisible()
        }
    ]
]

const GUEST_PAGES: [string, string][] = [
    ['Sign in', '/login'],
    ['Create an account', '/register']
]

for (const theme of ['light', 'dark'] as const) {
    test.describe(`cloud accessibility in ${theme}`, () => {
        for (const [label, visit] of PAGES) {
            test(`${label} has no serious or critical violations`, async ({ page }) => {
                await useTheme(page, theme)
                await visit(page)

                expect(await blockingViolations(page), `${label} in ${theme}`).toEqual([])
            })
        }

        for (const [label, visit] of OTHER_TEAM_PAGES) {
            test(`${label} has no serious or critical violations`, async ({ page }) => {
                await useTheme(page, theme)
                await visit(page)

                const violations = await blockingViolations(page)

                await page.goto('/monoven/dashboard')

                expect(violations, `${label} in ${theme}`).toEqual([])
            })
        }
    })

    asGuest.describe(`cloud guest accessibility in ${theme}`, () => {
        for (const [label, path] of GUEST_PAGES) {
            asGuest(`${label} has no serious or critical violations`, async ({ page }) => {
                await useTheme(page, theme)
                await page.goto(path)

                expect(await blockingViolations(page), `${label} in ${theme}`).toEqual([])
            })
        }
    })
}
