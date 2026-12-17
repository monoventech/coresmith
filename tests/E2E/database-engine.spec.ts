// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { Page } from '@playwright/test'
import {
    blockingViolations,
    databaseRow,
    dialog,
    expect,
    gotoDatabase,
    gotoServerTab,
    noSidewaysScroll,
    test,
    useTheme,
    withProps
} from './support/fixtures'

const health = {
    state: 'read',
    size: '412 MB',
    version: 'PostgreSQL 18.7',
    running: '12 days',
    connections: 96,
    max_connections: 100,
    crowded: true,
    tables: [{ name: 'entries', rows: 1204332, size: '310 MB', share: 100 }]
}

const engine = {
    name: 'PostgreSQL',
    memory_mb: 128,
    max_connections: 100,
    suggested_mb: 512,
    smallest_mb: 128,
    largest_mb: 2048,
    step_mb: 1,
    fewest: 20,
    pooling: false,
    most: 400,
    restarts: true,
    changing: false,
    error: null,
    can_change: true
}

async function engineShowing(page: Page, props: Record<string, unknown> = {}) {
    await withProps(page, /\/databases\/[\w.-]+$/, (current) => {
        current.health = health
        current.engine = { ...engine, ...props }
    })
}

const card = (page: Page) => page.getByTestId('engine-card')

test.describe('memory and connections', () => {
    test('the suggestion is one click away, and saving asks before PostgreSQL restarts', async ({ page }) => {
        await engineShowing(page)
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(card(page)).toContainText('Every PostgreSQL database on forge-01 shares these.')
        await expect(page.getByTestId('health-crowded')).toContainText('Raise the limit under Memory and connections.')
        await expect(card(page).getByLabel('Memory')).toHaveValue('128')
        await expect(card(page).getByRole('button', { name: 'Save' })).toBeDisabled()

        await card(page).getByRole('button', { name: 'Use 512 MB' }).click()
        await expect(card(page).getByLabel('Memory')).toHaveValue('512')
        await expect(card(page).getByRole('button', { name: /^Use / })).toHaveCount(0)
        await card(page).getByLabel('Connections').fill('200')
        await card(page).getByRole('button', { name: 'Save' }).click()

        await expect(dialog(page).getByRole('heading', { name: 'Restart PostgreSQL on forge-01?' })).toBeVisible()
        await expect(dialog(page)).toContainText("Until it's back, apps can't reach their PostgreSQL databases")

        await page.route('**/databases/*/engine', (route) =>
            route.fulfill({ status: 409, headers: { 'x-inertia-location': page.url() } })
        )
        const sent = page.waitForRequest((request) => request.url().endsWith('/engine') && request.method() === 'PUT')
        const reloaded = page.waitForEvent('load')
        await dialog(page).getByRole('button', { name: 'Save and restart' }).click()

        expect((await sent).postDataJSON()).toEqual({ memory_mb: 512, max_connections: 200 })
        await reloaded
        await noSidewaysScroll(page)
    })

    test("the Health card leads to the engine's log, with only the databases showing", async ({ page }) => {
        await engineShowing(page)
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await page.getByTestId('health-card').getByRole('link', { name: "See the engine's log" }).click()

        await expect(page.getByRole('heading', { level: 1, name: 'Logs' })).toBeVisible()
        await expect(page).toHaveURL(/window=24h/)
        await expect(page).toHaveURL(/sources/)
    })

    test('connection pooling sets how low the connections can go', async ({ page }) => {
        await engineShowing(page, { fewest: 40, pooling: true })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(card(page)).toContainText('The most is 400. Connection pooling needs at least 40.')
        await expect(card(page).getByLabel('Connections')).toHaveAttribute('min', '40')
    })

    test('numbers the server refuses say why, and stay as typed', async ({ page }) => {
        await engineShowing(page, { memory_mb: 1024, largest_mb: 999999, most: 999999 })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await card(page).getByLabel('Memory').fill('99999')
        await card(page).getByLabel('Connections').fill('9999')
        await card(page).getByRole('button', { name: 'Save' }).click()
        await dialog(page).getByRole('button', { name: 'Save and restart' }).click()

        await expect(card(page)).toContainText(/Enter between 128 and [\d]+ MB\./)
        await expect(card(page)).toContainText(/Enter between 20 and [\d]+ connections\./)
        await expect(card(page).getByLabel('Memory')).toHaveValue('99999')
        await expect(card(page).getByLabel('Connections')).toHaveValue('9999')
    })

    test('MySQL takes them without asking, and the form waits while they go in', async ({ page }) => {
        await engineShowing(page, { name: 'MySQL', restarts: false, step_mb: 128, max_connections: 151 })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        const sent = page.waitForRequest((request) => request.url().endsWith('/engine') && request.method() === 'PUT')
        const reloaded = page.waitForEvent('load')
        await page.route('**/databases/*/engine', (route) =>
            route.fulfill({ status: 409, headers: { 'x-inertia-location': page.url() } })
        )
        await card(page).getByRole('button', { name: 'Use 512 MB' }).click()
        await card(page).getByRole('button', { name: 'Save' }).click()
        expect((await sent).postDataJSON()).toEqual({ memory_mb: 512, max_connections: 151 })
        await reloaded
        await page.unrouteAll({ behavior: 'ignoreErrors' })

        await engineShowing(page, { name: 'MySQL', restarts: false, memory_mb: 512, changing: true })
        await page.reload()
        await expect(card(page).getByRole('status')).toContainText('MySQL is taking the new settings.')
        await expect(card(page).getByLabel('Memory')).toBeDisabled()
        await expect(card(page).getByRole('button', { name: 'Save' })).toBeDisabled()
    })

    test('a change that failed says what happened, and someone who may not change it only reads it', async ({
        page
    }) => {
        const error =
            "PostgreSQL didn't start with 2048 MB and 400 connections, so Coresmith put the old settings back."
        await engineShowing(page, { error })
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await expect(card(page).getByRole('alert')).toHaveText(error)
        await page.unrouteAll({ behavior: 'ignoreErrors' })

        await engineShowing(page, { can_change: false })
        await page.reload()
        await expect(card(page)).toContainText('PostgreSQL keeps up to 128 MB of data in memory')
        await expect(card(page).getByLabel('Memory')).toHaveCount(0)
        await expect(page.getByTestId('health-crowded')).not.toContainText('Raise the limit')
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the card and its question have no serious or critical violations in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await engineShowing(page)
            await gotoDatabase(page, 'forge-01', 'ledger_production')
            await expect(card(page)).toBeVisible()
            expect(await blockingViolations(page), `the card in ${theme}`).toEqual([])

            await card(page).getByRole('button', { name: 'Use 512 MB' }).click()
            await card(page).getByRole('button', { name: 'Save' }).click()
            await expect(dialog(page).getByRole('heading', { name: 'Restart PostgreSQL on forge-01?' })).toBeVisible()
            expect(await blockingViolations(page), `the question in ${theme}`).toEqual([])
        })
    }
})

