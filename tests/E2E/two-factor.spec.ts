import type { Page, TestInfo } from '@playwright/test'
import {
    blockingViolations,
    dialog,
    expect,
    guestPage,
    openSecurity,
    PASSWORD,
    test,
    totp,
    twoFactorEmail,
    twoFactorSecret,
    useTheme,
    wrongCode
} from './support/fixtures'

const REFUSED = "That code isn't right. Type the one your authenticator app shows now."

async function challenge(page: Page, testInfo: TestInfo) {
    await page.goto('/login')
    await page.getByLabel('Email address').fill(twoFactorEmail(testInfo))
    await page.getByLabel('Password', { exact: true }).fill(PASSWORD)
    await page.getByRole('button', { name: 'Sign in' }).click()
    await page.waitForURL(/\/two-factor-challenge$/)
    await expect(page.getByRole('heading', { level: 1, name: 'Enter your code' })).toBeVisible()
}

test.describe('two-factor codes', () => {
    test('a sign-in code goes as soon as its last digit is in, and a refused one leaves the field ready for the next', async ({
        browser
    }, testInfo) => {
        const page = await guestPage(browser, testInfo)
        const secret = twoFactorSecret(testInfo)

        await challenge(page, testInfo)

        const field = page.getByLabel('Code from your authenticator app')
        await expect(page.getByText("It's checked as soon as you type the last digit.")).toBeVisible()
        await field.pressSequentially(wrongCode(secret))

        await expect(page.getByText(REFUSED)).toBeVisible()
        await expect(field).toHaveValue('')
        await expect(field).toBeFocused()

        await field.pressSequentially(totp(secret))

        await page.waitForURL('**/dashboard')
        await page.context().close()
    })

    test('the sign-in code page has no serious or critical accessibility violations in light and dark', async ({
        browser
    }, testInfo) => {
        const page = await guestPage(browser, testInfo)

        await useTheme(page, 'dark')
        await challenge(page, testInfo)
        expect(await blockingViolations(page), 'sign-in code in dark').toEqual([])

        await useTheme(page, 'light')
        await page.reload()
        await expect(page.getByLabel('Code from your authenticator app')).toBeVisible()
        expect(await blockingViolations(page), 'sign-in code in light').toEqual([])
        await page.context().close()
    })

    test('turning on two-factor checks the code as soon as its last digit is in', async ({ page }) => {
        await openSecurity(page)
        await page.getByTestId('two-factor-card').getByRole('button', { name: 'Enable 2FA' }).click()

        const key = dialog(page).getByTestId('two-factor-key')
        await expect(key).toHaveText(/^\s*[A-Z2-7]{16,}\s*$/)
        const secret = ((await key.textContent()) ?? '').replace(/\s+/g, '')
        await dialog(page).getByRole('button', { name: 'Continue' }).click()

        const field = dialog(page).getByLabel('Code from your authenticator app')
        await expect(dialog(page)).toContainText("It's checked as soon as you type the last digit.")
        await field.pressSequentially(wrongCode(secret))

        await expect(dialog(page)).toContainText(REFUSED)
        await expect(field).toHaveValue('')
        await expect(field).toBeFocused()
        await expect(dialog(page).getByRole('button', { name: 'Turn it on' })).toBeDisabled()
    })
})
