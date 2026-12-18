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

const COLUMNS = '/e2e-test-copy-columns'
const STORE = '/e2e-test-copy-store'
const REFRESH = '/e2e-test-copy-refresh'

const source = {
    role: 'source',
    server: '01aaaaaaaaaaaaaaaaaaaaaaaa',
    newest: { here: 'Dec 18, 02:31', bucket: null },
    refusal: null,
    copies: [
        {
            id: '01cccccccccccccccccccccccc',
            name: 'ledger_production_test',
            href: '/servers/forge-01/databases/ledger_production_test',
            server: null,
            hides: 2,
            when: 'Made today 10:20',
            state: 'done'
        }
    ],
    columns_href: COLUMNS,
    store_href: STORE,
    moment: false
}

const copy = {
    role: 'copy',
    source: { name: 'ledger_production', href: '/servers/forge-01/databases/ledger_production' },
    source_name: 'ledger_production',
    hides: [
        { schema: null, table: 'users', column: 'email', as: 'email', label: 'users.email' },
        { schema: null, table: 'users', column: 'first_name', as: 'text', label: 'users.first_name' }
    ],
    when: 'Refreshed today 11:05',
    refusal: null,
    elsewhere: false,
    refresh_href: REFRESH,
    columns_href: COLUMNS
}

const listing = {
    tables: [
        { schema: null, name: 'users', columns: ['email', 'first_name', 'bio'] },
        { schema: 'crm', name: 'leads', columns: ['phone'] }
    ],
    suggested: [
        { schema: null, table: 'users', column: 'email', as: 'email' },
        { schema: null, table: 'users', column: 'first_name', as: 'text' }
    ]
}

async function showing(page: Page, testCopies: Record<string, unknown>, more: Record<string, unknown> = {}) {
    await withProps(page, /\/databases\/[\w.-]+$/, (current) => {
        current.test_copies = testCopies
        current.backups = {
            rows: [{ stamp: '20261218023100', when: 'Dec 18, 02:31', size: '2 MB', on_server: true, in_s3: false }],
            server_error: null,
            s3_error: null
        }
        current.restore_places = [{ id: '01aaaaaaaaaaaaaaaaaaaaaaaa', name: 'forge-01', reason: null }]
        Object.assign(current, more)
    })
}

async function serving(page: Page, body: unknown) {
    await page.route(`**${COLUMNS}`, (route) => route.fulfill({ json: body }))
}

const card = (page: Page) => page.getByTestId('test-copies-card')

