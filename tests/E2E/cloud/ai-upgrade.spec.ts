import type { Page } from '@playwright/test'
import { dialog, expect, gotoApplication, gotoServer, main, REPOSITORY_READS, test } from '../support/fixtures'

const ERROR_LINES = {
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

const UNSURE_READ = {
    id: 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6',
    state: 'read',
    commit: '9f3c2e1',
    verdict: 'unsure',
    fields: { type: 'js', framework: null, js_runtime: 'node', web_directory: null, version: '24.11.1' },
    sources: { type: 'From package.json' },
    unsettled: {
        framework:
            "next is in package.json, but the build script doesn't run next build, so Coresmith can't tell this is a Next.js app."
    },
    blockers: [],
    folders: []
}

async function expectBillingOnPro(page: Page) {
    await page.waitForURL(/\/solo\/settings\/billing\?plan=pro$/)
    await expect(dialog(page).getByRole('radio', { name: 'Pro', exact: true })).toBeChecked()
}

test.describe('starter teams and AI help on coresmith cloud', () => {
    test.afterEach(async ({ page }) => {
        await page.goto('/monoven/dashboard')
    })

    test('billing offers pro for AI help and opens the plan dialog on it', async ({ page }) => {
        await page.goto('/solo/settings/billing')

        const offer = page.getByTestId('ai-upgrade')

        await expect(offer).toContainText('Get AI help with Pro')
        await expect(offer).toContainText('It explains failed deploys, app errors and slow queries')
        await expect(page.getByTestId('ai-allowance')).toHaveCount(0)

        await offer.getByRole('button', { name: 'Switch to Pro' }).click()

        await expect(dialog(page).getByRole('heading', { name: 'Change plan' })).toBeVisible()
        await expect(dialog(page).getByRole('radio', { name: 'Pro', exact: true })).toBeChecked()
    })

    test('a failed deploy offers pro to explain it, and the offer opens billing on pro', async ({ page }) => {
        await gotoApplication(page, 'solo-01', 'solo-shop', 'solo')
        await page.getByTestId('failed-banner').getByRole('link', { name: 'Read the log' }).click()

        const off = page.getByTestId('ai-off')

        await expect(off).toContainText('AI help is part of Pro and Business.')
        await expect(page.getByRole('button', { name: 'Ask AI why' }).locator('visible=true')).toBeDisabled()

        await off.getByRole('link', { name: 'Switch to Pro' }).click()
        await expectBillingOnPro(page)
    })

    test('the logs page offers pro beside the errors, and the offer opens billing on pro', async ({
        page,
        isMobile
    }) => {
        await page.route(/\/logs\/lines/, (route) => route.fulfill({ json: ERROR_LINES }))
        await gotoApplication(page, 'solo-01', 'solo-shop', 'solo')
        await page.getByTestId(isMobile ? 'open-logs-phone' : 'open-logs').click()
        await expect(page.getByTestId('logs-timeline')).toContainText('Undefined variable $cart')

        const off = page.getByTestId('ai-off')

        await expect(off).toContainText('AI help is part of Pro and Business. Switch to Pro.')
        await expect(off.getByRole('button', { name: 'Ask AI about these errors' })).toBeDisabled()

        await off.getByRole('link', { name: 'Switch to Pro' }).click()
        await expectBillingOnPro(page)
    })

    test('the cron dialog offers pro beside the schedule words, and the offer opens billing on pro', async ({
        page,
        isMobile
    }) => {
        test.skip(isMobile, 'Phones hide the cron jobs card, as the phone prototype does.')

        await gotoApplication(page, 'solo-01', 'solo-shop', 'solo')
        await page.getByTestId('cron-jobs').getByRole('button', { name: 'Add cron job' }).click()

        const words = dialog(page).getByTestId('cron-words')

        await expect(words.getByLabel('Describe when it runs')).toBeDisabled()
        await expect(words.getByRole('button', { name: 'Write the schedule' })).toBeDisabled()
        await expect(words).toContainText('AI help is part of Pro and Business. Switch to Pro.')

        await words.getByRole('link', { name: 'Switch to Pro' }).click()
        await expectBillingOnPro(page)
    })

    test('the SQL tab offers pro beside the words, and the offer opens billing on pro', async ({ page }) => {
        await page.route(/\/data\/tables/, (route) => route.fulfill({ json: { tables: [], more: false } }))
        await page.goto('/solo/servers/solo-01/databases/solo_shop/data?tab=sql')

        const words = page.getByTestId('sql-words')

        await expect(words.getByLabel('Describe what you want')).toBeDisabled()
        await expect(words.getByRole('button', { name: 'Write the SQL' })).toBeDisabled()
        await expect(words).toContainText('AI help is part of Pro and Business. Switch to Pro.')

        await words.getByRole('link', { name: 'Switch to Pro' }).click()
        await expectBillingOnPro(page)
    })

    test('adding an app offers pro beside the AI suggestion, and the offer opens billing on pro', async ({ page }) => {
        await page.route(REPOSITORY_READS, (route) => route.fulfill({ json: UNSURE_READ }))
        await gotoServer(page, 'solo-01', 'solo')
        await main(page).getByRole('link', { name: 'Add an app' }).click()
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/shop.git')

        const suggestion = page.getByTestId('ai-suggestion')

        await expect(suggestion.getByRole('button', { name: 'Ask AI to suggest one' })).toBeDisabled()
        await expect(suggestion).toContainText('AI help is part of Pro and Business. Switch to Pro.')

        await suggestion.getByRole('link', { name: 'Switch to Pro' }).click()
        await expectBillingOnPro(page)
    })
})
