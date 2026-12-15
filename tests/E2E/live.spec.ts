// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { Page, Route } from '@playwright/test'
import {
    blockingViolations,
    dialog,
    expect,
    gotoApplication,
    gotoServer,
    isMobile,
    main,
    own,
    runCommand,
    streamFleet,
    test,
    toast,
    useTheme
} from './support/fixtures'

function card(page: Page, name: string) {
    return page.getByTestId('server-card').filter({ has: page.getByRole('link', { name, exact: true }) })
}

function partialReloads(page: Page): string[] {
    const seen: string[] = []

    page.on('request', (request) => {
        if (request.headers()['x-inertia-partial-data'] !== undefined) {
            seen.push(request.url())
        }
    })

    return seen
}

test.describe('live pages', () => {
    test('the fleet shows a change made elsewhere within a minute', async ({ page, browser }, testInfo) => {
        const name = own(testInfo, 'live')
        const renamed = own(testInfo, 'live-renamed')

        await page.clock.install()
        await page.goto('/dashboard')
        await expect(card(page, name)).toBeVisible()

        const elsewhere = await browser.newContext({
            storageState: 'tests/E2E/.auth/user.json',
            baseURL: testInfo.project.use.baseURL
        })
        const other = await elsewhere.newPage()

        await gotoServer(other, name)
        await other.getByRole('button', { name: 'Rename' }).click()
        await other.getByRole('textbox', { name: 'Server name' }).fill(renamed)
        await other.getByRole('button', { name: 'Save' }).click()
        await expect(other.getByRole('heading', { level: 1, name: renamed })).toBeVisible()
        await elsewhere.close()

        await expect(card(page, name)).toBeVisible()

        await page.clock.runFor(61_000)

        await expect(card(page, renamed)).toBeVisible()
        await expect(card(page, name)).toHaveCount(0)
    })

    test('on a phone, every page says when live updates are paused and resumes them', async ({ page }, testInfo) => {
        test.skip(!isMobile(testInfo), 'From 640px up the rail says it')

        await page.goto('/dashboard')
        await runCommand(page, 'Pause live updates')

        const paused = main(page).getByRole('button', { name: /^Live updates paused/ })

        await expect(paused).toBeVisible()

        await card(page, 'forge-01').getByRole('link', { name: 'forge-01', exact: true }).click()
        await page.waitForURL(/\/servers\/[\w.-]+$/)
        await expect(paused).toBeVisible()

        await paused.click()
        await expect(toast(page)).toContainText('Live updates resumed.')
        await expect(paused).toHaveCount(0)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`a paused page is accessible in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await page.goto('/dashboard')
            await runCommand(page, 'Pause live updates')
            await expect(toast(page)).toBeVisible()

            expect(await blockingViolations(page)).toEqual([])
        })
    }

    test('an open dialog holds the refresh until it closes', async ({ page }, testInfo) => {
        test.skip(isMobile(testInfo), 'The phone fleet has no quick actions, as the mobile prototype')

        await page.clock.install()
        await page.goto('/dashboard')

        const seen = partialReloads(page)

        await card(page, 'forge-01').getByRole('button', { name: 'Deploy' }).click()
        await expect(dialog(page)).toBeVisible()

        await page.clock.runFor(61_000)

        expect(seen).toHaveLength(0)
        await expect(dialog(page)).toBeVisible()

        await dialog(page).getByRole('button', { name: 'Cancel' }).click()
        await expect(dialog(page)).toHaveCount(0)

        await page.clock.runFor(61_000)

        await expect.poll(() => seen.length).toBe(1)
    })

    test("a busy toggle holds the app page's refresh", async ({ page }, testInfo) => {
        await page.clock.install()
        await gotoApplication(page, 'bench-01', own(testInfo, 'busy'))

        const seen = partialReloads(page)
        const scheduler = page.getByTestId('processes-card').getByRole('switch', { name: 'Scheduler' })
        const held: Route[] = []

        await page.route('**/toggles/**', (route) => {
            held.push(route)
        })
        await scheduler.click()
        await expect(scheduler).toBeDisabled()

        await page.clock.runFor(61_000)

        expect(seen).toHaveLength(0)
        await expect(scheduler).toBeDisabled()

        await Promise.all(held.map((route) => route.abort()))
    })

    test('a page whose server goes away elsewhere returns to the fleet and says so', async ({ page }) => {
        const fleet = await streamFleet(page)

        await gotoServer(page, 'forge-01')
        await fleet.subscribed()
        await page.route(/\/servers\/[\w.-]+$/, (route) =>
            route.request().headers()['x-inertia-partial-data'] === undefined
                ? route.fallback()
                : route.fulfill({
                      status: 404,
                      contentType: 'text/html',
                      body: '<!doctype html><title>Not Found</title>'
                  })
        )
        fleet.changed()

        await page.waitForURL(/\/dashboard$/)
        await expect(toast(page)).toContainText('That page is gone.')
        await expect(page.locator('iframe')).toHaveCount(0)
    })

    test("a change's toast stays in its own tab when another tab refreshes meanwhile", async ({ page }) => {
        const fleet = await streamFleet(page)

        await gotoServer(page, 'forge-01')
        await fleet.subscribed()

        const other = await page.context().newPage()
        let answer: () => void = () => undefined
        const answered = new Promise<void>((resolve) => (answer = resolve))

        await other.goto('/settings/profile')
        await other.route('**/settings/profile', async (route) => {
            if (route.request().method() !== 'PATCH') {
                return route.fallback()
            }

            const saved = await route.fetch({ maxRedirects: 0 })
            const refreshed = page.waitForResponse(
                (response) => response.request().headers()['x-inertia-partial-data'] !== undefined
            )

            fleet.changed()
            await refreshed

            const headers = Object.fromEntries(
                Object.entries(route.request().headers()).filter(
                    ([name]) => name.startsWith('x-inertia') || name === 'x-requested-with' || name === 'accept'
                )
            )

            await route.fulfill({ response: await other.request.get(saved.headers().location, { headers }) })
            answer()
        })

        await other.getByRole('button', { name: 'Save' }).click()
        await answered

        await expect(toast(other)).toContainText('Saved.')
        await expect(toast(page)).toHaveCount(0)
        await other.close()
    })
})
