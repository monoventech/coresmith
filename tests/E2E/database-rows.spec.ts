// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { Page } from '@playwright/test'
import { readFile } from 'node:fs/promises'
import { blockingViolations, dialog, escape, expect, noSidewaysScroll, test, useTheme } from './support/fixtures'

const DATA = '/servers/forge-01/databases/ledger_production/data'

const people = {
    schema: null,
    name: 'people',
    view: false,
    rows: 3,
    bytes: 81920,
    size: '80 KB',
    columns: [
        ['id', 'bigint', 1],
        ['email', 'character varying(255)', null],
        ['active', 'boolean', null],
        ['settings', 'jsonb', null],
        ['photo', 'bytea', null]
    ]
}

const read = {
    rows: [
        ['1', 'ada@example.test', 'true', '{"theme":"dark"}', null],
        ['2', null, 'false', null, '0x00ff']
    ],
    cut: [],
    from: 1,
    to: 2,
    more: false,
    total: { count: 2, exact: true },
    sql: 'SELECT *\nFROM "people"\nLIMIT 50;'
}

type Answer = Record<string, unknown> | ((body: Record<string, unknown>) => Record<string, unknown>)

async function answering(page: Page, path: string, answer: Answer): Promise<Record<string, unknown>[]> {
    const asked: Record<string, unknown>[] = []

    await page.route(new RegExp(`/data/${escape(path)}(\\?.*)?$`), async (route) => {
        const body = (route.request().postDataJSON() ?? {}) as Record<string, unknown>
        asked.push(body)
        await route.fulfill({ json: typeof answer === 'function' ? answer(body) : answer })
    })

    return asked
}

async function open(page: Page, table: Record<string, unknown> = {}, rows: Answer = read) {
    await answering(page, 'tables', { tables: [{ ...people, ...table }], more: false })
    const asked = await answering(page, 'rows', rows)
    await page.goto(`${DATA}?table=people`)
    await expect(page.getByTestId('data-row').first()).toBeVisible()

    return asked
}

const openRow = (page: Page, row: number) => page.getByRole('button', { name: `Open row ${row}`, exact: true }).click()
const parsed = (body: Record<string, unknown> | undefined, name: string) => JSON.parse(String(body?.[name])) as unknown

