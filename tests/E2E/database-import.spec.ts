// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { Page } from '@playwright/test'
import {
    asMember,
    blockingViolations,
    dialog,
    expect,
    gotoDatabase,
    noSidewaysScroll,
    test,
    useTheme,
    withProps
} from './support/fixtures'

const read = {
    state: 'read',
    size: '412 MB',
    version: 'PostgreSQL 18.7',
    running: '12 days',
    connections: 14,
    max_connections: 100,
    crowded: false,
    tables: [{ name: 'entries', rows: 1204332, size: '310 MB', share: 100 }]
}

const kept = { size: '4 MB', on_server: true, in_s3: false }

async function importShowing(page: Page, props: Record<string, unknown> = {}, empty: boolean | null = false) {
    await page.route(/\/databases\/[\w.-]+\/tables$/, (route) => route.fulfill({ json: { empty } }))
    await withProps(page, /\/databases\/[\w.-]+$/, (current) => {
        current.backups = { rows: [], server_error: null, s3_error: null }
        current.restore = null
        current.health = read
        current.import_address = '203.0.113.7'
        current.apps = [
            { id: 'app-ledger', name: 'ledger', uses: true, running: true },
            { id: 'app-relay', name: 'relay', uses: false, running: true }
        ]
        Object.assign(current, props)
    })
}

