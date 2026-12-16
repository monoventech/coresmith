// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { Page } from '@playwright/test'
import {
    blockingViolations,
    expect,
    gotoApplication,
    gotoDatabase,
    gotoServerTab,
    noSidewaysScroll,
    test,
    useTheme,
    withProps
} from './support/fixtures'

const DATABASE = /\/databases\/[\w.-]+$/

const app = (name: string, server: string | null, sql: string | null = null) => ({
    id: `app-${name}`,
    name,
    server,
    uses: { sql, redis: null },
    names: server ? null : { postgresql: name, mysql: name, redis: `${name}_redis` }
})

async function connectedTo(page: Page, link: Record<string, unknown>) {
    const current = { link }

    await withProps(page, DATABASE, (props) => {
        props.link_host = '10.206.0.1'
        props.connected = [
            { name: 'ledger', href: '/servers/forge-01/applications/ledger', server: null, link: null },
            { name: 'shop', href: '/servers/web-02/applications/shop', server: 'web-02', link: current.link }
        ]
    })

    return current
}

async function creating(page: Page) {
    await withProps(page, /\/databases\/create$/, (props) => {
        props.apps = [app('ledger', null), app('docs', null, 'docs'), app('shop', 'web-02')]
    })
    await gotoServerTab(page, 'forge-01', 'Databases')
    await page.getByRole('link', { name: 'Create a database' }).click()
    await expect(page.getByRole('heading', { level: 1, name: 'Create a database' })).toBeVisible()
}

test.describe('apps and databases on different servers', () => {
    test('a database is made for an app on another server after picking that server', async ({ page }) => {
        await creating(page)
        const place = page.getByLabel('The app runs on')
        const choice = page.getByLabel('App', { exact: true })

        await expect(place.locator('option')).toHaveText(['forge-01, this server', 'web-02'])
        await expect(choice.locator('option')).toHaveText(['Pick an app', 'ledger', 'docs (already uses docs)'])
        await expect(page.getByTestId('other-server-note')).toHaveCount(0)

        await place.selectOption('web-02')
        await expect(choice.locator('option')).toHaveText(['Pick an app', 'shop'])
        await expect(page.getByTestId('other-server-note')).toHaveText(
            'Coresmith makes a private, encrypted link between web-02 and forge-01. The database stays closed to everyone else.'
        )
        await choice.selectOption('app-shop')
        await expect(page.getByTestId('database-name-preview')).toHaveText(
            'Coresmith names it after shop, with a user of the same name.'
        )
        await noSidewaysScroll(page)
    })

    test('the page follows a new link until the app can reach the database', async ({ page }) => {
        const current = await connectedTo(page, { state: 'linking', error: null, retry: null })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        const apps = page.getByTestId('connected-apps')
        await expect(apps).toContainText('shop on web-02, linking…')
        await expect(apps.getByRole('link', { name: 'shop' })).toHaveAttribute('href', /web-02\/applications\/shop$/)

        current.link = { state: 'linked', error: null, retry: null }
        await expect(apps).not.toContainText('linking')
        await expect(apps).toContainText('shop on web-02')
        await expect(page.getByRole('main')).toContainText('PostgreSQL · on forge-01 · your servers only')
        await expect(page.getByRole('main')).toContainText(
            "Apps on forge-01 reach it over localhost, and apps on web-02 at 10.206.0.1 through a private link. It isn't exposed to the internet."
        )
        await expect(page.getByRole('main')).toContainText('reachable from localhost and web-02')
    })

    test('a link that failed says what to do and can be tried again', async ({ page }) => {
        const error =
            "web-02 and forge-01 can't reach each other. Allow UDP 51872 into one of them in your provider's firewall, then try again."
        await connectedTo(page, { state: 'failed', error, retry: '/servers/forge-01/links/01link/retry' })
        await page.route('**/links/01link/retry', (route) =>
            route.fulfill({ status: 409, headers: { 'x-inertia-location': page.url() } })
        )
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        const failed = page.getByTestId('link-failed')
        await expect(failed).toContainText(error)
        const sent = page.waitForRequest((request) => request.url().endsWith('/retry') && request.method() === 'POST')
        await failed.getByRole('button', { name: 'Try again' }).click()
        await sent
    })

    test('moving an app says which database stays where it is', async ({ page }) => {
        await page.route('**/applications/atlas/move', (route) =>
            route.fulfill({
                json: {
                    refusal: null,
                    deployed: true,
                    commit: '4f2c9d1',
                    servers: [{ id: 'bench', name: 'bench-01', usable: true, reason: null, note: null }],
                    domains: [],
                    check: { read: true, error: null },
                    data: null,
                    copies: [],
                    stays: ['shop stays on db-01. atlas keeps using it.']
                }
            })
        )
        await gotoApplication(page, 'forge-01', 'atlas')
        await page.getByRole('button', { name: 'Move to another server' }).click()
        await expect(page.getByRole('dialog').getByTestId('move-stays')).toHaveText(
            'shop stays on db-01. atlas keeps using it.'
        )
        await noSidewaysScroll(page)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`picking the server and a failed link have no serious or critical violations in ${theme}`, async ({
            page
        }) => {
            await useTheme(page, theme)
            await creating(page)
            await page.getByLabel('The app runs on').selectOption('web-02')
            expect(await blockingViolations(page), `creating in ${theme}`).toEqual([])

            await connectedTo(page, { state: 'failed', error: 'web-02 stopped answering.', retry: '/retry' })
            await gotoDatabase(page, 'forge-01', 'ledger_production')
            await expect(page.getByTestId('link-failed')).toBeVisible()
            expect(await blockingViolations(page), `a failed link in ${theme}`).toEqual([])
        })
    }
})
