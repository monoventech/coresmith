// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { Page } from '@playwright/test'
import {
    blockingViolations,
    expect,
    gotoDatabase,
    noSidewaysScroll,
    test,
    useTheme,
    withProps
} from './support/fixtures'

const PAGE = /\/databases\/[\w.-]+$/
const card = (page: Page) => page.getByTestId('pool-card')
const dialog = (page: Page) => page.getByRole('dialog')

const OFF = {
    state: 'off',
    changing: false,
    stopped: false,
    error: null,
    mode: 'session',
    size: 20,
    usual: 20,
    fewest: 5,
    most: 80,
    port: 6432,
    to_restart: [] as string[],
    more_to_restart: 0,
    restarting: false,
    can_restart: true,
    to_edit: [] as string[],
    can_change: true
}
const ON = { ...OFF, state: 'on' }
const APPS = ['ledger', 'storefront'].map((name) => ({ name, href: `#${name}`, server: null, link: null, runs: true }))

async function showing(page: Page, pool: Record<string, unknown> | null) {
    const current: { pool: Record<string, unknown> | null; next?: Record<string, unknown> | null } = { pool }

    await withProps(page, PAGE, (props) => {
        props.pool = current.pool
        props.connected = APPS
    })
    await page.route('**/pool', (route) => {
        if (route.request().method() === 'GET') {
            return route.fulfill({ json: { numbers: { clients: 9, waiting: 2, busy: 7, open: 12 } } })
        }

        if (current.next !== undefined) {
            current.pool = current.next
            current.next = undefined
        }

        return route.fulfill({ status: 409, headers: { 'x-inertia-location': page.url() } })
    })
    await gotoDatabase(page, 'forge-01', 'ledger_production')

    return current
}

async function sending(page: Page, method: string, act: () => Promise<void>) {
    const sent = page.waitForRequest((request) => request.url().endsWith('/pool') && request.method() === method)
    const loaded = page.waitForEvent('load')

    await act()

    const body = (await sent).postDataJSON() as Record<string, unknown> | null

    await loaded

    return body
}