test.describe('changing rows', () => {
    test('a row is edited in its sheet, and only what changed is saved', async ({ page }) => {
        await open(page)
        const asked = await answering(page, 'change', {
            row: ['1', 'ada@example.org', 'false', '{"theme":"dark"}', null]
        })
        await openRow(page, 1)
        await dialog(page).getByRole('button', { name: 'Edit', exact: true }).click()

        const save = dialog(page).getByRole('button', { name: 'Save', exact: true })
        await expect(dialog(page).getByRole('heading', { name: 'Edit row 1' })).toBeVisible()
        await expect(save).toBeDisabled()
        await expect(dialog(page)).toContainText("It can't be changed here.")
        await dialog(page).getByLabel('email', { exact: true }).fill('ada@example.org')
        await dialog(page).getByLabel('active', { exact: true }).selectOption('false')
        await save.click()

        await expect(dialog(page).getByTestId('row-actions')).toContainText('Saved.')
        await expect(page.getByTestId('row-values')).toContainText('ada@example.org')
        expect(asked).toHaveLength(1)
        expect(asked[0]).toMatchObject({ schema: null, table: 'people', key: '["1"]' })
        expect(parsed(asked[0], 'set')).toEqual({ email: 'ada@example.org', active: 'false' })
        expect(parsed(asked[0], 'before')).toEqual({ email: 'ada@example.test', active: 'true' })

        await page.keyboard.press('Escape')
        await expect(page.getByTestId('data-row').first()).toContainText('ada@example.org')
    })

    test('NULL and an empty text are two different things', async ({ page }) => {
        await open(page)
        const asked = await answering(page, 'change', { row: ['2', '', 'false', null, '0x00ff'] })
        await openRow(page, 2)
        await dialog(page).getByRole('button', { name: 'Edit', exact: true }).click()

        const email = dialog(page).getByLabel('email', { exact: true })
        const none = dialog(page).getByRole('button', { name: 'email is NULL' })
        await expect(none).toHaveAttribute('aria-pressed', 'true')
        await expect(email).toHaveAttribute('placeholder', 'NULL')
        await none.click()
        await expect(none).toHaveAttribute('aria-pressed', 'false')
        await expect(email).toHaveAttribute('placeholder', 'Empty text')
        await dialog(page).getByRole('button', { name: 'Save', exact: true }).click()

        await expect(page.getByTestId('row-values')).toContainText('Empty text')
        expect(parsed(asked[0], 'set')).toEqual({ email: '' })
        expect(parsed(asked[0], 'before')).toEqual({ email: null })
    })

    test('a refusal keeps what was typed, and a stray click or Escape does not lose it', async ({ page }) => {
        await open(page)
        let refuse = true
        await answering(page, 'change', () =>
            refuse
                ? {
                      trouble: {
                          kind: 'refused',
                          text: 'PostgreSQL refused it.',
                          words: 'duplicate key value violates unique constraint "people_email_key"'
                      }
                  }
                : { row: ['1', 'grace@example.test', 'true', '{"theme":"dark"}', null] }
        )
        await openRow(page, 1)
        await dialog(page).getByRole('button', { name: 'Edit', exact: true }).click()
        const email = dialog(page).getByLabel('email', { exact: true })
        await email.fill('grace@example.test')
        await page.keyboard.press('Escape')
        await page.mouse.click(5, 300)
        await expect(email).toHaveValue('grace@example.test')

        await dialog(page).getByRole('button', { name: 'Save', exact: true }).click()
        await expect(dialog(page).getByTestId('data-trouble-words')).toContainText('people_email_key')
        await expect(dialog(page).getByTestId('data-trouble-words')).toBeInViewport({ ratio: 1 })
        await expect(dialog(page).getByRole('button', { name: 'Read the rows again' })).toHaveCount(0)
        await expect(email).toHaveValue('grace@example.test')

        refuse = false
        await dialog(page).getByRole('button', { name: 'Save', exact: true }).click()
        await expect(dialog(page).getByTestId('row-actions')).toContainText('Saved.')
    })

    test('Windows line endings survive an edit, and mixed ones are left alone', async ({ page }) => {
        await open(page, {}, { ...read, rows: [['1', 'one\r\ntwo', 'true', 'a\r\nb\nc', null], read.rows[1]] })
        const asked = await answering(page, 'change', { row: ['1', 'one\r\nthree', 'false', null, null] })
        await openRow(page, 1)
        await dialog(page).getByRole('button', { name: 'Edit', exact: true }).click()

        const email = dialog(page).getByLabel('email', { exact: true })
        await expect(email).toHaveValue('one\ntwo')
        await expect(dialog(page).getByLabel('settings', { exact: true })).toHaveCount(0)
        await email.fill('one\ntwo!')
        await email.fill('one\ntwo')
        await expect(dialog(page).getByRole('button', { name: 'Save', exact: true })).toBeDisabled()
        await email.fill('one\nthree')
        await dialog(page).getByRole('button', { name: 'Save', exact: true }).click()

        await expect(dialog(page).getByTestId('row-actions')).toContainText('Saved.')
        expect(parsed(asked[0], 'set')).toEqual({ email: 'one\r\nthree' })
        expect(parsed(asked[0], 'before')).toEqual({ email: 'one\r\ntwo' })
    })

    test('a row that changed meanwhile offers to read the rows again', async ({ page }) => {
        const rows = await open(page)
        await answering(page, 'change', {
            trouble: {
                kind: 'moved',
                text: "This row isn't as it was when you opened it, so nothing changed.",
                words: null
            }
        })
        await openRow(page, 1)
        await dialog(page).getByRole('button', { name: 'Edit', exact: true }).click()
        await dialog(page).getByLabel('email', { exact: true }).fill('late@example.test')
        await dialog(page).getByRole('button', { name: 'Save', exact: true }).click()

        await expect(dialog(page).getByTestId('data-trouble')).toContainText('so nothing changed')
        await dialog(page).getByRole('button', { name: 'Read the rows again' }).click()
        await expect(dialog(page)).toHaveCount(0)
        await expect.poll(() => rows.length).toBe(2)
    })

    test('deleting a row asks in the sheet, then reads the rows again', async ({ page }) => {
        let gone = false
        const rows = await open(page, {}, () =>
            gone ? { ...read, rows: [read.rows[1]], to: 1, total: { count: 1, exact: true } } : read
        )
        const asked = await answering(page, 'remove', () => ((gone = true), { removed: true }))
        await openRow(page, 1)
        await dialog(page).getByRole('button', { name: 'Delete', exact: true }).click()
        await expect(dialog(page).getByTestId('row-actions')).toContainText('Delete this row for good?')
        await dialog(page).getByRole('button', { name: 'Keep it' }).click()
        await dialog(page).getByRole('button', { name: 'Delete', exact: true }).click()
        await dialog(page).getByRole('button', { name: 'Delete it' }).click()

        await expect(dialog(page)).toHaveCount(0)
        await expect(page.getByTestId('data-row')).toHaveCount(1)
        await expect(page.getByTestId('rows-range')).toContainText('Deleted.')
        expect(asked).toEqual([{ schema: null, table: 'people', key: '["1"]' }])
        expect(rows).toHaveLength(2)
    })

    test('a new row sends only the columns that were filled in', async ({ page }) => {
        await open(page)
        const asked = await answering(page, 'change', { added: true })
        await page.getByRole('button', { name: 'Add a row' }).click()
        await expect(dialog(page).getByRole('heading', { name: 'Add a row to people' })).toBeVisible()
        await expect(dialog(page).getByLabel('id', { exact: true })).toHaveAttribute('placeholder', 'Default')

        await dialog(page).getByLabel('email', { exact: true }).fill('new@example.test')
        await dialog(page).getByRole('button', { name: 'settings is NULL' }).click()
        await dialog(page).getByRole('button', { name: 'Add the row' }).click()

        await expect(dialog(page)).toHaveCount(0)
        await expect(page.getByTestId('rows-range')).toContainText('Added.')
        expect(asked[0]).not.toHaveProperty('key')
        expect(parsed(asked[0], 'set')).toEqual({ email: 'new@example.test', settings: null })
    })

    test('a typed row outlives Escape, and a second try is known as the same row', async ({ page }) => {
        await open(page)
        let refuse = true
        const asked = await answering(page, 'change', () =>
            refuse ? { trouble: { kind: 'refused', text: 'PostgreSQL refused it.', words: null } } : { added: true }
        )
        const add = page.getByRole('button', { name: 'Add a row' })
        const email = dialog(page).getByLabel('email', { exact: true })
        const send = dialog(page).getByRole('button', { name: 'Add the row' })

        await add.click()
        await expect(email).toBeVisible()
        await page.keyboard.press('Escape')
        await expect(dialog(page)).toHaveCount(0)

        await add.click()
        await email.fill('new@example.test')
        await page.keyboard.press('Escape')
        await page.mouse.click(5, 300)
        await expect(email).toHaveValue('new@example.test')
        await send.click()
        await expect(dialog(page).getByTestId('data-trouble')).toBeVisible()
        refuse = false
        await send.click()
        await expect(dialog(page)).toHaveCount(0)

        await add.click()
        await email.fill('new@example.test')
        await send.click()
        await expect(dialog(page)).toHaveCount(0)

        const [first, second, third] = asked.map((body) => String(body.once))
        expect(first).toMatch(/^[\w-]{8,64}$/)
        expect(second).toBe(first)
        expect(third).not.toBe(first)
    })

    test('a row whose key was cut short says why there is no Edit', async ({ page }) => {
        await open(page, {}, { ...read, cut: [[0, 0]] })
        await openRow(page, 1)
        await expect(dialog(page).getByTestId('row-actions')).toHaveText(
            "This row's key is too long to find it by, so it can't be changed here. Use the SQL tab instead."
        )
        await expect(page.getByTestId('row-values')).toContainText("This row's key is too long to ask for the rest by.")
    })

    test('a table without a primary key says why there is no Edit, and a view offers neither', async ({ page }) => {
        await open(page, { columns: people.columns.map(([name, type]) => [name, type, null]) })
        await openRow(page, 1)
        await expect(dialog(page).getByTestId('row-actions')).toHaveText(
            "This table has no primary key, so rows can't be changed here. Use the SQL tab instead."
        )
        await page.keyboard.press('Escape')

        await open(page, { view: true })
        await expect(page.getByRole('button', { name: 'Add a row' })).toHaveCount(0)
        await openRow(page, 1)
        await expect(dialog(page).getByTestId('row-actions')).toHaveCount(0)
    })
})

