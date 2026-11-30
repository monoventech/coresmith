import type { Page } from '@playwright/test'
import {
    backToMonoven,
    blockingViolations,
    dialog,
    expect,
    main,
    noSidewaysScroll,
    own,
    test,
    toast,
    useTheme
} from './support/fixtures'

function card(page: Page) {
    return page.getByTestId('default-domain-card')
}

async function openHarborSettings(page: Page) {
    await page.goto('/harbor/settings')
    await expect(card(page)).toBeVisible()
}

async function openHarborAddApp(page: Page, server: string) {
    await page.goto('/harbor/dashboard')
    await page.getByTestId('server-card').getByRole('link', { name: server, exact: true }).click()
    await page.waitForURL(/\/servers\/[\w.-]+$/)
    await main(page).getByRole('link', { name: 'Add an app' }).click()
}

async function openHarborApp(page: Page, name: string) {
    await page.goto('/harbor/dashboard')
    await page.getByTestId('server-card').getByRole('link', { name: 'harbor-01', exact: true }).click()
    await page.waitForURL(/\/servers\/[\w.-]+$/)
    await page.getByTestId('applications-table').getByRole('link').filter({ hasText: name }).first().click()
    await expect(page.getByRole('heading', { level: 1, name, exact: true })).toBeVisible()
}