const stopped = { name: 'PostgreSQL', since: 'today 08:41', error: null, can_start: true }

async function engineStopped(page: Page, props: Record<string, unknown> = {}) {
    await withProps(page, /\/databases\/[\w.-]+$/, (current) => {
        current.health = health
        current.engine = { ...engine, can_change: true }
        current.stopped = { ...stopped, ...props }
        current.database = { ...(current.database as Record<string, unknown>), status: 'down' }
    })
}

const banner = (page: Page) => page.getByTestId('engine-stopped')

test.describe('an engine that stopped', () => {
    test('its databases say so, and one click starts it', async ({ page }) => {
        await engineStopped(page)
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(banner(page)).toContainText("PostgreSQL on forge-01 isn't running.")
        await expect(banner(page)).toContainText(
            "Apps can't reach their databases. Coresmith found it stopped today 08:41."
        )
        await expect(page.getByText('Not running', { exact: true })).toBeVisible()
        await expect(page.getByTestId('health-stopped')).toHaveText(
            "There's nothing to read while PostgreSQL is stopped."
        )
        await expect(page.getByTestId('health-card').getByRole('link', { name: "See the engine's log" })).toBeVisible()
        await expect(page.getByTestId('queries-card')).toHaveCount(0)
        await noSidewaysScroll(page)

        const sent = page.waitForRequest(
            (request) => request.url().endsWith('/engine/start') && request.method() === 'POST'
        )
        await banner(page).getByRole('button', { name: 'Start PostgreSQL' }).click()
        await sent
        await expect(banner(page).getByRole('button', { name: 'Starting…' })).toBeDisabled()
    })

    test('a start that failed says why and can be tried again', async ({ page }) => {
        const error =
            'PostgreSQL didn\'t start on forge-01. It said: could not write lock file "postmaster.pid": No space left on device'
        await engineStopped(page, { error })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(banner(page)).toContainText(error)
        await expect(banner(page).getByRole('button', { name: 'Start PostgreSQL' })).toBeEnabled()
    })

    test('someone who may not change the server reads it without a button', async ({ page }) => {
        await engineStopped(page, { can_start: false })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(banner(page)).toBeVisible()
        await expect(banner(page).getByRole('button')).toHaveCount(0)
    })

    test("the server's list of databases shows which are down", async ({ page }) => {
        await withProps(page, /\/databases(\?.*)?$/, (current) => {
            for (const database of current.databases as { name: string; status: string }[]) {
                database.status = database.name === 'ledger_production' ? 'down' : database.status
            }
        })
        await gotoServerTab(page, 'forge-01', 'Databases')

        await expect(databaseRow(page, 'ledger_production')).toContainText('Not running')
        await expect(databaseRow(page, 'atlas_production')).toContainText('Ready')
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`it has no serious or critical violations in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await engineStopped(page)
            await gotoDatabase(page, 'forge-01', 'ledger_production')
            await expect(banner(page)).toBeVisible()
            expect(await blockingViolations(page), `the page in ${theme}`).toEqual([])
        })
    }
})
