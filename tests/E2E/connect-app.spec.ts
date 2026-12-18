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
    uses: { kind: 'database' | 'hidden' | 'sqlite' | 'elsewhere'; name: string | null } | null
    when: 'restart' | 'start' | 'deploy' | 'away' | 'later'
    reason: string | null
}

const found = (name: string, more: Partial<Found> = {}): Found => ({
    id: `01k0000000000000000000${name.padEnd(4, '0').slice(0, 4)}`,
    name,
    server: null,
    uses: null,
    when: 'restart',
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

async function offering(page: Page, apps: Found[], total = apps.length, connected: string[] = [], tables = ['orders']) {
    await withProps(page, DATABASE, (props) => {
        if (props.database) {
            props.connected = connected.map(connectedApp)
            props.health = {
                ...(props.health as Record<string, unknown>),
                state: 'read',
                tables: tables.map((name) => ({ name, rows: 1, size: '8 KB', share: 1 }))
            }
        }
    })
    await page.route(/\/databases\/[\w.-]+\/tables$/, (route) =>
        route.fulfill({ json: { empty: tables.length === 0 } })
    )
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
        await offering(page, [found('blog', { uses: { kind: 'database', name: 'blog_production' } })])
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

    test('an app that has to wait says why', async ({ page }) => {
        await offering(page, [
            found('blog', { reason: "blog is moving to another server. Connect it once it's there." }),
            found('wiki')
        ])
        await openDialog(page)
        await option(page, 'blog').click()
        await expect(note(page)).toHaveText("blog is moving to another server. Connect it once it's there.")
        await expect(dialog(page).getByRole('button', { name: 'Connect', exact: true })).toBeDisabled()
        await option(page, 'wiki').click()
        await expect(dialog(page).getByRole('button', { name: 'Connect and restart' })).toBeEnabled()
    })

    test('each app says when it uses the database, and what becomes of the one it has', async ({ page }) => {
        const says: [Partial<Found>, string][] = [
            [{ when: 'deploy' }, 'blog uses ledger_production from its next deploy.'],
            [{ when: 'start' }, "blog isn't running. It uses ledger_production when it starts."],
            [
                { when: 'away' },
                "blog's server isn't answering, so blog keeps its older settings until it restarts or deploys."
            ],
            [
                { when: 'later', uses: { kind: 'hidden', name: null } },
                'blog uses another database now. It switches to ledger_production, and the other one keeps its data. blog keeps its older settings until someone who can change it restarts or deploys it.'
            ],
            [
                { when: 'deploy', uses: { kind: 'sqlite', name: null } },
                "blog keeps its data in SQLite now. It switches to ledger_production, and that data doesn't come along. blog uses ledger_production from its next deploy."
            ],
            [
                { when: 'deploy', uses: { kind: 'elsewhere', name: 'db.example.com' } },
                "blog uses a database at db.example.com now. Coresmith changes its variables to ledger_production, and the data there doesn't come along. blog uses ledger_production from its next deploy."
            ]
        ]
        const offered: Found[] = []
        await offering(page, offered)

        for (const [more, sentence] of says) {
            offered.splice(0, offered.length, found('blog', more))
            await openDialog(page)
            await option(page, 'blog').click()
            await expect(note(page)).toHaveText(sentence)
            await dialog(page).getByRole('button', { name: 'Cancel' }).click()
            await expect(dialog(page)).toHaveCount(0)
        }
    })

    test('typing narrows the list at once, so Enter never takes an app from before', async ({ page }) => {
        await offering(
            page,
            ['atlas', 'blog', 'desk'].map((name) => found(name))
        )
        await openDialog(page)
        await expect(dialog(page).getByRole('option')).toHaveCount(3)
        const input = dialog(page).getByRole('combobox', { name: 'Find an app' })
        await input.fill('desk')
        await input.press('Enter')
        await expect(note(page)).toContainText('Restart desk now')
    })

    test('a screen reader hears which app the arrow keys are on', async ({ page }) => {
        await offering(
            page,
            ['atlas', 'blog'].map((name) => found(name))
        )
        await openDialog(page)
        await expect(option(page, 'blog')).toBeVisible()
        const input = dialog(page).getByRole('combobox', { name: 'Find an app' })

        for (const [key, name] of [
            ['ArrowDown', 'blog'],
            ['ArrowUp', 'atlas']
        ]) {
            await input.press(key)
            await expect(input).toHaveAttribute(
                'aria-activedescendant',
                await option(page, name).evaluate((node) => node.id)
            )
        }
    })

    test('on a small phone the whole dialog can be reached', async ({ page }) => {
        await page.setViewportSize({ width: 375, height: 553 })
        await offering(
            page,
            ['atlas', 'blog', 'cart', 'desk', 'edge', 'fern', 'gate', 'hive'].map((name) =>
                found(name, { uses: { kind: 'database', name: `${name}_production` } })
            ),
            42
        )
        await openDialog(page)
        await option(page, 'atlas').click()
        const connect = dialog(page).getByRole('button', { name: 'Connect and restart' })
        await connect.scrollIntoViewIfNeeded()
        await expect(connect).toBeInViewport({ ratio: 1 })
        await noSidewaysScroll(page)
    })

    test('an app that still runs with the database says so, and apps kept from someone are counted', async ({
        page
    }) => {
        await offering(page, [], 0, ['atlas'])
        await withProps(page, DATABASE, (props) => {
            if (props.database) {
                props.connected = [
                    connectedApp('atlas'),
                    { ...connectedApp('relay'), left: true, disconnect_href: null }
                ]
                props.connected_hidden = 2
            }
        })
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await expect(card(page).getByRole('listitem').nth(1)).toContainText(
            'relay runs with it until it restarts or deploys'
        )
        await expect(card(page).getByRole('button', { name: 'Disconnect relay' })).toHaveCount(0)
        await expect(card(page)).toContainText("2 apps you can't see use it too.")
        await page.getByRole('button', { name: 'Delete this database' }).click()
        await expect(dialog(page)).toContainText('Everything in it is gone, and atlas and relay stop working.')
    })

    test('a database without tables suggests a deploy instead of a restart', async ({ page }) => {
        await offering(page, [found('blog')], 1, [], [])
        await openDialog(page)
        await option(page, 'blog').click()
        await expect(note(page)).toContainText(
            'ledger_production has no tables yet. Leave this off and deploy blog, so its migrations make them.'
        )
        await expect(dialog(page).getByRole('switch', { name: 'Restart blog now' })).not.toBeChecked()
    })

    test('it asks the database for its tables when it opens, and waits for the answer', async ({ page }) => {
        await offering(page, [found('blog')])
        let answer = () => {}
        const asked = new Promise<void>((resolve) => (answer = resolve))
        await page.route(/\/databases\/[\w.-]+\/tables$/, async (route) => {
            await asked
            await route.fulfill({ json: { empty: true } })
        })
        await openDialog(page)
        await option(page, 'blog').click()
        await expect(note(page)).toContainText('Checking whether ledger_production has tables…')
        await expect(dialog(page).getByRole('button', { name: /^Connect/ })).toBeDisabled()
        answer()
        await expect(note(page)).toContainText('ledger_production has no tables yet.')
        await expect(dialog(page).getByRole('switch', { name: 'Restart blog now' })).not.toBeChecked()
        await expect(dialog(page).getByRole('button', { name: 'Connect', exact: true })).toBeEnabled()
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
            await offering(
                page,
                [found('blog', { uses: { kind: 'database', name: 'blog_production' }, server: 'forge-02' })],
                12,
                ['atlas']
            )
            expect(await blockingViolations(page), `the page in ${theme}`).toEqual([])
            await card(page).getByRole('button', { name: 'Connect an app' }).press('Enter')
            await option(page, 'blog').click()
            await expect(note(page)).toContainText('Restart blog now')
            expect(await blockingViolations(page), `the dialog in ${theme}`).toEqual([])
            await noSidewaysScroll(page)
            await dialog(page).getByRole('button', { name: 'Cancel' }).click()
            await expect(card(page).getByRole('button', { name: 'Connect an app' })).toBeFocused()
        })
    }
})
