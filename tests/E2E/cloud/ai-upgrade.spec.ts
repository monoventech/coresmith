import { dialog, expect, test } from '../support/fixtures'

test.describe('starter teams and AI help on coresmith cloud', () => {
    test.afterEach(async ({ page }) => {
        await page.goto('/monoven/dashboard')
    })

    test('billing offers pro for AI help and opens the plan dialog on it', async ({ page }) => {
        await page.goto('/solo/settings/billing')

        const offer = page.getByTestId('ai-upgrade')

        await expect(offer).toContainText('Get AI help with Pro')
        await expect(offer).toContainText('It explains failed deploys and app errors')
        await expect(page.getByTestId('ai-allowance')).toHaveCount(0)

        await offer.getByRole('button', { name: 'Switch to Pro' }).click()

        await expect(dialog(page).getByRole('heading', { name: 'Change plan' })).toBeVisible()
        await expect(dialog(page).getByRole('radio', { name: 'Pro', exact: true })).toBeChecked()
    })

    test('a failed deploy offers pro to explain it, and the offer opens billing on pro', async ({ page }) => {
        await page.goto('/solo/dashboard')
        await page.getByTestId('server-card').getByRole('link', { name: 'solo-01', exact: true }).click()
        await page.getByTestId('applications-table').getByRole('link', { name: /^solo-shop/ }).click()
        await page.getByTestId('failed-banner').getByRole('link', { name: 'Read the log' }).click()

        const off = page.getByTestId('ai-off')

        await expect(off).toContainText('AI help is part of Pro and Business.')
        await expect(page.getByRole('button', { name: 'Ask AI why' }).locator('visible=true')).toBeDisabled()

        await off.getByRole('link', { name: 'Switch to Pro' }).click()
        await page.waitForURL(/\/solo\/settings\/billing\?plan=pro$/)

        await expect(dialog(page).getByRole('radio', { name: 'Pro', exact: true })).toBeChecked()
    })
})