test.describe('importing data into a database', () => {
    test('it says what it replaces, what to let in, and which apps stop', async ({ page }) => {
        await importShowing(page)
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await page.getByTestId('import-card').getByRole('button', { name: 'Import data' }).click()

        await expect(dialog(page).getByRole('heading', { name: 'Import data into ledger_production' })).toBeVisible()
        await expect(dialog(page)).toContainText(
            "It replaces everything in ledger_production. Coresmith backs up what's there first, so you can go back."
        )
        await expect(dialog(page)).toContainText('forge-01 does the copying, so let 203.0.113.7 in at the other host.')
        await expect(dialog(page).getByRole('checkbox', { name: 'ledger' })).toBeChecked()
        await expect(dialog(page).getByRole('checkbox', { name: 'relay' })).not.toBeChecked()
        await expect(dialog(page).getByRole('button', { name: 'Continue' })).toBeDisabled()
        await noSidewaysScroll(page)
    })

    test('an address for the other engine is refused, and what was typed stays', async ({ page }) => {
        await importShowing(page)
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await page.getByTestId('import-card').getByRole('button', { name: 'Import data' }).click()
        await dialog(page).getByRole('checkbox', { name: 'ledger' }).uncheck()
        await dialog(page).getByLabel('Where the data is').fill('mysql://ledger:secret@db.example.com/ledger')
        await dialog(page).getByRole('button', { name: 'Continue' }).click()

        await expect(
            dialog(page).getByRole('heading', { name: 'Type ledger_production to replace its data.' })
        ).toBeVisible()
        const replace = dialog(page).getByRole('button', { name: 'Replace its data' })
        await expect(replace).toBeDisabled()
        await dialog(page).getByLabel('Type ledger_production to replace its data').fill('ledger_production')
        await replace.click()

        await expect(dialog(page)).toContainText(
            'Start the address with postgres://, or the link to a dump with https://.'
        )
        await expect(dialog(page).getByLabel('Where the data is')).toHaveValue(
            'mysql://ledger:secret@db.example.com/ledger'
        )
    })

    test('a database without tables asks for no confirmation', async ({ page }) => {
        await importShowing(page, { health: { ...read, tables: [] } }, true)
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await page.getByTestId('import-card').getByRole('button', { name: 'Import data' }).click()
        await expect(dialog(page)).toContainText('ledger_production has no tables yet, so nothing is replaced.')
        await dialog(page).getByLabel('Where the data is').fill('not an address')

        const asked = page.waitForRequest((request) => request.method() === 'POST' && /\/import$/.test(request.url()))
        await dialog(page).getByRole('button', { name: 'Import data' }).click()

        expect((await asked).postDataJSON()).toEqual({
            data_from: 'not an address',
            name: 'ledger_production',
            stop: ['app-ledger']
        })
    })

    for (const [what, empty] of [
        ['one that got tables since the page was read', false],
        ['one that cannot be asked', null]
    ] as const) {
        test(`${what} is never called empty, and still wants its name`, async ({ page }) => {
            await importShowing(page, { health: { ...read, tables: [] } }, empty)
            await gotoDatabase(page, 'forge-01', 'ledger_production')
            await page.getByTestId('import-card').getByRole('button', { name: 'Import data' }).click()
            await dialog(page).getByLabel('Where the data is').fill('postgres://ledger:secret@db.example.com/ledger')
            await expect(dialog(page)).toContainText('It replaces everything in ledger_production.')
            await dialog(page).getByRole('button', { name: 'Continue' }).click()
            await expect(
                dialog(page).getByRole('heading', { name: 'Type ledger_production to replace its data.' })
            ).toBeVisible()
        })
    }

    test('the page says where the data is coming from, and what could not come along', async ({ page }) => {
        const importing = { when: 'Dec 16, 08:00', step: 'bringing', error: null, copy_of: null, left: [] }

        await importShowing(page, { restore: { ...importing, state: 'running', import: 'db.example.com' } })
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await expect(page.getByTestId('restore-status')).toContainText('Importing data from db.example.com…')
        await expect(page.getByTestId('restore-status')).toContainText(
            "Copying the data over. ledger_production stays as it is until that's done."
        )
        await expect(page.getByTestId('import-card').getByRole('button', { name: 'Import data' })).toBeDisabled()
        await page.unrouteAll({ behavior: 'ignoreErrors' })

        await importShowing(page, {
            restore: { ...importing, state: 'done', step: null, import: 'db.example.com', left: ['aws_commons'] },
            backups: {
                rows: [
                    { ...kept, stamp: '20261216090100', when: 'Dec 16, 09:01', note: 'before the import' },
                    { ...kept, stamp: '20261216090000', when: 'Dec 16, 09:00', note: 'data from db.example.com' }
                ],
                server_error: null,
                s3_error: null
            }
        })
        await page.reload()
        await expect(page.getByTestId('backup-row')).toContainText([
            'Dec 16, 09:01 · 4 MB · on forge-01 · before the import',
            'Dec 16, 09:00 · 4 MB · on forge-01 · data from db.example.com'
        ])
        await expect(page.getByTestId('restore-status')).toContainText(
            'ledger_production now holds the data from db.example.com.'
        )
        await expect(page.getByTestId('import-left')).toHaveText(
            "forge-01 doesn't have aws_commons, which the other database used. Coresmith left it out."
        )
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`both steps have no serious or critical violations in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await importShowing(page)
            await gotoDatabase(page, 'forge-01', 'ledger_production')
            await page.getByTestId('import-card').getByRole('button', { name: 'Import data' }).click()
            await expect(dialog(page).getByRole('heading', { name: /^Import data into/ })).toBeVisible()
            expect(await blockingViolations(page), `the first step in ${theme}`).toEqual([])

            await dialog(page).getByLabel('Where the data is').fill('postgres://a:b@db.example.com/ledger')
            await dialog(page).getByRole('button', { name: 'Continue' }).click()
            await expect(dialog(page).getByRole('heading', { name: /^Type ledger_production/ })).toBeVisible()
            expect(await blockingViolations(page), `the second step in ${theme}`).toEqual([])
        })
    }
})

asMember('someone who may not restore a database is not offered an import', async ({ page }) => {
    await gotoDatabase(page, 'forge-01', 'atlas_production')

    await expect(page.getByRole('heading', { level: 1, name: 'atlas_production' })).toBeVisible()
    await expect(page.getByTestId('import-card')).toHaveCount(0)
})
