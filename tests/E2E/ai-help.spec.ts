import type { Page, TestInfo } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { blockingViolations, expect, gotoApplication, own, test, useTheme, withProps } from './support/fixtures'

function runAiQueue() {
    execFileSync('php', ['artisan', 'queue:work', '--queue=ai', '--once', '--stop-when-empty', '--env=e2e'], {
        stdio: 'ignore',
        timeout: 60_000
    })
}

async function openFailedDeploy(page: Page, testInfo: TestInfo) {
    await gotoApplication(page, 'bench-01', own(testInfo, 'ai'))
    await page.getByTestId('failed-banner').getByRole('link', { name: 'Read the log' }).click()
    await expect(page.getByTestId('failure-banner')).toContainText('Build assets failed')
}

function askButton(page: Page) {
    return page.getByRole('button', { name: 'Ask AI why' }).locator('visible=true')
}

test.describe('AI help on a failed deploy', () => {
    test('explains the failure, links the log line and takes feedback', async ({ page }, testInfo) => {
        await openFailedDeploy(page, testInfo)
        await askButton(page).click()

        const card = page.getByTestId('ai-answer')

        await expect(card).toHaveAttribute('aria-busy', 'true')
        await expect(card.getByRole('status')).toHaveText('Reading the log and asking AI.')

        runAiQueue()

        await expect(card.getByRole('heading', { name: 'AI answer · fake-large' })).toBeVisible({ timeout: 15_000 })
        await expect(card.getByTestId('ai-cause')).toContainText('the file in the repository is chart.vue')
        await expect(card.getByTestId('ai-steps').getByRole('listitem')).toHaveCount(2)
        await expect(card.locator('code').first()).toHaveText('Chart.vue')
        await expect(card).toContainText('Written by AI. Check it before you act on it.')
        await expect(card.getByRole('link', { name: 'Open Runtime' })).toHaveAttribute('href', /#runtime$/)

        await card.getByTestId('ai-evidence-line').click()
        await expect(page.locator('[data-testid="deployment-log"] [data-line="10"]')).toHaveClass(/log-line-flash/)

        await card.getByRole('button', { name: 'Yes' }).click()
        await expect(card.getByRole('status')).toHaveText('Thanks.')

        await card.getByRole('button', { name: 'Ask again' }).click()
        await expect(card).toHaveAttribute('aria-busy', 'true')
        runAiQueue()
        await expect(card.getByRole('heading', { name: 'AI answer · fake-large' })).toBeVisible({ timeout: 15_000 })
    })

    test('a teammate opening the deploy sees the saved answer', async ({ page }, testInfo) => {
        await openFailedDeploy(page, testInfo)

        await expect(
            page.getByTestId('ai-answer').getByRole('heading', { name: 'AI answer · fake-large' })
        ).toBeVisible()
        await expect(askButton(page)).toHaveCount(0)
    })

    test('says so when AI could not answer', async ({ page }, testInfo) => {
        await page.route('**/deployments/*/ai', (route) =>
            route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    id: '01JF0000000000000000000000',
                    status: 'failed',
                    answer: null,
                    model: null,
                    seconds: 4,
                    error: "AI couldn't answer this time. Ask again in a minute.",
                    rating: null,
                    off: null
                })
            })
        )
        await withProps(page, /\/deployments\//, (props) => ((props.ai as { latest: unknown }).latest = null))
        await openFailedDeploy(page, testInfo)
        await askButton(page).click()

        await expect(page.getByTestId('ai-error')).toHaveText("AI couldn't answer this time. Ask again in a minute.")
        await expect(page.getByTestId('ai-answer').getByRole('button', { name: 'Ask again' })).toBeVisible()
    })

    test('tells an owner where to connect a provider when none is set up', async ({ page }, testInfo) => {
        await withProps(page, /\/deployments\//, (props) => {
            props.ai = {
                ask: null,
                latest: null,
                off: {
                    message: 'AI can explain failures like this.',
                    action: 'Connect a provider in Settings › AI',
                    href: '/settings/ai'
                }
            }
        })
        await openFailedDeploy(page, testInfo)

        await expect(page.getByTestId('ai-off')).toContainText('AI can explain failures like this.')
        await expect(
            page.getByTestId('ai-off').getByRole('link', { name: 'Connect a provider in Settings › AI' })
        ).toHaveAttribute('href', '/settings/ai')
        await expect(askButton(page)).toHaveCount(0)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the answer has no serious accessibility problems in ${theme}`, async ({ page }, testInfo) => {
            await useTheme(page, theme)
            await openFailedDeploy(page, testInfo)
            await expect(page.getByTestId('ai-answer')).toBeVisible()

            expect(await blockingViolations(page)).toEqual([])
        })
    }
})
