// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { Page } from '@playwright/test'
import {
    blockingViolations,
    expect,
    gotoApplication,
    gotoDatabase,
    noSidewaysScroll,
    test,
    useTheme,
    withProps
} from './support/fixtures'

const APP = /\/applications\/[\w.-]+$/
const DATABASE = /\/databases\/[\w.-]+$/
const dialog = (page: Page) => page.getByRole('dialog')
const card = (page: Page) => page.getByTestId('environment-card')
const REASON =
    "The web process didn't start. It logged: Error: API_TOKEN is missing. It runs with its older settings again."

type Settings = { state: string; error: string | null; server?: string; follows?: boolean } | null

async function showingApp(page: Page, settings: Settings, restarts = true) {
    const current: { settings: Settings; next?: Settings } = { settings }

    await withProps(page, APP, (props) => {
        const application = props.application as Record<string, unknown> | undefined

        if (application) {
            application.settings = current.settings
            application.restarts = restarts
        }
    })
    await page.route(/\/env(\/restart)?$/, (route) => {
        if (current.next !== undefined) {
            current.settings = current.next
            current.next = undefined
        }

        return route.fulfill({ status: 409, headers: { 'x-inertia-location': page.url() } })
    })
    await gotoApplication(page, 'forge-01', 'atlas')

    return current
}

async function sending(page: Page, ending: string, act: () => Promise<void>) {
    const sent = page.waitForRequest((request) => request.url().endsWith(ending) && request.method() !== 'GET')
    const loaded = page.waitForEvent('load')

    await act()

    const body = (await sent).postDataJSON() as Record<string, unknown> | null

    await loaded

    return body
}