test.describe('making a test copy', () => {
    test('the card lists the copies, and the dialog ticks the columns that look personal', async ({ page }) => {
        await showing(page, source)
        await serving(page, listing)
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(card(page)).toContainText('A copy of ledger_production to test with, its personal data hidden.')
        await expect(card(page).getByRole('link', { name: 'ledger_production_test' })).toBeVisible()
        await expect(card(page)).toContainText('Hides 2 columns · Made today 10:20')
        await card(page).getByRole('button', { name: 'Make a test copy' }).click()

        await expect(dialog(page).getByRole('heading', { name: 'Make a test copy of ledger_production' })).toBeVisible()
        await expect(dialog(page).getByRole('radio', { name: 'The newest backup' })).toBeChecked()
        await expect(dialog(page).getByLabel('users.email', { exact: true })).toBeChecked()
        await expect(dialog(page).getByLabel('How to hide users.email')).toHaveValue('email')
        await expect(dialog(page).getByLabel('How to hide users.first_name')).toHaveValue('text')
        await expect(dialog(page).getByTestId('test-copy-columns-count')).toHaveText('Hides 2 columns.')
        await noSidewaysScroll(page)

        await dialog(page).getByRole('button', { name: 'Show every column' }).click()
        await dialog(page).getByLabel('Find a column').fill('phone')
        await expect(dialog(page).getByTestId('test-copy-columns-list').getByRole('listitem')).toHaveCount(1)
        await dialog(page).getByLabel('crm.leads.phone', { exact: true }).check()
        await dialog(page).getByLabel('How to hide crm.leads.phone').selectOption('empty')
        await expect(dialog(page).getByTestId('test-copy-columns-count')).toHaveText('Hides 3 columns.')
    })

    test('making it sends the source and the columns to hide', async ({ page }) => {
        await showing(page, source)
        await serving(page, listing)
        let sent: Record<string, unknown> | null = null
        await page.route(`**${STORE}`, async (route) => {
            sent = route.request().postDataJSON() as Record<string, unknown>
            await route.abort()
        })
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await card(page).getByRole('button', { name: 'Make a test copy' }).click()
        await dialog(page).getByLabel('users.first_name', { exact: true }).uncheck()
        await dialog(page).getByRole('radio', { name: 'A backup made now' }).click()
        await dialog(page).getByRole('button', { name: 'Make the copy' }).click()

        await expect
            .poll(() => sent)
            .toEqual({
                on: '01aaaaaaaaaaaaaaaaaaaaaaaa',
                from: 'now',
                moment: null,
                hides: [{ schema: null, table: 'users', column: 'email', as: 'email' }]
            })
    })

    test('a copy on another server starts from the newest backup in the bucket, or from one made now', async ({
        page
    }) => {
        await showing(page, source, {
            restore_places: [
                { id: '01aaaaaaaaaaaaaaaaaaaaaaaa', name: 'forge-01', reason: null },
                { id: '01bbbbbbbbbbbbbbbbbbbbbbbb', name: 'forge-02', reason: null }
            ]
        })
        await serving(page, listing)
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await card(page).getByRole('button', { name: 'Make a test copy' }).click()
        const newest = dialog(page).getByRole('radio', { name: 'The newest backup' })

        await expect(newest).toBeChecked()
        await expect(dialog(page).locator('#test-copy-from-newest-note')).toHaveText('Dec 18, 02:31')
        await dialog(page).getByLabel('Make it on').selectOption('01bbbbbbbbbbbbbbbbbbbbbbbb')

        await expect(newest).toBeDisabled()
        await expect(dialog(page).locator('#test-copy-from-newest-note')).toHaveText(
            'ledger_production has no backup in your bucket yet.'
        )
        await expect(dialog(page).getByRole('radio', { name: 'A backup made now' })).toBeChecked()
    })

    test('columns that cannot be read say why, and the copy waits for them', async ({ page }) => {
        const error =
            "Coresmith couldn't read ledger_production's columns, because forge-01 didn't answer. Try again once it does, or use Restore as a new database for a plain copy."
        await showing(page, source)
        await serving(page, { error })
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await card(page).getByRole('button', { name: 'Make a test copy' }).click()

        await expect(dialog(page).getByRole('alert')).toContainText(error)
        await expect(dialog(page).getByRole('button', { name: 'Try again' })).toBeVisible()
        await expect(dialog(page).getByRole('button', { name: 'Make the copy' })).toBeDisabled()
    })

    test('a long list of columns comes in pages', async ({ page }) => {
        await showing(page, source)
        await serving(page, {
            tables: [
                { schema: null, name: 'events', columns: Array.from({ length: 60 }, (_, at) => `note_${at + 1}`) }
            ],
            suggested: []
        })
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await card(page).getByRole('button', { name: 'Make a test copy' }).click()

        await expect(dialog(page).getByTestId('test-copy-columns-empty')).toContainText(
            'Nothing in ledger_production looks personal.'
        )
        await dialog(page).getByRole('button', { name: 'Show every column' }).click()
        await expect(dialog(page).getByText('Columns 1 to 25 of 60')).toBeVisible()
        await expect(dialog(page).getByTestId('test-copy-columns-list').getByRole('listitem')).toHaveCount(25)
        await dialog(page).getByRole('button', { name: 'Next' }).click()
        await expect(dialog(page).getByText('Columns 26 to 50 of 60')).toBeVisible()
    })

    test('a plan without test copies says so instead of offering one', async ({ page }) => {
        await showing(page, { ...source, copies: [], refusal: 'Test copies are part of Pro and Business.' })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(card(page).getByTestId('test-copies-refusal')).toHaveText(
            'Test copies are part of Pro and Business.'
        )
        await expect(card(page).getByRole('button', { name: 'Make a test copy' })).toHaveCount(0)
    })
})