test.describe('connection pooling', () => {
    test('turning it on asks how the apps connect, then the card follows along', async ({ page }) => {
        const current = await showing(page, OFF)

        await expect(card(page)).toContainText('Keeps connections to PostgreSQL open and lends them to your apps.')
        await card(page).getByRole('button', { name: 'Turn on' }).click()
        await expect(dialog(page)).toContainText(
            "Once it's ready, Coresmith restarts ledger and storefront to use it, which takes a few seconds."
        )
        await expect(dialog(page).getByRole('radio', { name: 'They open one for each request' })).toBeChecked()
        await expect(dialog(page).getByLabel('Connections to PostgreSQL')).toHaveValue('20')
        await expect(dialog(page)).toContainText('A queue worker, or anything else that keeps running, holds one')
        await dialog(page).getByRole('radio', { name: 'They keep theirs open' }).click()
        await expect(dialog(page)).not.toContainText('A queue worker')
        await dialog(page).getByLabel('Connections to PostgreSQL').fill('30')

        current.next = { ...OFF, state: 'starting', mode: 'transaction', size: 30 }
        const body = await sending(page, 'POST', () => dialog(page).getByRole('button', { name: 'Turn on' }).click())
        expect(body).toEqual({ mode: 'transaction', size: 30 })
        await expect(card(page).getByRole('status')).toContainText('Setting it up on forge-01.')

        current.pool = {
            ...ON,
            mode: 'transaction',
            size: 30,
            to_restart: ['ledger', 'storefront'],
            more_to_restart: 1,
            restarting: true
        }
        await expect(card(page)).toContainText('Up to 30 connections, for apps that keep theirs open.', {
            timeout: 15_000
        })
        await expect(card(page).getByTestId('pool-numbers')).toHaveText('7 in use now, 2 waiting for one.')
        await expect(card(page).getByRole('status')).toHaveText('Restarting ledger, storefront and 1 more to use it.')
        await expect(card(page)).toContainText('Deploys run migrations straight on PostgreSQL.')
    })

    test('a refusal says why and can be tried again with the same answers', async ({ page }) => {
        await showing(page, {
            ...OFF,
            state: 'failed',
            mode: 'transaction',
            size: 12,
            error: 'Something else on forge-01 already uses port 6432. Stop it, or move it to another port, then try again.'
        })
        await expect(card(page).getByRole('alert')).toContainText('then try again. Your apps connect as before.')
        await card(page).getByRole('button', { name: 'Try again' }).click()
        await expect(dialog(page).getByRole('radio', { name: 'They keep theirs open' })).toBeChecked()
        await expect(dialog(page).getByLabel('Connections to PostgreSQL')).toHaveValue('12')
    })

    test('turning it off asks first, and says who still goes through it', async ({ page }) => {
        const current = await showing(page, ON)
        await card(page).getByRole('button', { name: 'Turn off' }).click()
        await expect(dialog(page)).toContainText(
            'Coresmith restarts ledger and storefront to connect straight to PostgreSQL, which takes a few seconds.'
        )

        current.next = { ...OFF, state: 'ending', to_restart: ['ledger'], restarting: true }
        await sending(page, 'DELETE', () => dialog(page).getByRole('button', { name: 'Turn off' }).click())
        await expect(card(page).getByRole('status')).toHaveText(
            'Turning it off. Restarting ledger to connect straight to PostgreSQL.'
        )

        current.next = { ...ON, size: 20 }
        const body = await sending(page, 'POST', () =>
            card(page).getByRole('button', { name: 'Turn it back on' }).click()
        )
        expect(body).toEqual({ mode: 'session', size: 20 })
        await card(page).getByRole('button', { name: 'Change' }).click()
        await expect(dialog(page)).toContainText('Your apps keep using the pool while it changes.')
    })

    test('an app that kept the port in its own variables is named, with what to change', async ({ page }) => {
        await showing(page, { ...OFF, state: 'ending', to_restart: ['ledger'], to_edit: ['atlas', 'storefront'] })
        await expect(card(page).getByRole('status')).toContainText(
            "Turned off, and it keeps running until you're done: ledger has to restart. Change port 6432 to 5432 in the variables of atlas and storefront, then restart them."
        )
        await noSidewaysScroll(page)
    })

    test('an app that still goes round the pool is named, and restarting it is one click', async ({ page }) => {
        await showing(page, { ...ON, to_restart: ['ledger'] })
        await page.route('**/apps/restart', (route) =>
            route.fulfill({ status: 409, headers: { 'x-inertia-location': page.url() } })
        )
        await expect(card(page).getByRole('status')).toContainText('ledger still connects straight to PostgreSQL.')
        const sent = page.waitForRequest((request) => request.url().endsWith('/apps/restart'))
        const loaded = page.waitForEvent('load')
        await card(page).getByRole('button', { name: 'Restart it' }).click()
        expect((await sent).method()).toBe('POST')
        await loaded
    })

    test('a change under way keeps the pool, and one that fails says why', async ({ page }) => {
        const current = await showing(page, { ...ON, changing: true })
        await expect(card(page).getByRole('status')).toHaveText('Saving your change. Apps keep using the pool.')
        await expect(card(page).getByRole('button', { name: 'Change' })).toBeDisabled()
        await expect(card(page).getByRole('button', { name: 'Turn off' })).toBeDisabled()

        current.pool = { ...ON, error: 'PostgreSQL on forge-01 refused the setup.' }
        await expect(card(page).getByRole('alert')).toHaveText('PostgreSQL on forge-01 refused the setup.', {
            timeout: 15_000
        })
        await expect(card(page).getByRole('button', { name: 'Change' })).toBeEnabled()
    })

    test('a pool that stopped says what that means, and can be started at once', async ({ page }) => {
        const current = await showing(page, {
            ...ON,
            mode: 'transaction',
            size: 35,
            stopped: true,
            error: 'Something else on forge-01 already uses port 6432.'
        })
        const alert = card(page).getByRole('alert')

        await expect(alert).toContainText("so apps that use it can't reach this database")
        await expect(alert).toContainText('Something else on forge-01 already uses port 6432.')
        await expect(card(page).getByTestId('pool-numbers')).toHaveCount(0)

        current.next = { ...ON, mode: 'transaction', size: 35 }
        const body = await sending(page, 'POST', () => alert.getByRole('button', { name: 'Start it now' }).click())

        expect(body).toEqual({ mode: 'transaction', size: 35 })
        await expect(card(page).getByRole('alert')).toHaveCount(0)
        await expect(card(page).getByTestId('pool-numbers')).toBeVisible()
    })

    test('someone who may not change it sees where it stands', async ({ page }) => {
        const current = await showing(page, { ...ON, can_change: false, can_restart: false, to_restart: ['ledger'] })
        await expect(card(page)).toContainText('Up to 20 connections')
        await expect(card(page).getByRole('button')).toHaveCount(0)

        current.pool = { ...OFF, state: 'failed', can_change: false, error: "The pool didn't start on forge-01." }
        await page.reload()
        await expect(card(page).getByRole('alert')).toContainText("The pool didn't start on forge-01.")
        await expect(card(page).getByRole('button')).toHaveCount(0)
    })
})

for (const theme of ['light', 'dark'] as const) {
    test(`a stopped pool has no serious or critical violations in ${theme}`, async ({ page }) => {
        await useTheme(page, theme)
        await showing(page, { ...ON, stopped: true, error: 'Something else on forge-01 already uses port 6432.' })
        await expect(card(page).getByRole('alert')).toBeVisible()
        await noSidewaysScroll(page)
        expect(await blockingViolations(page), `the stopped pool in ${theme}`).toEqual([])
    })

    test(`connection pooling has no serious or critical violations in ${theme}`, async ({ page }) => {
        await useTheme(page, theme)
        await showing(page, { ...ON, to_restart: ['ledger'] })
        await expect(card(page).getByTestId('pool-numbers')).toBeVisible()
        await noSidewaysScroll(page)
        expect(await blockingViolations(page), `the card in ${theme}`).toEqual([])
        await card(page).getByRole('button', { name: 'Change' }).click()
        await expect(dialog(page)).toBeVisible()
        expect(await blockingViolations(page), `the dialog in ${theme}`).toEqual([])
    })
}
