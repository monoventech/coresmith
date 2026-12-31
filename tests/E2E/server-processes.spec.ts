import {
    applicationRow,
    blockingViolations,
    expect,
    gotoApplication,
    gotoServer,
    isMobile,
    own,
    test,
    toast,
    useTheme
} from './support/fixtures'

test.describe("a server's processes", () => {
    test("each app's row sums up its processes, naming trouble before counting what runs", async ({
        page
    }, testInfo) => {
        test.skip(isMobile(testInfo), 'The apps table leaves its processes column out below 640px')

        await gotoServer(page, 'busy-01')

        await expect(applicationRow(page, 'busy-shop').getByTestId('app-processes')).toHaveText(
            '1 failed, 1 keeps restarting'
        )
        await expect(applicationRow(page, 'busy-api').getByTestId('app-processes')).toHaveText('2 running')
        await expect(applicationRow(page, 'busy-blog').getByTestId('app-processes')).toHaveText('Sleeping')
    })

    test('the processes live on each app, each with its state, and the server lists none of its own', async ({
        page
    }) => {
        await gotoServer(page, 'busy-01')
        await expect(page.getByRole('heading', { level: 2, name: 'Processes' })).toHaveCount(0)

        await applicationRow(page, 'busy-shop').click()
        await expect(page.getByRole('heading', { level: 1, name: 'busy-shop' })).toBeVisible()

        const card = page.getByTestId('processes-card')

        await expect(card.getByTestId('process-web')).toContainText('Serves requests with PHP 8.5.10')
        await expect(card.getByTestId('process-web')).toContainText('Running')
        await expect(card.getByTestId('toggle-queue_worker')).toContainText('Restarted 14 times today')
        await expect(card.getByTestId('toggle-reverb')).toContainText('Failed')
        await expect(card.getByTestId('toggle-scheduler')).toContainText('Off')
        await expect(page.getByTestId('health-processes')).toContainText('1 failed, 1 keeps restarting')
        await expect(page.getByTestId('app-uptime-empty')).toHaveText(
            'No uptime yet. It shows here once Coresmith has checked the app from outside.'
        )
    })

    test("an Encore worker's row shows the name encore.service.json gives it, and its restart button says so", async ({
        page
    }) => {
        await gotoApplication(page, 'busy-01', 'busy-orders')

        const card = page.getByTestId('processes-card')
        const row = card.getByTestId('process-orderreconciler')

        await expect(row).toContainText('order-reconciler')
        await expect(row).toContainText('Encore worker')
        await expect(row.getByRole('button', { name: 'Restart order-reconciler' })).toBeVisible()
        await expect(card).not.toContainText('Orderreconciler')
    })

    test("an Encore worker's log opens a logs page that names the worker as encore.service.json does", async ({
        page
    }) => {
        await gotoApplication(page, 'busy-01', 'busy-orders')
        await page
            .getByTestId('processes-card')
            .getByTestId('process-orderreconciler')
            .getByRole('link', { name: /log/i })
            .click()
        await page.waitForURL(/\/logs/)

        await expect(page.getByTestId('logs-processes')).toContainText('order-reconciler')
        await expect(page.getByTestId('logs-processes')).not.toContainText('orderreconciler')
    })

    for (const width of [640, 700, 768]) {
        test(`at ${width} pixels, every process of a busy app fits its card, even a worker with a long name`, async ({
            page
        }) => {
            await page.setViewportSize({ width, height: 1000 })

            for (const app of ['busy-shop', 'busy-orders']) {
                await gotoApplication(page, 'busy-01', app)

                const card = page.getByTestId('processes-card')
                await expect(card.getByRole('link', { name: /log/i }).first()).toBeVisible()
                const edge = await card.boundingBox()

                expect(await card.evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true)

                for (const log of await card.getByRole('link', { name: /log/i }).all()) {
                    const box = await log.boundingBox()

                    expect(box !== null && edge !== null && box.x + box.width <= edge.x + edge.width).toBe(true)
                }
            }
        })
    }

    test('below 768 pixels, each running process shows its memory and start under its state', async ({ page }) => {
        await page.setViewportSize({ width: 700, height: 1000 })
        await gotoApplication(page, 'busy-01', 'busy-shop')

        const card = page.getByTestId('processes-card')

        await expect(card.getByTestId('process-web').getByText('100 MB · since').filter({ visible: true })).toHaveCount(
            1
        )
        await expect(
            card.getByTestId('toggle-queue_worker').getByText('60 MB · since').filter({ visible: true })
        ).toHaveCount(1)
    })

    test("an app's Sleep when idle switch says what it does, and turns on and off", async ({ page }, testInfo) => {
        await gotoApplication(page, 'bench-01', own(testInfo, 'setup'))

        const row = page.getByTestId('processes-card').getByTestId('toggle-sleep_when_idle')
        const toggle = row.getByRole('switch')

        await expect(row).toContainText('Sleep when idle')
        await expect(row).toContainText(
            'Stops the app and its workers after 30 minutes without a visit. The next visit wakes it and waits while it starts, usually a few seconds.'
        )
        await expect(toggle).not.toBeChecked()

        await toggle.click()

        await expect(toast(page)).toContainText(
            'Saved. Sleep when idle is on. The app stops after 30 minutes without a visit.'
        )
        await expect(toggle).toBeChecked()

        await toggle.click()

        await expect(toast(page)).toContainText('Saved. Sleep when idle is off. The app stays awake.')
        await expect(toggle).not.toBeChecked()
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the server page and an app's processes are accessible in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await gotoServer(page, 'busy-01')
            await expect(applicationRow(page, 'busy-shop')).toBeVisible()

            expect(await blockingViolations(page)).toEqual([])

            await applicationRow(page, 'busy-shop').click()
            await expect(page.getByTestId('processes-card').getByTestId('toggle-reverb')).toContainText('Failed')

            expect(await blockingViolations(page)).toEqual([])
        })

        test(`an Encore worker's process row is accessible in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await gotoApplication(page, 'busy-01', 'busy-orders')
            await expect(page.getByTestId('processes-card').getByTestId('process-orderreconciler')).toContainText(
                'Encore worker'
            )

            expect(await blockingViolations(page)).toEqual([])
        })
    }
})