test.describe('taking rows out', () => {
    test('a table downloads with its filter and order', async ({ page }) => {
        await open(page)
        const asked: Record<string, unknown>[] = []
        await page.route('**/data/export', async (route) => {
            asked.push(route.request().postDataJSON() as Record<string, unknown>)
            await route.fulfill({ contentType: 'text/csv; charset=utf-8', body: 'id,email\n1,ada@example.test\n' })
        })
        await page.getByRole('button', { name: 'Filter' }).click()
        await page.getByTestId('rows-filter').getByLabel('Column').selectOption('email')
        await page.getByTestId('rows-filter').getByLabel('Value').fill('ada@example.test')
        await page.getByTestId('rows-filter').getByRole('button', { name: 'Apply' }).click()

        const saved = page.waitForEvent('download')
        await page.getByRole('button', { name: 'Download CSV' }).click()
        const file = await saved
        expect(file.suggestedFilename()).toBe('people.csv')
        expect(await readFile(await file.path(), 'utf8')).toBe('id,email\n1,ada@example.test\n')
        await expect(page.getByTestId('rows-range')).toContainText('Downloaded.')
        expect(asked).toEqual([
            {
                schema: null,
                table: 'people',
                sort: null,
                descending: false,
                column: 'email',
                test: 'is',
                value: 'ada@example.test'
            }
        ])
    })

    test('a table Coresmith only guesses the size of says where the file may end', async ({ page }) => {
        await open(page, {}, { ...read, total: { count: 90_000, exact: false } })
        await page.route('**/data/export', (route) =>
            route.fulfill({ contentType: 'text/csv; charset=utf-8', body: 'id\n1\n' })
        )
        const saved = page.waitForEvent('download')
        await page.getByRole('button', { name: 'Download CSV' }).click()
        await saved
        await expect(page.getByTestId('rows-range')).toContainText('Downloaded, up to the first 100,000 rows.')
    })

    test('one that is too much says what to do instead', async ({ page }) => {
        await open(page)
        await answering(page, 'export', {
            trouble: {
                kind: 'too much',
                text: "That's more than Coresmith can hand over at once. Filter the rows first, or download a backup from the database's page.",
                words: null
            }
        })
        await page.getByRole('button', { name: 'Download CSV' }).click()
        await expect(page.getByTestId('data-trouble')).toContainText('Filter the rows first')
        await expect(page.getByTestId('data-row')).toHaveCount(2)
    })

    test('a result in the SQL tab downloads what it shows, with NULL and empty text apart', async ({ page }) => {
        await answering(page, 'tables', { tables: [people], more: false })
        await answering(page, 'sql', {
            results: [
                {
                    columns: ['name', 'note'],
                    rows: [
                        ['Ada "the" Countess', null],
                        ['two\nlines', '']
                    ],
                    more: false,
                    done: '2 rows',
                    took: '3 ms'
                }
            ],
            notices: null,
            cut: false,
            open: false,
            trouble: null
        })
        await page.goto(`${DATA}?tab=sql`)
        await page.getByTestId('sql-editor').getByRole('textbox', { name: 'SQL' }).fill('SELECT 1')
        await page.getByRole('button', { name: 'Run', exact: true }).click()

        const saved = page.waitForEvent('download')
        await page.getByTestId('sql-result').getByRole('button', { name: 'Download CSV' }).click()
        const file = await saved
        expect(file.suggestedFilename()).toBe('ledger_production.csv')
        expect(await readFile(await file.path(), 'utf8')).toBe('name,note\n"Ada ""the"" Countess",\n"two\nlines",""\n')
    })
})

