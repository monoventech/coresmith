import type { Page, TestInfo } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import {
    blockingViolations,
    expect,
    gotoApplication,
    gotoServer,
    main,
    own,
    REPOSITORY_READS,
    test,
    useTheme,
    withProps
} from './support/fixtures'

function runAiQueue() {
    execFileSync('php', ['artisan', 'queue:work', '--queue=ai', '--once', '--stop-when-empty', '--env=e2e'], {
        stdio: 'ignore',
        timeout: 60_000
    })
}

async function openFailedDeploy(page: Page, testInfo: TestInfo) {
    await gotoApplication(page, 'bench-01', own(testInfo, 'ai'))
    await page.getByTestId('failed-banner').getByRole('link', { name: 'Read the log' }).click()
    await expect(page.getByTestId('failure-banner')).toContainText('The build failed')
}

function askButton(page: Page) {
    return page.getByRole('button', { name: 'Ask AI why' }).locator('visible=true')
}

function asked(page: Page) {
    return page.waitForResponse(
        (response) => response.request().method() === 'POST' && new URL(response.url()).pathname.endsWith('/ai')
    )
}

test.describe('AI help on a failed deploy', () => {
    test('explains the failure, links the log line and takes feedback', async ({ page }, testInfo) => {
        await openFailedDeploy(page, testInfo)

        const first = asked(page)

        await askButton(page).click()

        const card = page.getByTestId('ai-answer')

        await expect(card).toHaveAttribute('aria-busy', 'true')
        await expect(card.getByRole('status')).toHaveText('Reading the log and asking AI.')

        await first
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

        const again = asked(page)

        await card.getByRole('button', { name: 'Ask again' }).click()
        await expect(card).toHaveAttribute('aria-busy', 'true')
        await again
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

function logLines(withErrors: boolean) {
    const at = Date.now() - 60_000

    return {
        pending: false,
        error: null,
        capped: false,
        entries: [
            {
                id: 'w1',
                at,
                source: 'process:worker',
                process: 'worker',
                level: 'info',
                text: 'Processing SendReceipt, job 5521',
                more: [],
                request: null,
                href: null
            },
            ...(withErrors
                ? [
                      {
                          id: 'e1',
                          at,
                          source: 'framework',
                          process: null,
                          level: 'error',
                          text: 'Undefined variable $cart',
                          more: [],
                          request: null,
                          href: null
                      }
                  ]
                : [])
        ],
        sources: [
            { key: 'framework', label: 'Laravel log', count: withErrors ? 1 : 0 },
            { key: 'process:worker', label: 'worker', count: 1 }
        ],
        stats: null,
        processes: []
    }
}

async function openLogs(page: Page, testInfo: TestInfo) {
    await gotoApplication(page, 'forge-01', 'storefront')
    await page.getByTestId(/mobile/.test(testInfo.project.name) ? 'open-logs-phone' : 'open-logs').click()
    await page.waitForURL(/\/logs/)
}

test.describe('AI help on the Logs page', () => {
    test('explains the errors on screen with code counting them', async ({ page }, testInfo) => {
        await page.route(/\/logs\/lines/, (route) => route.fulfill({ json: logLines(true) }))
        await page.route(/\/logs\/ai$/, (route) =>
            route.fulfill({
                json: {
                    id: '01JF0000000000000000000001',
                    status: 'done',
                    model: 'fake-large',
                    seconds: 6,
                    error: null,
                    rating: null,
                    off: null,
                    answer: {
                        range: { from: Date.UTC(2026, 11, 5, 9, 12), to: Date.UTC(2026, 11, 5, 10, 40) },
                        issues: [
                            {
                                group: 1,
                                title: 'The cart is used before it is set',
                                explanation: 'CheckoutController reads `$cart` before the session holds one.',
                                steps: ['Start the cart in the session first.'],
                                setting: null,
                                count: 3,
                                first: Date.UTC(2026, 11, 5, 9, 12),
                                last: Date.UTC(2026, 11, 5, 10, 40)
                            }
                        ]
                    }
                }
            })
        )
        await openLogs(page, testInfo)
        await page.getByRole('button', { name: 'Ask AI about these errors' }).click()

        const card = page.getByTestId('ai-answer')

        await expect(card.getByTestId('ai-range')).toHaveText('Errors from 09:12 to 10:40')
        await expect(card.getByTestId('ai-issues')).toContainText('The cart is used before it is set')
        await expect(card.getByTestId('ai-issues')).toContainText('3 times')
        await expect(card.locator('code').first()).toHaveText('$cart')
    })

    test('offers nothing when no errors are on screen', async ({ page }, testInfo) => {
        await page.route(/\/logs\/lines/, (route) => route.fulfill({ json: logLines(false) }))
        await openLogs(page, testInfo)

        await expect(page.getByTestId('logs-timeline')).toContainText('Processing SendReceipt')
        await expect(page.getByRole('button', { name: 'Ask AI about these errors' })).toHaveCount(0)
    })
})

const UNSURE = {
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

function suggested(url: RegExp) {
    return (page: Page) =>
        page.route(url, (route) =>
            route.fulfill({
                json: {
                    id: '01JF0000000000000000000002',
                    status: 'done',
                    model: 'fake-large',
                    seconds: 3,
                    error: null,
                    rating: null,
                    off: null,
                    answer: {
                        suggestions: [
                            {
                                field: 'framework',
                                value: 'nuxt',
                                file: 'package.json',
                                line: 4,
                                why: 'The build script runs nuxt build.'
                            }
                        ]
                    }
                }
            })
        )
}

test.describe('AI setup suggestions', () => {
    test('Add an app fills a field from the suggestion only when asked', async ({ page }) => {
        await page.route(REPOSITORY_READS, (route) => route.fulfill({ json: UNSURE }))
        await suggested(/\/repository-stack\/ai$/)(page)
        await gotoServer(page, 'bench-01')
        await main(page).getByRole('link', { name: 'Add an app' }).click()
        await page.getByLabel('Source', { exact: true }).selectOption({ label: 'A Git URL' })
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/shop.git')

        const suggestion = page.getByTestId('ai-suggestion')

        await suggestion.getByRole('button', { name: 'Ask AI to suggest one' }).click()
        await expect(suggestion).toContainText('AI suggests nuxt, from package.json, line 4.')
        await expect(page.getByLabel('Framework')).not.toHaveValue('nuxt')

        await suggestion.getByRole('button', { name: 'Use it' }).click()
        await expect(page.getByLabel('Framework')).toHaveValue('nuxt')
    })

    test('Edit setup offers the same suggestion, and Dismiss leaves the field alone', async ({ page }, testInfo) => {
        await page.route(REPOSITORY_READS, (route) => route.fulfill({ json: UNSURE }))
        await suggested(/\/setup\/ai$/)(page)
        await gotoApplication(page, 'bench-01', own(testInfo, 'setup'))
        await page.getByRole('link', { name: 'Edit setup' }).first().click()
        await page.getByRole('button', { name: 'Use what Coresmith read' }).click()

        const suggestion = page.getByTestId('ai-suggestion')
        const framework = await page.getByLabel('Framework').inputValue()

        await suggestion.getByRole('button', { name: 'Ask AI to suggest one' }).click()
        await expect(suggestion).toContainText('AI suggests nuxt, from package.json, line 4.')
        await suggestion.getByRole('button', { name: 'Dismiss' }).click()

        await expect(suggestion).toHaveCount(0)
        await expect(page.getByLabel('Framework')).toHaveValue(framework)
    })
})

test.describe('AI cron schedules', () => {
    test.skip(({ isMobile }) => isMobile, 'The cron card is hidden on phones, as in the phone prototype')

    async function openCronDialog(page: Page) {
        await gotoApplication(page, 'bench-01', 'cron-jobs')
        await page.getByTestId('cron-jobs').getByRole('button', { name: 'Add cron job' }).click()
    }

    test('writes a schedule from words and shows the next runs', async ({ page }) => {
        await openCronDialog(page)
        await page.getByLabel('Describe when it runs').fill('every weekday at 6am')
        await page.getByRole('button', { name: 'Write the schedule' }).click()

        await expect(page.getByLabel('Expression')).toHaveValue('0 6 * * 1-5')
        await expect(page.getByTestId('cron-next-runs')).toHaveText(/^Next runs: \w{3} \d{1,2} \w{3} 06:00, .+\(.+\)$/)
    })

    test('a schedule AI could not write leaves the fields as they were and says so', async ({ page }) => {
        await page.route(/\/cron-jobs\/ai$/, (route) =>
            route.fulfill({
                json: {
                    id: '01JF0000000000000000000003',
                    status: 'failed',
                    answer: null,
                    model: null,
                    seconds: 2,
                    error: "AI couldn't turn that into a schedule. Try other words, or pick one below.",
                    rating: null,
                    off: null
                }
            })
        )
        await openCronDialog(page)
        await page.getByLabel('Describe when it runs').fill('whenever it feels right')
        await page.getByRole('button', { name: 'Write the schedule' }).click()

        await expect(page.getByTestId('cron-words').getByRole('alert')).toHaveText(
            "AI couldn't turn that into a schedule. Try other words, or pick one below."
        )
        await expect(page.getByLabel('Runs', { exact: true })).toHaveValue('daily')
    })
})