test.describe("a test copy's page", () => {
    test('says what it hides, and refreshes only once its name is typed', async ({ page }) => {
        await showing(page, copy, { restore: null })
        await serving(page, listing)
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        const notice = page.getByTestId('test-copy-notice')

        await expect(notice).toContainText('A test copy of ledger_production. Refreshed today 11:05.')
        await expect(notice).toContainText('It hides users.email and users.first_name.')
        await notice.getByRole('button', { name: 'Refresh from ledger_production' }).click()

        await expect(dialog(page)).toContainText('and the hidden columns are hidden again')
        const confirm = dialog(page).getByRole('button', { name: 'Refresh ledger_production' })
        await expect(confirm).toBeDisabled()
        await dialog(page).getByRole('button', { name: 'Change the hidden columns' }).click()
        await expect(dialog(page).getByLabel('users.email', { exact: true })).toBeChecked()
        await dialog(page).getByLabel('Type ledger_production to confirm').fill('ledger_production')
        await expect(confirm).toBeEnabled()
        await noSidewaysScroll(page)
    })

    test('keeps a hidden column the source no longer has until it is unticked, and sends the columns as shown', async ({
        page
    }) => {
        const phone = { schema: null, table: 'users', column: 'phone', as: 'empty', label: 'users.phone' }
        await showing(page, { ...copy, hides: [...copy.hides, phone] }, { restore: null })
        await serving(page, listing)
        let sent: Record<string, unknown> | null = null
        await page.route(`**${REFRESH}`, async (route) => {
            sent = route.request().postDataJSON() as Record<string, unknown>
            await route.abort()
        })
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await page
            .getByTestId('test-copy-notice')
            .getByRole('button', { name: 'Refresh from ledger_production' })
            .click()
        await dialog(page).getByRole('button', { name: 'Change the hidden columns' }).click()
        const gone = dialog(page).getByRole('checkbox', { name: 'users.phone Not in ledger_production now' })

        await expect(gone).toBeChecked()
        await expect(dialog(page).getByTestId('test-copy-refresh-columns-count')).toHaveText('Hides 3 columns.')
        await gone.uncheck()
        await expect(gone).not.toBeChecked()
        await expect(dialog(page).getByTestId('test-copy-refresh-columns-count')).toHaveText('Hides 2 columns.')
        await dialog(page).getByLabel('Type ledger_production to confirm').fill('ledger_production')
        await dialog(page).getByRole('button', { name: 'Refresh ledger_production' }).click()

        await expect
            .poll(() => sent)
            .toEqual({
                from: 'newest',
                name: 'ledger_production',
                stop: [],
                hides: [
                    { schema: null, table: 'users', column: 'email', as: 'email' },
                    { schema: null, table: 'users', column: 'first_name', as: 'text' }
                ]
            })
    })

    test('whose source is gone says so and offers no refresh', async ({ page }) => {
        await showing(page, { ...copy, source: null, refresh_href: null, columns_href: null }, { restore: null })
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        const notice = page.getByTestId('test-copy-notice')

        await expect(notice).toContainText("A test copy of ledger_production, which is gone, so it can't be refreshed.")
        await expect(notice.getByRole('button')).toHaveCount(0)
    })

    test('while it fills, says nobody can sign in yet', async ({ page }) => {
        await showing(page, copy, {
            restore: {
                state: 'running',
                when: 'Dec 18, 02:31',
                step: 'hiding',
                error: null,
                copy_of: 'ledger_production',
                apps: [],
                back: false,
                import: null,
                left: []
            }
        })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(page.getByTestId('test-copy-notice').getByRole('status')).toContainText(
            "Hiding personal data. Nobody can sign in to the copy until it's done."
        )
    })
})

for (const theme of ['light', 'dark'] as const) {
    test(`test copies have no serious or critical violations in ${theme}`, async ({ page }) => {
        await useTheme(page, theme)
        await showing(page, source)
        await serving(page, listing)
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await expect(card(page)).toBeVisible()
        expect(await blockingViolations(page), `the card in ${theme}`).toEqual([])

        await card(page).getByRole('button', { name: 'Make a test copy' }).click()
        await expect(dialog(page).getByLabel('users.email', { exact: true })).toBeVisible()
        expect(await blockingViolations(page), `the dialog in ${theme}`).toEqual([])
    })

    test(`a test copy's notice has no serious or critical violations in ${theme}`, async ({ page }) => {
        await useTheme(page, theme)
        await showing(page, copy, { restore: null })
        await serving(page, listing)
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await expect(page.getByTestId('test-copy-notice')).toBeVisible()
        expect(await blockingViolations(page), `the notice in ${theme}`).toEqual([])

        await page
            .getByTestId('test-copy-notice')
            .getByRole('button', { name: 'Refresh from ledger_production' })
            .click()
        await expect(dialog(page)).toBeVisible()
        expect(await blockingViolations(page), `refreshing in ${theme}`).toEqual([])
    })
}