for (const theme of ['light', 'dark'] as const) {
    test(`editing and adding a row have no serious or critical violations in ${theme}`, async ({ page }) => {
        await useTheme(page, theme)
        await open(page)
        await noSidewaysScroll(page)
        const settled = () =>
            dialog(page).evaluate((element) =>
                Promise.all(element.getAnimations({ subtree: true }).map((each) => each.finished))
            )
        await openRow(page, 1)
        await dialog(page).getByRole('button', { name: 'Edit', exact: true }).click()
        await settled()
        expect(await blockingViolations(page), `editing in ${theme}`).toEqual([])

        await answering(page, 'change', {
            trouble: { kind: 'refused', text: 'PostgreSQL refused it.', words: 'a long line of words\n'.repeat(40) }
        })
        await dialog(page).getByLabel('email', { exact: true }).fill('late@example.test')
        await dialog(page).getByRole('button', { name: 'Save', exact: true }).click()
        await expect(dialog(page).getByTestId('data-trouble')).toBeVisible()
        await expect(dialog(page).getByRole('button', { name: 'Save', exact: true })).toBeInViewport({ ratio: 1 })
        expect(await blockingViolations(page), `a long refusal in ${theme}`).toEqual([])
        await dialog(page).getByRole('button', { name: 'Cancel' }).click()
        await page.keyboard.press('Escape')

        await page.getByRole('button', { name: 'Add a row' }).click()
        await settled()
        expect(await blockingViolations(page), `adding in ${theme}`).toEqual([])
    })
}
