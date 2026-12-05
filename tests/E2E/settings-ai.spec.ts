import type { Page, TestInfo } from '@playwright/test'
import {
    asDeveloper,
    blockingViolations,
    dialog,
    expect,
    gotoSettings,
    noSidewaysScroll,
    test,
    toast,
    useTheme
} from './support/fixtures'

const FAKE = `http://127.0.0.1:${process.env.E2E_AI_PORT ?? 8128}`

function address(testInfo: TestInfo, kind: string): string {
    return `${FAKE}/${kind}-${testInfo.project.name}/v1`
}

async function connect(page: Page, url: string, key = '') {
    await page.getByTestId('ai-providers-card').getByRole('button', { name: 'Connect a provider' }).click()
    await dialog(page).getByLabel('Provider').selectOption({ label: 'Other OpenAI-compatible server' })
    await dialog(page).getByLabel('Address').fill(url)

    if (key !== '') {
        await dialog(page)
            .getByLabel(/API key/)
            .fill(key)
    }

    await dialog(page)
        .getByRole('button', { name: /^Connect/ })
        .click()
}

test.describe('settings, AI', () => {
    test('an owner connects a model server and sees its models', async ({ page }, testInfo) => {
        const url = address(testInfo, 'own')

        await gotoSettings(page, 'AI')
        await connect(page, url)

        await expect(toast(page)).toContainText('Connected. Found 2 models.')
        await expect(page.getByTestId('ai-provider-row').filter({ hasText: url })).toContainText('2 models')
    })

    test('a refused key shows under the key field', async ({ page }, testInfo) => {
        await gotoSettings(page, 'AI')
        await connect(page, address(testInfo, 'refuse'), 'not-the-right-key')

        await expect(dialog(page).getByRole('alert')).toContainText('refused this key. Check the key it expects.')
    })

    test('an owner saves the models once each answers a test question', async ({ page }) => {
        await gotoSettings(page, 'AI')

        const card = page.getByTestId('ai-models-card')

        await card.getByLabel('Main model').selectOption({ label: 'fake-large' })
        await card.getByRole('button', { name: 'Save' }).click()

        await expect(toast(page)).toContainText('Saved.')
    })

    test('removing a provider asks first', async ({ page }, testInfo) => {
        const url = address(testInfo, 'gone')

        await gotoSettings(page, 'AI')
        await connect(page, url)
        await expect(toast(page)).toContainText('Connected.')

        const row = page.getByTestId('ai-provider-row').filter({ hasText: url })

        await row.getByRole('button', { name: 'Remove Other OpenAI-compatible server' }).click()
        await expect(dialog(page)).toContainText('AI help stops using its models.')
        await dialog(page).getByRole('button', { name: 'Remove provider' }).click()

        await expect(toast(page)).toContainText('Removed.')
        await expect(row).toHaveCount(0)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the AI tab has no serious accessibility problems in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await gotoSettings(page, 'AI')

            expect(await blockingViolations(page)).toEqual([])
            await noSidewaysScroll(page)
        })
    }
})

asDeveloper('a developer sees AI help read-only', async ({ page }) => {
    await gotoSettings(page, 'AI')

    await expect(page.getByTestId('ai-read-only')).toHaveText('Only owners can change AI help.')
    await expect(page.getByRole('button', { name: 'Connect a provider' })).toHaveCount(0)
    await expect(page.getByTestId('ai-models-card')).toContainText('fake-large')
})
