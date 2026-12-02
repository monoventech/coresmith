import type { Page } from '@playwright/test'
import {
    blockingViolations,
    dialog,
    expect,
    gotoApplication,
    gotoServer,
    own,
    test,
    toast,
    useTheme
} from './support/fixtures'

async function openAddApp(page: Page) {
    await gotoServer(page, 'forge-01')
    await page.getByRole('main').getByRole('link', { name: 'Add an app' }).click()
    await expect(page.getByRole('heading', { level: 1, name: 'Add an app' })).toBeVisible()
}

function domainsCard(page: Page) {
    return page.getByTestId('domains-card')
}

test.describe('www redirects', () => {
    test('Add an app asks about the www name of a bare domain, ticked, and its records follow the box', async ({
        page
    }) => {
        await openAddApp(page)
        await page.getByLabel('Domain (optional)').fill('shopfront.invalid')

        const redirect = page.getByLabel('Redirect www.shopfront.invalid to shopfront.invalid')

        await expect(redirect).toBeChecked()
        await expect(page.getByTestId('domain-targets')).toContainText('www.shopfront.invalid')

        await redirect.click()
        await expect(redirect).not.toBeChecked()
        await expect(page.getByTestId('domain-targets')).not.toContainText('www.shopfront.invalid')

        await page.getByLabel('Domain (optional)').fill('app.shopfront.invalid')
        await expect(page.getByTestId('redirect-twin')).toHaveCount(0)
    })

    test('a bare domain added without its www redirect is offered it, and the redirect can go again', async ({
        page
    }, testInfo) => {
        const app = own(testInfo, 'redirect')
        const domain = `${app}-${Date.now().toString(36)}.invalid`

        await gotoApplication(page, 'bench-01', app)
        await domainsCard(page).getByRole('button', { name: 'Add domain' }).click()
        await dialog(page).getByRole('textbox', { name: 'Domain' }).fill(domain)
        await dialog(page).getByLabel(`Redirect www.${domain} to ${domain}`).click()
        await dialog(page).getByRole('button', { name: 'Add domain' }).click()

        await expect(toast(page)).toContainText('Saved.')
        const offer = domainsCard(page)
            .getByTestId('redirect-offer')
            .filter({ hasText: `www.${domain}` })

        await expect(offer).toContainText(`www.${domain} can redirect to ${domain}.`)
        await offer.getByRole('button', { name: 'Add the redirect' }).click()

        await expect(toast(page)).toContainText(`www.${domain} now redirects to ${domain}.`)
        const row = domainsCard(page)
            .getByTestId('domain-redirect-row')
            .filter({ hasText: `www.${domain}` })

        await expect(row).toBeVisible()
        await expect(offer).toHaveCount(0)

        await row.getByRole('button', { name: `Stop redirecting www.${domain}` }).click()
        await expect(toast(page)).toContainText(`www.${domain} no longer redirects to ${domain}.`)
        await expect(offer).toBeVisible()
        await expect(row).toHaveCount(0)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the question and the card have no serious or critical accessibility violations in ${theme}`, async ({
            page
        }, testInfo) => {
            await useTheme(page, theme)
            await openAddApp(page)
            await page.getByLabel('Domain (optional)').fill('shopfront.invalid')
            await expect(page.getByLabel('Redirect www.shopfront.invalid to shopfront.invalid')).toBeVisible()
            expect(await blockingViolations(page)).toEqual([])

            await gotoApplication(page, 'bench-01', own(testInfo, 'redirect'))
            expect(await blockingViolations(page)).toEqual([])
        })
    }
})