test.describe('the default domain for apps', () => {
    test.afterEach(async ({ page }) => backToMonoven(page))

    test('the card names the domain and says, server by server, whether its apps can use it', async ({ page }) => {
        await openHarborSettings(page)

        await expect(card(page).getByTestId('default-domain-value')).toHaveText('apps.harbor.invalid')
        await expect(card(page)).toContainText('like blog.apps.harbor.invalid')

        const servers = card(page).getByTestId('default-domain-server')

        await expect(servers).toHaveCount(2)
        await expect(servers.nth(0)).toContainText('harbor-01')
        await expect(servers.nth(0)).toContainText('Ready')
        await expect(servers.nth(0)).toContainText('*.apps.harbor.invalid points here.')
        await expect(servers.nth(1)).toContainText('Not ready')
        await expect(servers.nth(1)).toContainText('points at harbor-01')
        await expect(servers.nth(1).getByTestId('default-domain-records')).toContainText('198.51.100.41')
        await noSidewaysScroll(page)
    })

    test('a domain Coresmith cannot use is refused in the dialog, with what to do, and nothing changes', async ({
        page
    }) => {
        await openHarborSettings(page)
        await card(page).getByRole('button', { name: 'Change' }).click()

        const domain = dialog(page).getByLabel('Domain')

        await expect(domain).toHaveValue('apps.harbor.invalid')
        await domain.fill('co.uk')
        await dialog(page).getByRole('button', { name: 'Save' }).click()

        await expect(dialog(page)).toContainText('co.uk is a domain ending anyone can register under')
        await dialog(page).getByRole('button', { name: 'Cancel' }).click()
        await expect(card(page).getByTestId('default-domain-value')).toHaveText('apps.harbor.invalid')
    })

    test('turning it off asks first, and keeping it changes nothing', async ({ page }) => {
        await openHarborSettings(page)
        await card(page).getByRole('button', { name: 'Turn off' }).click()

        await expect(dialog(page)).toContainText("New apps won't get an address on apps.harbor.invalid.")
        await dialog(page).getByRole('button', { name: 'Keep it' }).click()
        await expect(card(page).getByTestId('default-domain-value')).toHaveText('apps.harbor.invalid')
    })

    test("an app's default address is labelled, and removing a domain asks first", async ({ page }) => {
        await openHarborApp(page, 'ledger')

        const rows = page.getByTestId('domains-card').getByTestId('domain-row')

        await expect(rows).toHaveCount(2)
        await expect(rows.nth(0)).toContainText('ledger.example.invalid')
        await expect(rows.nth(0).getByTestId('domain-role')).toHaveText('primary')
        await expect(rows.nth(1)).toContainText('ledger.apps.harbor.invalid')
        await expect(rows.nth(1).getByTestId('domain-role')).toHaveText('default')
        await expect(rows.nth(0).locator('[data-slot="badge"]')).toHaveText('Waiting for DNS')
        await expect(rows.nth(1).locator('[data-slot="badge"]')).toHaveText('TLS')
        await expect(page.getByTestId('domain-reach-summary')).toContainText(
            'Coresmith checks again on its own once a domain points here.'
        )

        await rows.nth(1).getByRole('button', { name: 'Remove ledger.apps.harbor.invalid' }).click()
        await expect(dialog(page)).toContainText('ledger stops answering at ledger.apps.harbor.invalid.')
        await dialog(page).getByRole('button', { name: 'Keep it' }).click()
        await expect(rows).toHaveCount(2)
    })

    test('an app without its default address is offered its own name on the domain', async ({ page }) => {
        await openHarborApp(page, 'quay')

        const offer = page.getByTestId('default-address-offer')

        await expect(offer).toContainText('This app can answer at quay.apps.harbor.invalid.')
        await expect(offer.getByRole('button', { name: 'Add the address' })).toBeVisible()
    })

    test('renaming says where the address moves, and refuses a name whose address another app has', async ({
        page
    }) => {
        await openHarborApp(page, 'ledger')
        await main(page).getByRole('button', { name: 'Rename', exact: true }).click()
        await dialog(page).getByLabel('App name').fill('Dock')
        await expect(dialog(page)).toContainText(
            'Its address moves to dock.apps.harbor.invalid, and ledger.apps.harbor.invalid stops working.'
        )

        await dialog(page).getByLabel('App name').fill('Wharf')
        await dialog(page).getByRole('button', { name: 'Save' }).click()
        await expect(dialog(page)).toContainText('wharf.apps.harbor.invalid is taken. Pick another name.')
        await dialog(page).getByRole('button', { name: 'Cancel' }).click()
        await expect(page.getByRole('heading', { level: 1, name: 'ledger', exact: true })).toBeVisible()
    })

    test('Add a domain picks the name before the default domain, and the new address replaces the old one', async ({
        page
    }, testInfo) => {
        const app = own(testInfo, 'berth')
        const picked = own(testInfo, 'pier')
        const rows = page.getByTestId('domain-row')

        await openHarborApp(page, app)
        await main(page).getByRole('button', { name: 'Add domain' }).click()

        await expect(dialog(page)).toContainText(
            `Type the name you want before .apps.harbor.invalid. It replaces ${app}.apps.harbor.invalid, which stops working.`
        )
        await dialog(page).getByRole('button', { name: 'Use your own domain instead' }).click()
        await expect(dialog(page).getByLabel('Domain')).toHaveAttribute('placeholder', 'app.example.com')
        await dialog(page).getByRole('button', { name: 'Use an address on apps.harbor.invalid instead' }).click()

        await dialog(page).getByLabel('Address').fill('-pier')
        await dialog(page).getByRole('button', { name: 'Save address' }).click()
        await expect(dialog(page)).toContainText(
            'Use letters, numbers and dashes, and start and end with a letter or number.'
        )

        await dialog(page).getByLabel('Address').fill(picked)
        await dialog(page).getByRole('button', { name: 'Save address' }).click()

        await expect(toast(page)).toContainText(`Saved. ${app} now answers at ${picked}.apps.harbor.invalid.`)
        await expect(rows.filter({ hasText: `${picked}.apps.harbor.invalid` })).toHaveCount(1)
        await expect(rows.filter({ hasText: `${app}.apps.harbor.invalid` })).toHaveCount(0)
    })

    test('Add an app marks the domain optional and says what the app gets without one, server by server', async ({
        page
    }) => {
        const line = page.getByTestId('add-app-default-domain')

        await openHarborAddApp(page, 'harbor-01')
        await expect(page.getByText('Domain (optional)')).toBeVisible()
        await expect(line).toContainText(
            'Without one, the app answers at its name on apps.harbor.invalid, with its certificate ready when it goes live.'
        )
        await expect(line.getByRole('link')).toHaveCount(0)

        await openHarborAddApp(page, 'harbor-02')
        await expect(line).toContainText(
            "Without one, the app has no web address until you add a domain. apps.harbor.invalid isn't set up for harbor-02 yet."
        )
        await expect(line.getByRole('link', { name: 'See the default domain (opens in a new tab)' })).toHaveAttribute(
            'target',
            '_blank'
        )
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the card and the app's domains have no serious or critical accessibility violations in ${theme}`, async ({
            page
        }) => {
            await useTheme(page, theme)
            await openHarborSettings(page)
            expect(await blockingViolations(page)).toEqual([])

            await openHarborApp(page, 'ledger')
            expect(await blockingViolations(page)).toEqual([])
        })
    }
})
