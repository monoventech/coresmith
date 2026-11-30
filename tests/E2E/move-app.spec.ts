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

async function openHarborApp(page: Page, server: string, name: string) {
    await page.goto('/harbor/dashboard')
    await page.getByTestId('server-card').getByRole('link', { name: server, exact: true }).click()
    await page.waitForURL(/\/servers\/[\w.-]+$/)
    await page.getByTestId('applications-table').getByRole('link').filter({ hasText: name }).first().click()
    await expect(page.getByRole('heading', { level: 1, name, exact: true })).toBeVisible()
}

test.describe('moving an app to another server', () => {
    test.afterEach(async ({ page }) => backToMonoven(page))

    for (const theme of ['light', 'dark'] as const) {
        test(`the move dialog and the move banners have no serious or critical accessibility violations in ${theme}`, async ({
            page
        }, testInfo) => {
            await useTheme(page, theme)

            await openHarborApp(page, 'harbor-01', 'hull')
            await expect(page.getByTestId('move-banner')).toBeVisible()
            expect(await blockingViolations(page)).toEqual([])

            await openHarborApp(page, 'harbor-02', own(testInfo, 'ferry'))
            await expect(page.getByTestId('move-banner')).toBeVisible()
            expect(await blockingViolations(page)).toEqual([])

            await openHarborApp(page, 'harbor-01', 'barge')
            await main(page).getByRole('button', { name: 'Move to another server' }).click()
            await expect(dialog(page).getByTestId('move-data')).toBeVisible()
            expect(await blockingViolations(page)).toEqual([])
        })
    }

    test('an app that was never deployed moves to the server picked, at once', async ({ page }, testInfo) => {
        const name = own(testInfo, 'skiff')

        await openHarborApp(page, 'harbor-01', name)
        await main(page).getByRole('button', { name: 'Move to another server' }).click()

        await expect(dialog(page)).toContainText(`${name} hasn't been deployed yet, so it moves at once.`)
        await expect(dialog(page).getByTestId('move-target')).toHaveCount(1)
        await expect(dialog(page).getByRole('radio', { name: 'harbor-02' })).toBeChecked()
        await noSidewaysScroll(page)
        await dialog(page).getByRole('button', { name: 'Move to harbor-02' }).click()

        await expect(toast(page)).toContainText(`Moved. ${name} is on harbor-02 now.`)
        await expect(page.getByRole('heading', { level: 1, name, exact: true })).toBeVisible()
        await expect(main(page).getByRole('link', { name: 'harbor-02', exact: true }).first()).toBeVisible()
    })

    test('an app that keeps data on its server is told what stays there, with nothing to press', async ({ page }) => {
        await openHarborApp(page, 'harbor-01', 'barge')
        await main(page).getByRole('button', { name: 'Move to another server' }).click()

        await expect(dialog(page).getByTestId('move-data')).toContainText(
            "barge keeps a database or Redis its variables point at on harbor-01. Coresmith can't copy an app's data to another server yet."
        )
        await expect(dialog(page)).toContainText('Coresmith checked what barge keeps on harbor-01.')
        await expect(dialog(page).getByTestId('move-target')).toHaveCount(0)
        await expect(dialog(page).getByRole('button', { name: /^Move/ })).toHaveCount(0)
        await dialog(page).getByRole('button', { name: 'Close' }).click()
        await expect(dialog(page)).toHaveCount(0)
    })

    test('a failed move says why the app stayed and links the log', async ({ page }) => {
        await openHarborApp(page, 'harbor-01', 'hull')

        const banner = page.getByTestId('move-banner')

        await expect(banner).toContainText('The move to harbor-02 failed, so hull stays on harbor-01.')
        await expect(banner).toContainText('npm run build exited with 1.')
        await expect(banner.getByRole('link', { name: 'Read the log' })).toBeVisible()
        await expect(main(page).getByRole('button', { name: 'Move to another server' })).toBeVisible()
    })

    test('releases built on the old server say so and offer to deploy their commit', async ({ page }, testInfo) => {
        const name = own(testInfo, 'ferry')

        await openHarborApp(page, 'harbor-02', name)
        await page.goto(`${page.url()}/releases`)

        await expect(main(page).getByText('built on harbor-01')).toBeVisible()
        await expect(main(page).getByRole('button', { name: 'Deploy this commit' })).toBeVisible()
        await expect(main(page).getByRole('button', { name: 'Roll back to this' })).toHaveCount(0)
    })

    test('while the move deploys the app keeps answering on the old server, and Cancel puts it back', async ({
        page
    }, testInfo) => {
        const name = own(testInfo, 'voyage')

        await openHarborApp(page, 'harbor-02', name)

        const banner = page.getByTestId('move-banner')

        await expect(banner).toContainText(
            `Moving to harbor-02. ${name} keeps answering on harbor-01 until the new copy is live.`
        )
        await expect(banner.getByRole('link', { name: 'View the deploy' })).toBeVisible()
        await expect(main(page).getByRole('button', { name: 'Move to another server' })).toHaveCount(0)
        await banner.getByRole('button', { name: 'Cancel the move' }).click()

        await expect(toast(page)).toContainText(`Cancelled. ${name} stays on harbor-01.`)
        await expect(page.getByTestId('move-banner')).toHaveCount(0)
        await expect(main(page).getByRole('link', { name: 'harbor-01', exact: true }).first()).toBeVisible()
    })

    test('after the cut-over the banner names the domains still on the old server, and removing the old copy asks first', async ({
        page
    }, testInfo) => {
        const name = own(testInfo, 'ferry')

        await openHarborApp(page, 'harbor-02', name)

        const banner = page.getByTestId('move-banner')

        await expect(banner).toContainText(`${name} answers on harbor-02 now.`)
        await expect(banner).toContainText(`Still pointing at harbor-01: www.${name}.example.invalid.`)
        await banner.getByRole('button', { name: 'Remove the old copy' }).click()

        await expect(dialog(page)).toContainText(
            "Visitors whose DNS still points at harbor-01 get an error once it's gone."
        )
        await dialog(page).getByRole('button', { name: 'Keep it' }).click()
        await expect(dialog(page)).toHaveCount(0)

        await banner.getByRole('button', { name: 'Remove the old copy' }).click()
        await dialog(page).getByRole('button', { name: 'Remove it' }).click()
        await expect(toast(page)).toContainText(`Removing ${name} from harbor-01.`)
    })
})
