import type { Page, TestInfo } from '@playwright/test'
import {
    blockingViolations,
    dialog,
    expect,
    gotoApplication,
    noSidewaysScroll,
    own,
    test,
    toast,
    useTheme
} from '../support/fixtures'

const FAKE = `http://127.0.0.1:${process.env.E2E_AI_PORT ?? 8128}`

async function openOwnAi(page: Page, testInfo: TestInfo) {
    await page.goto(`/${own(testInfo, 'own-ai')}/settings/ai`)
    await expect(page.getByTestId('ai-source-card')).toBeVisible()
}

async function removeProviders(page: Page) {
    const rows = page.getByTestId('ai-provider-row')

    for (let left = await rows.count(); left > 0; left--) {
        await rows
            .first()
            .getByRole('button', { name: /^Remove / })
            .click()
        await dialog(page).getByRole('button', { name: 'Remove provider' }).click()
        await expect(rows).toHaveCount(left - 1)
    }
}

test.describe('your own AI provider on Coresmith Cloud', () => {
    test('a Pro team connects its own model server, uses it once it answers, and goes back to Coresmith AI', async ({
        page
    }, testInfo) => {
        await openOwnAi(page, testInfo)
        await removeProviders(page)

        const card = page.getByTestId('ai-source-card')
        const toggle = card.getByRole('switch', { name: 'Use your own provider' })

        await expect(card).toContainText(
            "Coresmith AI isn't answering right now. To use your own key instead, connect a provider and pick a main model below."
        )
        await expect(toggle).toBeDisabled()
        await expect(page.getByText('AI help answers with Coresmith AI or with your own provider.')).toBeVisible()

        await page.getByTestId('ai-providers-card').getByRole('button', { name: 'Connect a provider' }).click()
        await dialog(page).getByLabel('Provider').selectOption({ label: 'Ollama' })
        await expect(dialog(page)).toContainText('The address your Ollama answers on.')
        await dialog(page).getByLabel('Provider').selectOption({ label: 'Other OpenAI-compatible server' })
        await expect(dialog(page)).toContainText('Coresmith Cloud reaches it over the internet, so it needs https.')
        await expect(dialog(page).getByLabel('Address')).toHaveAttribute('placeholder', 'https://models.example.com/v1')
        await dialog(page).getByLabel('Address').fill(`${FAKE}/cloud-own-${testInfo.project.name}/v1`)
        await dialog(page)
            .getByRole('button', { name: /^Connect/ })
            .click()
        await expect(toast(page)).toContainText('Connected. Found 2 models.')

        const models = page.getByTestId('ai-models-card')

        await models.getByLabel('Main model').selectOption({ label: 'fake-large' })
        await models.getByRole('button', { name: 'Save' }).click()
        await expect(toast(page)).toContainText('Saved.')

        await expect(toggle).toBeChecked()
        await expect(card).toContainText(
            "Your own provider answers with fake-large. Coresmith AI isn't used, so these answers don't count toward your plan."
        )

        await toggle.click()

        await expect(toggle).not.toBeChecked()
        await expect(card).toContainText('Turn this on to use fake-large from your own provider instead.')
    })

    test('a Starter team sees that AI help comes with Pro and Business, and its owner can switch', async ({ page }) => {
        await page.goto('/solo/settings/ai')

        const card = page.getByTestId('ai-source-card')

        await expect(card).toContainText('AI help is part of Pro and Business.')
        await expect(card.getByRole('switch', { name: 'Use your own provider' })).toBeDisabled()
        await expect(page.getByTestId('ai-source-upgrade')).toHaveText('Switch to Pro')
        await expect(page.getByTestId('ai-providers-card')).toHaveCount(0)
    })

    test('a team that uses its own provider gets a cron schedule written by it', async ({
        page,
        isMobile
    }, testInfo) => {
        test.skip(isMobile, 'The cron card is hidden on phones, as in the phone prototype')

        const team = own(testInfo, 'own-ai-cron')

        await gotoApplication(page, `${team}-01`, `${team}-site`, team)
        await page.getByTestId('cron-jobs').getByRole('button', { name: 'Add cron job' }).click()
        await page.getByLabel('Describe when it runs').fill('every weekday at 6am')
        await page.getByRole('button', { name: 'Write the schedule' }).click()

        await expect(page.getByLabel('Expression')).toHaveValue('0 6 * * 1-5')
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the AI settings have no serious accessibility problems in ${theme}`, async ({ page }, testInfo) => {
            await useTheme(page, theme)
            await openOwnAi(page, testInfo)

            expect(await blockingViolations(page)).toEqual([])
            await noSidewaysScroll(page)
        })
    }
})