test.describe("an app's new values", () => {
    test.skip(({ isMobile }) => isMobile, "phones don't show the environment card")

    test('are saved and used at once, or saved for the next restart', async ({ page }) => {
        const current = await showingApp(page, null)
        const edit = () => page.getByRole('button', { name: 'Edit variables' }).click()

        await edit()
        await expect(dialog(page)).toContainText(
            "If atlas doesn't start with the new ones, it goes back to the older ones."
        )
        await dialog(page).getByRole('textbox', { name: 'Environment variables' }).fill('LOG_LEVEL=debug')
        current.next = { state: 'restarting', error: null }
        expect(
            await sending(page, '/env', () => dialog(page).getByRole('button', { name: 'Save and restart' }).click())
        ).toMatchObject({ env: 'LOG_LEVEL=debug', restart: true })
        await gotoApplication(page, 'forge-01', 'atlas')
        await expect(card(page).getByRole('status')).toHaveText('Restarting atlas with the new values.')

        current.settings = null
        await expect(card(page).getByRole('status')).toHaveCount(0, { timeout: 10_000 })

        await edit()
        await dialog(page).getByRole('textbox', { name: 'Environment variables' }).fill('LOG_LEVEL=info')
        current.next = { state: 'older', error: null }
        expect(
            await sending(page, '/env', () => dialog(page).getByRole('button', { name: 'Save', exact: true }).click())
        ).toMatchObject({ env: 'LOG_LEVEL=info', restart: false })
        await gotoApplication(page, 'forge-01', 'atlas')
        await expect(card(page).getByRole('status')).toContainText('atlas still runs with the older values.')
        await sending(page, '/env/restart', () => card(page).getByRole('button', { name: 'Restart it' }).click())
    })

    test('that keep the app from starting say why, and can be tried again', async ({ page }) => {
        await showingApp(page, { state: 'failed', error: REASON })
        await expect(card(page).getByRole('status')).toContainText(
            `atlas couldn't restart with the new values. ${REASON}`
        )
        await expect(card(page).getByRole('button', { name: 'Try again' })).toBeVisible()
        await noSidewaysScroll(page)
    })

    test('may differ from what runs after a deploy stopped partway, and a restart settles it', async ({ page }) => {
        await showingApp(page, { state: 'unsure', error: null })
        await expect(card(page).getByRole('status')).toContainText(
            'atlas may run with other values, because its last deploy or restart stopped partway.'
        )
        await sending(page, '/env/restart', () => card(page).getByRole('button', { name: 'Restart it' }).click())
    })

    test("wait for a server that doesn't answer", async ({ page }) => {
        await showingApp(page, { state: 'away', error: null, server: 'forge-01', follows: false })
        await expect(card(page).getByRole('status')).toHaveText(
            "forge-01 isn't answering, so atlas can't have the new values yet."
        )
        await expect(card(page).getByRole('button', { name: 'Restart it' })).toHaveCount(0)
    })

    test('wait for a deploy when nothing runs yet', async ({ page }) => {
        await showingApp(page, null, false)
        await page.getByRole('button', { name: 'Edit variables' }).click()
        await expect(dialog(page)).toContainText('They apply at the next deploy.')
        await expect(dialog(page).getByRole('button', { name: 'Save', exact: true })).toBeVisible()
        await expect(dialog(page).getByRole('button', { name: 'Save and restart' })).toHaveCount(0)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`have no serious or critical violations in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await showingApp(page, { state: 'failed', error: REASON })
            await expect(card(page).getByRole('button', { name: 'Try again' })).toBeVisible()
            expect(await blockingViolations(page), `the card in ${theme}`).toEqual([])
            await page.getByRole('button', { name: 'Edit variables' }).click()
            await expect(dialog(page)).toBeVisible()
            expect(await blockingViolations(page), `the dialog in ${theme}`).toEqual([])
        })
    }
})

test.describe("a database's apps", () => {
    const app = (name: string, settings: Settings, more: Record<string, unknown> = {}) => ({
        name,
        href: `#${name}`,
        server: null,
        away: false,
        link: null,
        runs: true,
        settings,
        can_restart: true,
        ...more
    })

    test("that can't be reached are named before a password changes", async ({ page }) => {
        await withProps(page, DATABASE, (props) => {
            props.connected = [app('atlas', null), app('relay', null, { server: 'forge-09', away: true })]
        })
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await page.getByRole('button', { name: 'Rotate password' }).click()
        await expect(dialog(page)).toContainText(
            "Coresmith gives the new password to atlas and relay, and restarts atlas, which takes a few seconds. forge-09 isn't answering, so relay can't use ledger_production until it does."
        )
        await noSidewaysScroll(page)
    })

    test('that still run with older settings are named, and one button restarts them', async ({ page }) => {
        const current = {
            connected: [
                app('atlas', { state: 'older', error: null }),
                app('blog', { state: 'older', error: null }),
                app('shop', null),
                app('wiki', { state: 'failed', error: REASON }),
                app('notes', { state: 'away', error: null, server: 'forge-09', follows: true }),
                app('press', { state: 'away', error: null, server: 'forge-09', follows: true })
            ]
        }

        await withProps(page, DATABASE, (props) => {
            props.connected = current.connected
        })
        await page.route('**/apps/restart', (route) => {
            current.connected = [app('atlas', { state: 'restarting', error: null }), app('shop', null)]

            return route.fulfill({ status: 409, headers: { 'x-inertia-location': page.url() } })
        })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        const apps = page.getByTestId('connected-apps')
        await expect(apps.getByTestId('older-settings')).toContainText(
            'atlas and blog still run with the older settings.'
        )
        await expect(apps.getByTestId('older-settings')).toContainText("wiki couldn't restart with the new settings.")
        await expect(apps.getByTestId('away-settings')).toHaveText(
            "forge-09 isn't answering. notes and press get the new settings once it does, or when you move them to another server."
        )
        await noSidewaysScroll(page)
        expect(await blockingViolations(page)).toEqual([])

        await sending(page, '/apps/restart', () => apps.getByRole('button', { name: 'Restart them' }).click())
        await expect(apps.getByRole('status')).toHaveText('Restarting atlas with the new settings.')
        current.connected = [app('atlas', null), app('shop', null)]
        await expect(apps.getByRole('status')).toHaveCount(0, { timeout: 10_000 })
    })
})
