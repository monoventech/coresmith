// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { Page } from '@playwright/test'
import {
    blockingViolations,
    dialog,
    expect,
    gotoDatabase,
    noSidewaysScroll,
    test,
    useTheme,
    withProps
} from './support/fixtures'

const DATABASE = /\/databases\/[\w.-]+$/
const APPS = /\/databases\/[\w.-]+\/apps(\?.*)?$/

type Found = {
    id: string
    name: string
    server: string | null
    uses: string | null
    runs: boolean
    reason: string | null
}

const found = (name: string, more: Partial<Found> = {}): Found => ({
    id: `01k0000000000000000000${name.padEnd(4, '0').slice(0, 4)}`,
    name,
    server: null,
    uses: null,
    runs: true,
    reason: null,
    ...more
})

const connectedApp = (name: string) => ({
    name,
    href: `#${name}`,
    server: null,
    away: false,
    link: null,
    runs: true,
    settings: null,
    can_restart: true,
    disconnect_href: `/connected/${name}`
})

const card = (page: Page) => page.getByTestId('connected-apps')
const note = (page: Page) => page.getByTestId('connect-note')
const option = (page: Page, name: string) => dialog(page).getByRole('option', { name: new RegExp(`^${name}`) })

async function offering(page: Page, apps: Found[], total = apps.length, connected: string[] = []) {
    await withProps(page, DATABASE, (props) => {
        if (props.database) {
            props.connected = connected.map(connectedApp)
            props.health = {
                ...(props.health as Record<string, unknown>),
                state: 'read',
                tables: [{ name: 'orders', rows: 1, size: '8 KB', share: 1 }]
            }
        }
    })
    await page.route(APPS, (route) => {
        if (route.request().method() !== 'GET') {
            return route.fulfill({ status: 409, headers: { 'x-inertia-location': page.url() } })
        }

        const wanted = (new URL(route.request().url()).searchParams.get('q') ?? '').toLowerCase()
        const matching = apps.filter((app) => app.name.includes(wanted))

        return route.fulfill({ json: { apps: matching, total: wanted === '' ? total : matching.length } })
    })
    await gotoDatabase(page, 'forge-01', 'ledger_production')
}

async function openDialog(page: Page) {
    await card(page).getByRole('button', { name: 'Connect an app' }).click()
    await expect(dialog(page).getByRole('heading', { name: 'Connect an app to ledger_production' })).toBeVisible()
}

async function sent(page: Page, method: string, act: () => Promise<void>) {
    const asked = page.waitForRequest((request) => request.method() === method)
    await act()

    return (await asked).postDataJSON() as Record<string, unknown> | null
}

