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
    withInertia
} from './support/fixtures'

const accesses = [
    {
        value: 'read',
        label: 'Read only',
        description: 'For reports, dashboards and AI agents. It can look at every table and change nothing.'
    },
    {
        value: 'write',
        label: 'Read and write',
        description: "It can add, change and delete rows. It can't change the tables themselves."
    }
]

const rows = [
    { id: '01aaaaaaaaaaaaaaaaaaaaaaaa', name: 'analytics', access: 'Read only' },
    { id: '01bbbbbbbbbbbbbbbbbbbbbbbb', name: 'importer', access: 'Read and write' }
]

const tunnel = {
    host: '203.0.113.7',
    port: 22,
    user: 'root',
    local_port: 15432,
    allowed: true,
    signs_in: true,
    own_machine: false
}

async function usersShowing(page: Page, users: Record<string, unknown> = {}, flash: Record<string, string> = {}) {
    await withInertia(page, /\/databases\/[\w.-]+$/, (body) => {
        body.props.users = { rows, accesses, full: false, can_change: true, ...users }
        body.props.tunnel = tunnel
        body.flash = { ...body.flash, ...flash }
    })
}

const card = (page: Page) => page.getByTestId('users-card')

test.describe("a database's other users", () => {
    test('adding one asks for a name and what it may do, and a name that would not work says why', async ({ page }) => {
        await usersShowing(page, { rows: [] })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(card(page)).toContainText('Give a reporting tool, a teammate or an AI agent a user of its own.')
        await card(page).getByRole('button', { name: 'Add a user' }).click()
        await expect(dialog(page).getByRole('heading', { name: 'Add a user to ledger_production' })).toBeVisible()
        await expect(dialog(page).getByRole('radio', { name: 'Read only' })).toBeChecked()
        await expect(dialog(page).getByRole('button', { name: 'Add user' })).toBeDisabled()

        await dialog(page).getByLabel('Name').fill('read-only user')
        await dialog(page).getByRole('button', { name: 'Add user' }).click()
        await expect(dialog(page)).toContainText('Start with a letter, then use lower-case letters')
        await expect(dialog(page).getByLabel('Name')).toHaveValue('read-only user')

        await dialog(page).getByLabel('Name').fill('atlas_app')
        await dialog(page).getByRole('button', { name: 'Add user' }).click()
        await expect(dialog(page)).toContainText('forge-01 already has a database user called atlas_app.')
    })

    test("a new user's password shows once, inside its address", async ({ page, context, browserName }) => {
        if (browserName === 'chromium') {
            await context.grantPermissions(['clipboard-read', 'clipboard-write'])
        }

        await usersShowing(page, {}, { databaseUser: 'analytics', databaseUserPassword: 'Kq3vX9pLm2Rt7Yw4' })
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        const address = page.getByTestId('user-address')

        await expect(address).toContainText("analytics's password shows once, so copy its address now.")
        await expect(address).toContainText('analytics:Kq3vX9pLm2Rt7Yw4@127.0.0.1:')
        await expect(address).toContainText('The address works on forge-01.')
        await address.getByRole('button', { name: 'Copy it for your computer' }).click()

        if (browserName === 'chromium') {
            expect(await page.evaluate(() => navigator.clipboard.readText())).toContain(
                'analytics:Kq3vX9pLm2Rt7Yw4@127.0.0.1:15432/ledger_production'
            )
        }

        await noSidewaysScroll(page)
    })

    test('a new password and removing a user each ask first', async ({ page }) => {
        await usersShowing(page)
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await page.route('**/databases/*/users/*', (route) =>
            route.fulfill({ status: 409, headers: { 'x-inertia-location': page.url() } })
        )

        await card(page).getByRole('button', { name: 'More for analytics' }).click()
        await page.getByRole('menuitem', { name: 'Rotate password' }).click()
        await expect(dialog(page).getByRole('heading', { name: 'Rotate the password of analytics?' })).toBeVisible()
        await dialog(page).getByRole('button', { name: 'Keep it' }).click()
        await expect(dialog(page)).toHaveCount(0)

        await card(page).getByRole('button', { name: 'More for importer' }).click()
        await page.getByRole('menuitem', { name: 'Remove' }).click()
        await expect(
            dialog(page).getByRole('heading', { name: 'Remove importer from ledger_production?' })
        ).toBeVisible()
        await expect(dialog(page)).toContainText('Whatever signs in with it loses access right away. The data stays.')

        const sent = page.waitForRequest(
            (request) => /\/users\/\w+$/.test(request.url()) && request.method() === 'DELETE'
        )
        const loaded = page.waitForEvent('load')
        await dialog(page).getByRole('button', { name: 'Remove it' }).click()
        expect((await sent).url()).toContain(rows[1].id)
        await loaded
    })

    test('someone who may not change the database only reads the list', async ({ page }) => {
        await usersShowing(page, { can_change: false })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(card(page)).toContainText('Who else can sign in to ledger_production, besides your app.')
        await expect(card(page).getByTestId('user-row')).toHaveCount(2)
        await expect(card(page).getByRole('button')).toHaveCount(0)
    })

    test('a database with as many as it can have says so', async ({ page }) => {
        await usersShowing(page, { full: true })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(page.getByTestId('users-full')).toContainText('Remove one to add another.')
        await expect(card(page).getByRole('button', { name: 'Add a user' })).toHaveCount(0)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the card and its form have no serious or critical violations in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await usersShowing(page, {}, { databaseUser: 'analytics', databaseUserPassword: 'Kq3vX9pLm2Rt7Yw4' })
            await gotoDatabase(page, 'forge-01', 'ledger_production')
            await expect(card(page)).toBeVisible()
            expect(await blockingViolations(page), `the card in ${theme}`).toEqual([])

            await card(page).getByRole('button', { name: 'Add a user' }).click()
            await expect(dialog(page)).toBeVisible()
            expect(await blockingViolations(page), `the form in ${theme}`).toEqual([])
        })
    }
})
