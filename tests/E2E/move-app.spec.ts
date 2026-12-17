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
    useTheme,
    withProps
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

    test("an app whose variables point at a database Coresmith doesn't manage is told why it can't move", async ({
        page
    }) => {
        await openHarborApp(page, 'harbor-01', 'barge')
        await main(page).getByRole('button', { name: 'Move to another server' }).click()

        await expect(dialog(page).getByTestId('move-data')).toContainText(
            "barge's variables point at PostgreSQL on harbor-01 that Coresmith doesn't manage, so Coresmith can't copy it."
        )
        await expect(dialog(page)).toContainText('Coresmith checked what barge keeps on harbor-01.')
        await expect(dialog(page).getByTestId('move-target')).toHaveCount(0)
        await expect(dialog(page).getByRole('button', { name: /^Move/ })).toHaveCount(0)
        await dialog(page).getByRole('button', { name: 'Close' }).click()
        await expect(dialog(page)).toHaveCount(0)
    })

    test('an app with a database Coresmith made lists what gets copied, and copying starts when it moves', async ({
        page
    }, testInfo) => {
        const name = own(testInfo, 'raft')

        await openHarborApp(page, 'harbor-01', name)
        await main(page).getByRole('button', { name: 'Move to another server' }).click()

        await expect(dialog(page).getByTestId('move-copies')).toContainText(
            `The PostgreSQL database ${own(testInfo, 'raft', '_')}`
        )
        await dialog(page).getByRole('button', { name: 'Move to harbor-02' }).click()

        await expect(toast(page)).toContainText(`Moving ${name} to harbor-02. Coresmith copies its data first.`)
        await expect(page.getByTestId('move-banner')).toContainText(
            `Copying ${name}'s data to harbor-02. ${name} moves there once its data is copied.`
        )
    })

    test('a failed move says why the app stayed and links the log', async ({ page }) => {
        await openHarborApp(page, 'harbor-01', 'hull')

        const banner = page.getByTestId('move-banner')

        await expect(banner).toContainText('The move to harbor-02 failed, so hull stays on harbor-01.')
        await expect(banner).toContainText('npm run build exited with 1.')
        await expect(banner.getByRole('link', { name: 'Read the log' })).toBeVisible()
        await expect(main(page).getByRole('button', { name: 'Move to another server' })).toBeVisible()
    })

    test('an app whose server is gone says so first, and offers the move', async ({ page }) => {
        await withProps(page, /\/applications\/[\w.-]+$/, (props) => {
            const application = props.application as Record<string, unknown> | undefined

            if (application) {
                application.state = { key: 'unknown', label: 'Server not answering', tone: 'warning' }
                ;(props.server as Record<string, unknown>).away = true
                props.move = null
            }
        })
        await openHarborApp(page, 'harbor-01', 'barge')

        const notice = page.getByTestId('server-away')

        await expect(main(page).getByText('Server not answering', { exact: true })).toBeVisible()
        await expect(notice).toContainText("harbor-01 isn't answering. If it's gone, move barge to another server.")
        expect(await blockingViolations(page)).toEqual([])
        await noSidewaysScroll(page)
        await notice.getByRole('button', { name: 'Move it' }).click()
        await expect(dialog(page).getByRole('heading', { name: /^Move barge/ })).toBeVisible()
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

    test('a move off a server that is gone promises nothing about the old one', async ({ page }) => {
        await withProps(page, /\/applications\/[\w.-]+$/, (props) => {
            props.move = {
                state: 'deploying',
                from: 'harbor-01',
                to: 'harbor-02',
                failure: null,
                release: '20261111-100000',
                cancelling: false,
                paused: false,
                away: true,
                deploy_href: null,
                cancel_href: null,
                finish_href: null,
                waiting: [],
                notes: ["harbor-01 isn't answering, so any files barge kept there stay behind."]
            }
        })
        await openHarborApp(page, 'harbor-01', 'barge')

        const banner = page.getByTestId('move-banner')

        await expect(banner).toContainText("Moving to harbor-02. barge answers there once it's deployed.")
        await expect(banner).toContainText("harbor-01 isn't answering, so any files barge kept there stay behind.")
        await expect(banner).not.toContainText('keeps answering')
        await noSidewaysScroll(page)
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