test.describe("connecting an app from a database's page", () => {
    test('a database nothing uses offers it, and the app that is picked restarts with it', async ({ page }) => {
        await offering(page, [found('blog'), found('wiki', { server: 'forge-02' })])
        await expect(card(page)).toContainText('None yet. Coresmith fills in the variables of the app you connect.')
        await openDialog(page)

        const connect = dialog(page).getByRole('button', { name: /^Connect/ })
        await expect(dialog(page).getByRole('combobox', { name: 'Find an app' })).toBeFocused()
        await expect(connect).toBeDisabled()
        await expect(option(page, 'wiki')).toContainText('forge-02')
        await option(page, 'blog').click()

        await expect(note(page)).toContainText(
            "It takes a few seconds. If blog doesn't start with ledger_production, it goes back to its older settings."
        )
        await expect(dialog(page).getByRole('switch', { name: 'Restart blog now' })).toBeChecked()
        expect(
            await sent(page, 'POST', () => dialog(page).getByRole('button', { name: 'Connect and restart' }).click())
        ).toEqual({ app: found('blog').id, restart: true })
    })

    test('without the restart it only connects, and an app that uses another database is told what happens to it', async ({
        page
    }) => {
        await offering(page, [found('blog', { uses: 'blog_production' })])
        await openDialog(page)
        await option(page, 'blog').click()
        await expect(note(page)).toContainText(
            'blog uses blog_production now. It switches to ledger_production, and blog_production keeps its data.'
        )
        await dialog(page).getByRole('switch', { name: 'Restart blog now' }).click()
        expect(
            await sent(page, 'POST', () => dialog(page).getByRole('button', { name: 'Connect', exact: true }).click())
        ).toMatchObject({ restart: false })
    })

    test('a long list is searched, not scrolled', async ({ page }) => {
        await offering(
            page,
            ['atlas', 'blog', 'cart', 'desk'].map((name) => found(name)),
            42
        )
        await openDialog(page)
        await expect(dialog(page)).toContainText('Showing 4 of 42. Type to narrow it down.')
        await dialog(page).getByRole('combobox', { name: 'Find an app' }).fill('des')
        await expect(dialog(page).getByRole('option')).toHaveCount(1)
        await expect(dialog(page)).not.toContainText('Type to narrow it down.')
        await dialog(page).getByRole('combobox', { name: 'Find an app' }).press('Enter')
        await expect(note(page)).toContainText('Restart desk now')

        await dialog(page).getByRole('combobox', { name: 'Find an app' }).fill('nothing')
        await expect(dialog(page)).toContainText('No app matches.')
    })

    test('an app that has to wait says why, and one that is not deployed uses it later', async ({ page }) => {
        await offering(page, [
            found('blog', { reason: "blog is moving to another server. Connect it once it's there." }),
            found('wiki', { runs: false })
        ])
        await openDialog(page)
        await option(page, 'blog').click()
        await expect(note(page)).toHaveText("blog is moving to another server. Connect it once it's there.")
        await expect(dialog(page).getByRole('button', { name: 'Connect', exact: true })).toBeDisabled()

        await option(page, 'wiki').click()
        await expect(note(page)).toHaveText('wiki uses ledger_production from its next deploy.')
        await expect(dialog(page).getByRole('button', { name: 'Connect', exact: true })).toBeEnabled()
    })

    test('a database without tables suggests a deploy instead of a restart', async ({ page }) => {
        await offering(page, [found('blog')])
        await withProps(page, DATABASE, (props) => {
            if (props.health) {
                ;(props.health as Record<string, unknown>).tables = []
            }
        })
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await openDialog(page)
        await option(page, 'blog').click()
        await expect(note(page)).toContainText(
            'ledger_production has no tables yet. Leave this off and deploy blog, so its migrations make them.'
        )
        await expect(dialog(page).getByRole('switch', { name: 'Restart blog now' })).not.toBeChecked()
    })

    test('an app the server turns down keeps the dialog open with the reason', async ({ page }) => {
        await offering(page, [found('blog')])
        await page.route(APPS, (route) => (route.request().method() === 'GET' ? route.fallback() : route.continue()))
        await openDialog(page)
        await option(page, 'blog').click()
        await dialog(page).getByRole('button', { name: 'Connect and restart' }).click()
        await expect(dialog(page).getByRole('alert')).toHaveText('Pick an app from the list.')
        await expect(option(page, 'blog')).toBeVisible()
    })

    test('a list that does not load can be tried again', async ({ page }) => {
        await offering(page, [found('blog')])
        let broken = true
        await page.route(APPS, (route) =>
            route.request().method() === 'GET' && broken ? route.fulfill({ status: 500 }) : route.fallback()
        )
        await openDialog(page)
        await expect(dialog(page)).toContainText("Couldn't load your apps.")
        broken = false
        await dialog(page).getByRole('option', { name: 'Try again' }).click()
        await expect(option(page, 'blog')).toBeVisible()
    })

    test('disconnecting says what stays, and many apps are folded away', async ({ page }) => {
        const names = ['atlas', 'blog', 'cart', 'desk', 'edge', 'fern', 'gate']
        await offering(page, [], 0, names)
        await expect(card(page).getByRole('listitem')).toHaveCount(5)
        await card(page).getByRole('button', { name: 'Show all 7' }).click()
        await expect(card(page).getByRole('listitem')).toHaveCount(7)
        await noSidewaysScroll(page)

        await page.route(/\/connected\/fern$/, (route) =>
            route.fulfill({ status: 409, headers: { 'x-inertia-location': page.url() } })
        )
        await card(page).getByRole('button', { name: 'Disconnect fern' }).click()
        await expect(dialog(page)).toContainText(
            'Its variables stay as they are, so it keeps using ledger_production until you change them.'
        )
        await sent(page, 'DELETE', () => dialog(page).getByRole('button', { name: 'Disconnect' }).click())
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the list and the dialog have no serious or critical violations in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await offering(page, [found('blog', { uses: 'blog_production', server: 'forge-02' })], 12, ['atlas'])
            expect(await blockingViolations(page), `the page in ${theme}`).toEqual([])
            await openDialog(page)
            await option(page, 'blog').click()
            await expect(note(page)).toContainText('Restart blog now')
            expect(await blockingViolations(page), `the dialog in ${theme}`).toEqual([])
            await noSidewaysScroll(page)
            await dialog(page).getByRole('button', { name: 'Cancel' }).click()
            await expect(card(page).getByRole('button', { name: 'Connect an app' })).toBeFocused()
        })
    }
})
