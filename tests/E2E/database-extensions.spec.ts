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

const offered = [
    {
        name: 'vector',
        label: 'pgvector',
        about: 'Keeps embeddings and finds the closest ones, for AI features and search by meaning.'
    },
    { name: 'postgis', label: 'PostGIS', about: 'Places on a map, with distances and areas.' },
    {
        name: 'citext',
        label: 'citext',
        about: 'Text that treats upper and lower case as the same, such as email addresses.'
    }
]

const on = [
    { name: 'pg_trgm', label: 'pg_trgm', about: null, version: '1.6', can_turn_off: true },
    { name: 'timescaledb', label: 'timescaledb', about: null, version: '2.17.0', can_turn_off: false }
]

async function extensionsShowing(page: Page, props: Record<string, unknown> = {}) {
    await withProps(page, /\/databases\/[\w.-]+$/, (current) => {
        current.extensions = { on, offered, change: null, can_change: true, ...props }
    })
}

const card = (page: Page) => page.getByTestId('extensions-card')

test.describe('PostgreSQL extensions', () => {
    test('turning on pgvector takes two clicks', async ({ page }) => {
        await extensionsShowing(page, { on: [] })
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await expect(card(page)).toContainText('pgvector is here, for apps that keep embeddings.')
        await card(page).getByRole('button', { name: 'Turn on an extension' }).click()

        await expect(
            dialog(page).getByRole('heading', { name: 'Turn on an extension for ledger_production' })
        ).toBeVisible()
        await noSidewaysScroll(page)
        await page.route('**/databases/*/extensions', (route) =>
            route.fulfill({ status: 409, headers: { 'x-inertia-location': page.url() } })
        )
        const sent = page.waitForRequest(
            (request) => request.url().endsWith('/extensions') && request.method() === 'POST'
        )
        await dialog(page).getByRole('button', { name: 'Turn on pgvector' }).click()
        expect((await sent).postDataJSON()).toEqual({ name: 'vector' })
    })

    test('a change that is under way, and one that failed, each say so', async ({ page }) => {
        await extensionsShowing(page, { change: { state: 'running', label: 'pgvector', on: true, error: null } })
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await expect(card(page).getByRole('status')).toContainText(
            'Turning on pgvector. If the server needs its package, that comes first.'
        )
        await expect(card(page).getByRole('button', { name: 'Turn on an extension' })).toBeDisabled()
        await page.unrouteAll({ behavior: 'ignoreErrors' })

        const error =
            'pgvector is in use, so it stays on. PostgreSQL says: column embedding of table notes depends on it'
        await extensionsShowing(page, { change: { state: 'failed', label: 'pgvector', on: false, error } })
        await page.reload()
        await expect(card(page).getByRole('alert')).toHaveText(error)
        await expect(card(page).getByRole('button', { name: 'Turn on an extension' })).toBeEnabled()
    })

    test('turning one off asks first, and only ones Coresmith offers can be turned off', async ({ page }) => {
        await extensionsShowing(page)
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await expect(card(page).getByRole('button', { name: 'Turn off timescaledb' })).toHaveCount(0)
        await card(page).getByRole('button', { name: 'Turn off pg_trgm' }).click()

        await expect(
            dialog(page).getByRole('heading', { name: 'Turn off pg_trgm in ledger_production?' })
        ).toBeVisible()
        await expect(dialog(page)).toContainText(
            'If a column or an index still uses it, PostgreSQL refuses and it stays on.'
        )
        await dialog(page).getByRole('button', { name: 'Keep it on' }).click()
        await expect(dialog(page)).toHaveCount(0)
    })

    test('someone who may not change the database only reads the list', async ({ page }) => {
        await extensionsShowing(page, { can_change: false })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(card(page).getByTestId('extension-row')).toHaveCount(2)
        await expect(card(page).getByRole('button')).toHaveCount(0)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the card and its list have no serious or critical violations in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await extensionsShowing(page)
            await gotoDatabase(page, 'forge-01', 'ledger_production')
            await expect(card(page)).toBeVisible()
            expect(await blockingViolations(page), `the card in ${theme}`).toEqual([])

            await card(page).getByRole('button', { name: 'Turn on an extension' }).click()
            await expect(dialog(page)).toBeVisible()
            expect(await blockingViolations(page), `the list in ${theme}`).toEqual([])
        })
    }
})
