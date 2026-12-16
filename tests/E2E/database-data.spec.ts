// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { Page, Request } from '@playwright/test'
import {
    asMember,
    blockingViolations,
    captureClipboard,
    clipboardText,
    dialog,
    escape,
    expect,
    gotoDatabase,
    isMobile,
    noSidewaysScroll,
    tabs,
    test,
    useTheme
} from './support/fixtures'

const DATA = '/servers/forge-01/databases/ledger_production/data'

const listed = (name: string, props: Record<string, unknown> = {}) => ({
    schema: null,
    name,
    view: false,
    rows: 120,
    bytes: 81920,
    size: '80 KB',
    columns: [
        ['id', 'bigint', 1],
        ['email', 'character varying(255)', null],
        ['settings', 'jsonb', null],
        ['joined_at', 'timestamp with time zone', null]
    ],
    ...props
})

const people = {
    rows: [
        ['1', 'ada@example.test', '{"theme":"dark","locale":"en"}', '2026-12-16 10:30:48+00'],
        ['2', 'grace@example.test', null, '2026-12-16 09:30:48+00'],
        ['3', '', 'x'.repeat(1000), null]
    ],
    cut: [[2, 2]],
    from: 1,
    to: 3,
    more: true,
    total: { count: 120, exact: true },
    sql: 'SELECT *\nFROM "people"\nORDER BY "id" ASC\nLIMIT 50;'
}

const result = (props: Record<string, unknown> = {}) => ({
    columns: ['count'],
    rows: [['120']],
    more: false,
    done: '1 row',
    took: '3 ms',
    ...props
})

const ran = (props: Record<string, unknown> = {}) => ({
    results: [result()],
    notices: null,
    cut: false,
    open: false,
    trouble: null,
    ...props
})

type Answer = Record<string, unknown> | ((body: Record<string, unknown>) => Record<string, unknown>)

async function answering(page: Page, path: string, answer: Answer): Promise<Record<string, unknown>[]> {
    const asked: Record<string, unknown>[] = []

    await page.route(new RegExp(`/data/${escape(path)}(\\?.*)?$`), async (route) => {
        const body = ((route.request().postDataJSON() as Record<string, unknown> | null) ?? {
            url: route.request().url()
        }) as Record<string, unknown>

        asked.push(body)
        await route.fulfill({ json: typeof answer === 'function' ? answer(body) : answer })
    })

    return asked
}

async function withTables(
    page: Page,
    tables = [listed('accounts'), listed('people'), listed('recent_people', { view: true, rows: null, size: null })]
) {
    return answering(page, 'tables', { tables, more: false })
}

const query = (page: Page) => Object.fromEntries(new URL(page.url()).searchParams)
const list = (page: Page) => page.getByTestId('tables-list')
const rows = (page: Page) => page.getByTestId('table-rows')
const editor = (page: Page) => page.getByTestId('sql-editor').getByRole('textbox', { name: 'SQL' })
const run = (page: Page) => page.getByRole('button', { name: 'Run', exact: true })
const answer = (page: Page) => page.getByTestId('sql-answer')

async function rewrite(page: Page, sql: string) {
    await expect(async () => {
        await editor(page).fill(sql)
        await expect(editor(page)).toHaveText(sql, { timeout: 500 })
    }).toPass()
}

test.describe('looking at a database', () => {
    test("the database's page leads to its tables, and a table to its rows", async ({ page }, testInfo) => {
        await withTables(page)
        const asked = await answering(page, 'rows', people)
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await page.getByRole('link', { name: 'Browse data' }).click()

        await expect(page.getByRole('heading', { level: 1, name: 'Data' })).toBeVisible()
        await expect(list(page).getByRole('heading', { name: '3 tables' })).toBeVisible()
        await expect(list(page).getByRole('link', { name: /^recent_people/ })).toContainText('view')
        await list(page)
            .getByRole('link', { name: /^people/ })
            .click()

        await expect(page).toHaveURL(/\/data\?table=people$/)
        await expect(page.getByTestId('rows-range')).toHaveText('1–3 of 120 · 80 KB')
        await expect(page.getByTestId('data-row')).toHaveCount(3)
        await expect(page.getByTestId('data-row').nth(1)).toContainText('NULL')
        await expect(rows(page).getByRole('columnheader', { name: /^Primary key\s*id/ })).toContainText('bigint')
        expect(asked).toEqual([{ schema: null, table: 'people', page: 1, sort: null, descending: false }])
        await noSidewaysScroll(page)

        if (isMobile(testInfo)) {
            await expect(list(page)).toBeHidden()
            await rows(page).getByRole('link', { name: 'Tables' }).click()
            await expect(list(page)).toBeVisible()
        }
    })

    test('sorting, paging and going back each ask for just those rows', async ({ page }) => {
        await withTables(page)
        const asked = await answering(page, 'rows', (body) => ({
            ...people,
            from: body.page === 2 ? 51 : 1,
            to: body.page === 2 ? 53 : 3
        }))
        await page.goto(`${DATA}?table=people`)
        await expect(page.getByTestId('data-row')).toHaveCount(3)

        await rows(page)
            .getByRole('link', { name: /^email/ })
            .click()
        await expect(rows(page).getByRole('columnheader', { name: /^email/ })).toHaveAttribute('aria-sort', 'ascending')
        await rows(page)
            .getByRole('link', { name: /^email/ })
            .click()
        await expect(rows(page).getByRole('columnheader', { name: /^email/ })).toHaveAttribute(
            'aria-sort',
            'descending'
        )
        await expect.poll(() => query(page)).toEqual({ table: 'people', sort: 'email', dir: 'desc' })

        await rows(page).getByRole('link', { name: 'Next' }).click()
        await expect(page.getByTestId('rows-range')).toContainText('51–53 of 120')
        await expect.poll(() => query(page)).toEqual({ table: 'people', sort: 'email', dir: 'desc', page: '2' })
        await expect
            .poll(() => asked.at(-1))
            .toEqual({ schema: null, table: 'people', page: 2, sort: 'email', descending: true })

        await page.goBack()
        await expect(page.getByTestId('rows-range')).toContainText('1–3 of 120')
        await expect.poll(() => asked.at(-1)?.page).toBe(1)
    })

    test('a filter narrows the rows, pages on its own and clears', async ({ page }) => {
        await withTables(page)
        const asked = await answering(page, 'rows', (body) =>
            body.column ? { ...people, total: { count: 71, exact: true } } : people
        )
        await page.goto(`${DATA}?table=people`)
        await page.getByRole('button', { name: 'Filter' }).click()

        const form = page.getByTestId('rows-filter')
        await expect(form.getByRole('button', { name: 'Apply' })).toBeDisabled()
        await form.getByLabel('Column').selectOption('email')
        await form.getByLabel('Test').selectOption({ label: 'contains' })
        await form.getByLabel('Value').fill('@example')
        await form.getByLabel('Value').press('Enter')
        await expect(page.getByTestId('rows-range')).toContainText('of 71')
        expect(asked.at(-1)).toMatchObject({ column: 'email', test: 'has', value: '@example', page: 1 })

        await rows(page).getByRole('button', { name: 'Next' }).click()
        await expect.poll(() => asked.at(-1)?.page).toBe(2)
        await rows(page)
            .getByRole('link', { name: /^email/ })
            .click()
        await expect.poll(() => asked.at(-1)).toMatchObject({ sort: 'email', page: 1, value: '@example' })

        await form.getByLabel('Test').selectOption({ label: 'is NULL' })
        await expect(form.getByLabel('Value')).toHaveCount(0)
        await form.getByRole('button', { name: 'Clear' }).click()
        await expect(page.getByTestId('rows-range')).toContainText('of 120')
        expect(asked.at(-1)).not.toHaveProperty('column')
    })

    test('a row opens in full, reads what was cut by its key, and steps to the next', async ({ page }) => {
        await captureClipboard(page)
        await withTables(page)
        await answering(page, 'rows', people)
        const asked = await answering(page, 'row', { row: ['3', '', 'x'.repeat(4000), null] })
        await page.goto(`${DATA}?table=people`)

        await page.getByRole('button', { name: 'Open row 1', exact: true }).click()
        await expect(dialog(page).getByRole('heading', { name: 'Row 1' })).toBeVisible()
        await expect(page.getByTestId('row-values').locator('pre').nth(2)).toHaveText(
            '{\n  "theme": "dark",\n  "locale": "en"\n}'
        )
        await dialog(page).getByRole('button', { name: 'Copy email' }).click()
        expect(await clipboardText(page)).toBe('ada@example.test')
        await expect(dialog(page).getByRole('button', { name: 'Previous row' })).toBeDisabled()

        await dialog(page).getByRole('button', { name: 'Next row' }).click()
        await dialog(page).getByRole('button', { name: 'Next row' }).click()
        await expect(page.getByTestId('row-values')).toContainText('Empty text')
        await expect(page.getByTestId('row-values').locator('pre').nth(1)).toHaveText('x'.repeat(4000))
        expect(asked).toEqual([{ schema: null, table: 'people', key: '["3"]' }])

        await page.keyboard.press('Escape')
        await expect(dialog(page)).toHaveCount(0)
    })

    test('a long list is searched and paged, and can be read again', async ({ page }) => {
        const asked = await withTables(page, [
            ...Array.from({ length: 64 }, (_, index) => listed(`table_${String(index).padStart(2, '0')}`)),
            listed('invoices', { schema: 'billing' })
        ])
        await page.goto(DATA)

        await expect(list(page).getByRole('link')).toHaveCount(30)
        await expect(list(page).getByRole('link', { name: /^table_00/ })).toHaveAccessibleName(
            'table_00 about 120 rows'
        )
        await list(page).getByRole('button', { name: 'Next' }).click()
        await list(page).getByRole('button', { name: 'Next' }).click()
        await expect(list(page).getByRole('link')).toHaveCount(5)
        await list(page).getByLabel('Find a table').fill('billing.')
        await expect(list(page).getByRole('link')).toHaveAccessibleName('billing.invoices about 120 rows')
        await list(page).getByLabel('Find a table').fill('nope')
        await expect(list(page)).toContainText('No table has "nope" in its name.')

        await list(page).getByRole('button', { name: 'Read the tables again' }).click()
        await expect.poll(() => asked.map((each) => String(each.url).endsWith('?fresh=1'))).toEqual([false, true])
    })

    test("a table the database won't read says why, and can be tried again", async ({ page }) => {
        await withTables(page)
        let late = true
        await answering(page, 'rows', () =>
            late
                ? {
                      trouble: {
                          kind: 'late',
                          text: 'It took longer than 15 seconds, so Coresmith stopped it.',
                          words: null
                      }
                  }
                : people
        )
        await page.goto(`${DATA}?table=people&sort=email`)

        await expect(page.getByTestId('data-trouble')).toContainText('It took longer than 15 seconds')
        await expect(page.getByTestId('data-trouble')).toContainText('a column without an index')
        late = false
        await page.getByRole('button', { name: 'Try again' }).click()
        await expect(page.getByTestId('data-row')).toHaveCount(3)
    })

    test('a server that is away says so on every tab, and a table that is gone is named', async ({ page }) => {
        const away = {
            trouble: {
                kind: 'unreachable',
                text: "Coresmith couldn't reach forge-01. Check it's online, then try again.",
                words: null
            }
        }
        let up = false
        await answering(page, 'tables', () => (up ? { tables: [listed('people')], more: false } : away))
        await answering(page, 'sql', away)
        await page.goto(`${DATA}?table=invoices`)
        await expect(page.getByTestId('data-trouble')).toContainText("Coresmith couldn't reach forge-01.")

        up = true
        await page.getByRole('button', { name: 'Try again' }).click()
        await expect(page.getByTestId('data-trouble')).toHaveText("There's no table called invoices any more.")

        await tabs(page, 'Data').getByRole('link', { name: 'SQL' }).click()
        await editor(page).fill('SELECT 1')
        await run(page).click()
        await expect(answer(page).getByTestId('data-trouble')).toContainText("Coresmith couldn't reach forge-01.")
        await expect(answer(page).getByRole('button', { name: 'Try again' })).toBeVisible()
    })

    test('an empty database and an empty table say so', async ({ page }) => {
        await withTables(page, [])
        await page.goto(DATA)
        await expect(page.getByTestId('data-no-tables')).toContainText('ledger_production has no tables yet.')

        await withTables(page)
        await answering(page, 'rows', {
            ...people,
            rows: [],
            cut: [],
            from: 0,
            to: 0,
            more: false,
            total: { count: 0, exact: true }
        })
        await page.goto(`${DATA}?table=people`)
        await expect(rows(page)).toContainText('people is empty.')
    })
})

test.describe('running SQL', () => {
    test('it carries on from the table, runs with the keyboard and shows what came back', async ({
        page
    }, testInfo) => {
        await withTables(page)
        await answering(page, 'rows', people)
        const asked = await answering(page, 'sql', ran())
        await page.goto(`${DATA}?table=people`)
        await expect(rows(page).getByTestId('data-row')).toHaveCount(3)
        await rows(page).getByRole('link', { name: 'Open in SQL' }).click()

        await expect.poll(() => query(page)).toEqual({ tab: 'sql', table: 'people' })
        await expect(editor(page)).toContainText('FROM "people"')
        await (isMobile(testInfo) ? run(page).click() : editor(page).press('ControlOrMeta+Enter'))
        await expect(page.getByTestId('sql-result')).toContainText('1 row · 3 ms')
        expect(asked).toEqual([{ sql: people.sql, changes: false, sure: false }])

        await page.getByRole('button', { name: 'Open row 1', exact: true }).click()
        await expect(page.getByTestId('row-values')).toContainText('120')
        await page.keyboard.press('Escape')

        await tabs(page, 'Data').getByRole('link', { name: 'Tables' }).click()
        await expect(rows(page).getByTestId('data-row')).toHaveCount(3)
        await tabs(page, 'Data').getByRole('link', { name: 'SQL' }).click()
        await expect(editor(page)).toContainText('FROM "people"')
        await expect(page.getByTestId('sql-result')).toBeVisible()
    })

    test('it only reads until changes are allowed, and the tables are read again after one', async ({ page }) => {
        const tables = await withTables(page)
        await answering(page, 'rows', people)
        const asked = await answering(page, 'sql', (body) =>
            body.changes
                ? ran({ results: [result({ columns: null, rows: [], done: '3 rows changed' })] })
                : ran({
                      results: [],
                      trouble: {
                          kind: 'changes',
                          text: 'That changes data, and this page only reads until you allow changes.',
                          words: null
                      }
                  })
        )
        await page.goto(`${DATA}?tab=sql`)
        await expect(page.getByTestId('sql-changes-note')).toHaveText(
            "Until you tick this, what you run can read and can't change anything."
        )
        await expect(run(page)).toBeDisabled()
        await editor(page).fill("UPDATE people SET email = 'x' WHERE id < 4")
        await run(page).click()

        await answer(page).getByRole('button', { name: 'Allow changes and run it' }).click()
        await expect(page.getByTestId('sql-result')).toContainText('3 rows changed')
        await expect(page.getByLabel('Allow changes')).toBeChecked()
        await expect(page.getByTestId('sql-changes-note')).toContainText('can change and delete')
        expect(asked.map((each) => each.changes)).toEqual([false, true])

        await tabs(page, 'Data').getByRole('link', { name: 'Tables' }).click()
        await expect.poll(() => tables.map((each) => String(each.url).endsWith('?fresh=1'))).toEqual([false, true])
        await page.reload()
        await tabs(page, 'Data').getByRole('link', { name: 'SQL' }).click()
        await expect(page.getByLabel('Allow changes')).not.toBeChecked()
    })

    test('a statement that wipes data asks first, with the last backup beside it', async ({ page }) => {
        await withTables(page)
        const asked = await answering(page, 'sql', (body) =>
            body.sure
                ? ran({ results: [result({ columns: null, rows: [], done: '120 rows deleted' })] })
                : { dangers: ['It deletes every row in people.'], backup: 'today 02:30' }
        )
        await page.goto(`${DATA}?tab=sql`)
        await page.getByLabel('Allow changes').click()
        await editor(page).fill('DELETE FROM people')
        await run(page).click()

        await expect(dialog(page).getByRole('heading', { name: 'Run this on ledger_production?' })).toBeVisible()
        await expect(dialog(page)).toContainText(
            "It deletes every row in people. There's no undo. The last backup is from today 02:30."
        )
        await dialog(page).getByRole('button', { name: 'Cancel' }).click()
        await expect(dialog(page)).toHaveCount(0)
        expect(asked).toHaveLength(1)

        await run(page).click()
        await dialog(page).getByRole('button', { name: 'Run it' }).click()
        await expect(page.getByTestId('sql-result')).toContainText('120 rows deleted')
        expect(asked.at(-1)).toEqual({ sql: 'DELETE FROM people', changes: true, sure: true })
    })

    test('several results each get a button, a plan keeps its shape, and the rest is explained', async ({ page }) => {
        await withTables(page)
        const plan = ['Seq Scan on people  (cost=0.00..18.40 rows=840 width=69)', '  Filter: (id > 3)']
        await answering(
            page,
            'sql',
            ran({
                results: [
                    result({
                        rows: Array.from({ length: 200 }, (_, index) => [String(index)]),
                        more: true,
                        done: '200+ rows'
                    }),
                    result({ columns: null, rows: [], done: 'Begin done' }),
                    result({ columns: ['QUERY PLAN'], rows: plan.map((line) => [line]), done: '2 rows' })
                ],
                notices: 'hello',
                open: true,
                cut: true
            })
        )
        await page.goto(`${DATA}?tab=sql`)
        await editor(page).fill('SELECT 1; BEGIN; EXPLAIN SELECT 1')
        await run(page).click()

        await expect(answer(page).locator('pre').first()).toHaveText(plan.join('\n'))
        await expect(page.getByTestId('sql-left-open')).toContainText(
            'never committed it, so ledger_production is as it was'
        )
        await expect(page.getByTestId('sql-cut')).toContainText('stops reading after 2 MB')
        await expect(answer(page)).toContainText('hello')
        await answer(page).getByRole('button', { name: '1. 200+ rows' }).click()
        await expect(answer(page)).toContainText('These are the first 200 rows.')
        await noSidewaysScroll(page)
    })

    test("a mistake shows the database's own words, and only the selected part can run", async ({ page }) => {
        await withTables(page)
        const asked = await answering(
            page,
            'sql',
            ran({
                results: [result({ columns: null, rows: [], done: 'Begin done' })],
                open: true,
                trouble: {
                    kind: 'refused',
                    text: 'PostgreSQL refused it.',
                    words: 'column "nope" does not exist\nSELECT nope\n       ^'
                }
            })
        )
        await page.goto(`${DATA}?tab=sql`)
        await editor(page).fill('SELECT nope')
        await run(page).click()
        await expect(page.getByTestId('data-trouble-words')).toHaveText(
            'column "nope" does not exist\nSELECT nope\n       ^'
        )
        await expect(page.getByTestId('data-trouble')).toContainText(
            'It stopped at statement 2, inside a transaction that never reached COMMIT, so nothing it changed was kept.'
        )
        await expect(page.getByTestId('sql-left-open')).toHaveCount(0)

        await editor(page).locator('.cm-line').click({ clickCount: 3 })
        await page.getByRole('button', { name: 'Run the selection' }).click()
        await expect.poll(() => asked.length).toBe(2)
        expect(asked.map((each) => each.sql)).toEqual(['SELECT nope', 'SELECT nope'])
    })

    test('AI writes the SQL from words, says what it does, and gives back what was there', async ({ page }) => {
        await withTables(page)
        await answering(page, 'sql', ran())
        const written = {
            id: '01JF0000000000000000000005',
            status: 'done',
            answer: {
                sql: 'DELETE FROM people\nWHERE email IS NULL;',
                says: 'Deletes the `people` without an email.',
                changes: true
            },
            model: 'Fake Large',
            seconds: 2,
            error: null,
            rating: null,
            off: null
        }
        const asked = await answering(page, 'ai', () => written)
        await page.goto(`${DATA}?tab=sql`)
        const words = page.getByTestId('sql-words')
        const write = words.getByRole('button', { name: 'Write the SQL' })
        await expect(words).toContainText('never their rows')
        await expect(write).toBeDisabled()
        await editor(page).fill('SELECT 1')
        await words.getByLabel('Describe what you want').fill('delete the people without an email')
        await words.getByLabel('Describe what you want').press('Enter')

        await expect(editor(page)).toContainText('WHERE email IS NULL;')
        await expect(page.getByTestId('sql-says')).toContainText('Deletes the people without an email.')
        await expect(page.getByTestId('sql-says')).toContainText('tick Allow changes before you run it')
        await expect(page.getByTestId('sql-says')).toContainText('Written by AI. Check it before you run it.')
        expect(asked).toEqual([{ words: 'delete the people without an email', sql: 'SELECT 1', again: false }])
        await page.getByLabel('Allow changes').click()
        await expect(page.getByTestId('sql-says')).not.toContainText('tick Allow changes')

        await page.getByRole('button', { name: 'Put my SQL back' }).click()
        await expect(editor(page)).toHaveText('SELECT 1')
        await expect(page.getByRole('button', { name: 'Put my SQL back' })).toHaveCount(0)
        await expect(page.getByTestId('sql-says')).toHaveCount(0)
    })

    test('private values in the SQL stay in the browser, and the first version comes back after two tries', async ({
        page
    }) => {
        await withTables(page)
        await answering(page, 'rows', people)
        const mine = "UPDATE people SET email = 'ada@example.test', password = 'hunter2'"
        const reply = (sql: string) => ({
            id: '01JF0000000000000000000006',
            status: 'done',
            answer: { sql, says: "Sets the email to 'hidden-value-1'.", changes: true },
            model: 'Fake Large',
            seconds: 2,
            error: null,
            rating: null,
            off: null
        })
        let answered = reply("UPDATE people\nSET email = 'hidden-value-1', password = 'hidden-value-2'\nWHERE id = 1;")
        const asked = await answering(page, 'ai', () => answered)
        await page.goto(`${DATA}?tab=sql`)
        const words = page.getByTestId('sql-words')
        const write = words.getByRole('button', { name: 'Write the SQL' })
        const back = page.getByRole('button', { name: 'Put my SQL back' })
        await editor(page).fill(mine)
        await words.getByLabel('Describe what you want').fill('only for the first one')
        await write.click()

        await expect(editor(page)).toContainText("email = 'ada@example.test', password = 'hunter2'")
        await expect(editor(page)).toContainText('WHERE id = 1;')
        await expect(page.getByTestId('sql-says')).toContainText("Sets the email to 'ada@example.test'.")
        expect(asked[0].sql).toBe("UPDATE people SET email = 'hidden-value-1', password = 'hidden-value-2'")
        expect(JSON.stringify(asked)).not.toMatch(/ada@|hunter2/)

        answered = reply('UPDATE people SET email = NULL WHERE id = 2;')
        await write.click()
        await expect(editor(page)).toContainText('WHERE id = 2;')
        await back.click()
        await expect(editor(page)).toHaveText(mine)
        await expect(back).toHaveCount(0)

        answered = reply("SELECT 'hidden-value-9';")
        await write.click()
        await expect(words.getByRole('alert')).toContainText("AI couldn't answer this time.")
        await expect(editor(page)).toHaveText(mine)
    })

    test('a refused statement can only be run while it is still the one on screen', async ({ page }) => {
        await withTables(page)
        await answering(page, 'rows', people)
        const asked = await answering(
            page,
            'sql',
            ran({
                results: [],
                trouble: {
                    kind: 'changes',
                    text: 'That changes data, and this page only reads until you allow changes.',
                    words: null
                }
            })
        )
        await page.goto(`${DATA}?tab=sql`)
        const allow = answer(page).getByRole('button', { name: 'Allow changes and run it' })
        await editor(page).fill('DELETE FROM people')
        await run(page).click()
        await expect(allow).toBeVisible()

        await rewrite(page, 'SELECT 1')
        await expect(page.getByTestId('data-trouble')).toBeVisible()
        await expect(allow).toHaveCount(0)

        await tabs(page, 'Data').getByRole('link', { name: 'Tables' }).click()
        await list(page)
            .getByRole('link', { name: /^people/ })
            .click()
        await rows(page).getByRole('link', { name: 'Open in SQL' }).click()
        await expect(editor(page)).toContainText('FROM "people"')
        await expect(page.getByTestId('data-trouble')).toHaveCount(0)
        await page.getByRole('button', { name: 'Put my SQL back' }).click()
        await expect(editor(page)).toHaveText('SELECT 1')
        expect(asked).toHaveLength(1)
    })

    test('what AI could not write is said, and the SQL stays as it was', async ({ page }) => {
        await withTables(page)
        const nothing = { id: null, answer: null, model: null, seconds: null, error: null, rating: null, off: null }
        const failed = "AI couldn't write that. Say it in other words, or name the table you mean."
        let reply: Record<string, unknown> = { ...nothing, status: 'failed', error: failed }
        const asked = await answering(page, 'ai', () => reply)
        await page.goto(`${DATA}?tab=sql`)
        const words = page.getByTestId('sql-words')
        const write = words.getByRole('button', { name: 'Write the SQL' })
        await editor(page).fill('SELECT 1')
        await words.getByLabel('Describe what you want').fill('unpaid invoices')
        await write.click()
        await expect(words.getByRole('alert')).toHaveText(failed)

        reply = {
            ...nothing,
            status: 'done',
            answer: { sql: null, says: 'None of these tables holds invoices.', changes: false }
        }
        await write.click()
        await expect(page.getByTestId('sql-says')).toHaveText('None of these tables holds invoices.')
        await expect(words.getByRole('alert')).toHaveCount(0)
        await expect(page.getByRole('button', { name: 'Put my SQL back' })).toHaveCount(0)
        await expect(editor(page)).toHaveText('SELECT 1')

        await rewrite(page, `SELECT ${'1, '.repeat(1400)}1`)
        await expect(words).toContainText('too long for AI to read')
        await write.click()
        await expect.poll(() => asked.map((each) => each.sql)).toEqual(['SELECT 1', 'SELECT 1', ''])
    })

    test('a query is saved by name, picked again, changed and deleted', async ({ page }, testInfo) => {
        const name = `Orders, ${testInfo.project.name}`
        await withTables(page)
        await page.goto(`${DATA}?tab=sql`)
        const bar = page.getByTestId('saved-queries')
        const picker = bar.getByLabel('Saved queries')
        const said = page.getByTestId('sql-said')
        await expect(page.getByRole('button', { name: 'Save query' })).toBeDisabled()
        await editor(page).fill('SELECT 1')
        await page.getByRole('button', { name: 'Save query' }).click()
        await expect(dialog(page)).toContainText('Anyone who can open the data of ledger_production can use it.')
        await dialog(page).getByLabel('Name').fill(name)
        await dialog(page).getByRole('button', { name: 'Save', exact: true }).click()

        await expect(dialog(page)).toHaveCount(0)
        await expect(said).toHaveText('Saved.')
        await expect(picker.getByRole('option', { name, exact: true })).toBeAttached()
        await expect(bar.getByRole('button', { name: 'Save changes' })).toHaveCount(0)

        await rewrite(page, 'SELECT 2')
        await expect(said).toHaveText('')
        await bar.getByRole('button', { name: 'Save changes' }).click()
        await expect(bar.getByRole('button', { name: 'Save changes' })).toHaveCount(0)
        await expect(said).toHaveText('Saved.')
        expect(await page.evaluate(() => document.activeElement === document.body)).toBe(false)

        await rewrite(page, 'SELECT 3')
        await page.getByRole('button', { name: 'Save as new' }).click()
        await dialog(page).getByLabel('Name').fill(name.toUpperCase())
        await dialog(page).getByRole('button', { name: 'Save', exact: true }).click()
        await expect(dialog(page).getByRole('alert')).toHaveText(
            `There's already a query called ${name.toUpperCase()}. Pick another name.`
        )
        await dialog(page).getByRole('button', { name: 'Cancel' }).click()
        await expect(bar.getByRole('alert')).toHaveCount(0)

        await page.reload()
        await expect(editor(page)).toContainText('Write SQL, such as')
        await editor(page).fill('SELECT 4')
        await picker.selectOption({ label: name })
        await expect(editor(page)).toHaveText('SELECT 2')
        await bar.getByRole('button', { name: 'Put my SQL back' }).click()
        await expect(editor(page)).toHaveText('SELECT 4')
        await expect(bar.getByRole('button', { name: 'Save changes' })).toHaveCount(0)

        await picker.selectOption({ label: name })
        await bar.getByRole('button', { name: `Delete ${name}` }).click()
        await dialog(page).getByRole('button', { name: 'Delete it' }).click()
        await expect(dialog(page)).toHaveCount(0)
        await expect(said).toHaveText(`Deleted ${name}.`)
        await expect(page.getByRole('option', { name, exact: true })).toHaveCount(0)
        await expect(editor(page)).toHaveText('SELECT 2')
    })

    test('nothing typed is lost between saved queries, and a slow answer changes the right one', async ({ page }) => {
        const query = (id: string, name: string, sql: string) => ({ id, name, sql })
        let saved = [query('q1', 'Orders', 'SELECT 1'), query('q2', 'People', 'SELECT 2')]
        const sent: Record<string, unknown>[] = []
        let answered = Promise.resolve()
        await withTables(page)
        await page.route(/\/data\/queries(\/\w+)?$/, async (route) => {
            const body = route.request().postDataJSON() as Record<string, unknown> | null

            if (route.request().method() === 'PUT') {
                sent.push({ ...body, to: route.request().url().split('/').at(-1) })
                await answered
                saved = [query('q1', 'Orders', String(body?.sql)), saved[1]]
            }

            await route.fulfill({ json: { id: 'q1', saved } })
        })
        await page.goto(`${DATA}?tab=sql`)
        const bar = page.getByTestId('saved-queries')
        const picker = bar.getByLabel('Saved queries')
        const back = bar.getByRole('button', { name: 'Put my SQL back' })
        await editor(page).fill('SELECT mine')
        await picker.selectOption('q1')
        await picker.selectOption('q2')
        await expect(editor(page)).toHaveText('SELECT 2')
        await back.click()
        await expect(editor(page)).toHaveText('SELECT mine')
        await expect(back).toHaveCount(0)

        await picker.selectOption('q1')
        await rewrite(page, 'SELECT 11')
        let release = () => {}
        answered = new Promise((resolve) => (release = resolve))
        await bar.getByRole('button', { name: 'Save changes' }).click()
        await picker.selectOption('q2')
        release()
        await expect(page.getByTestId('sql-said')).toHaveText('Saved Orders.')
        await expect(picker).toHaveValue('q2')
        await expect(editor(page)).toHaveText('SELECT 2')
        await expect(bar.getByRole('button', { name: 'Save changes' })).toHaveCount(0)
        expect(sent).toEqual([{ sql: 'SELECT 11', before: 'SELECT 1', to: 'q1' }])
    })

    test("someone else's change or delete is said, with the SQL still there", async ({ page }) => {
        const mine = { id: 'q1', name: 'Orders', sql: 'SELECT 1' }
        let reply: { status: number; json: Record<string, unknown> } = { status: 200, json: { saved: [mine] } }
        await withTables(page)
        await page.route(/\/data\/queries(\/\w+)?$/, (route) =>
            route.fulfill(route.request().method() === 'GET' ? { json: { saved: [mine] } } : reply)
        )
        await page.goto(`${DATA}?tab=sql`)
        const bar = page.getByTestId('saved-queries')
        await bar.getByLabel('Saved queries').selectOption('q1')
        await rewrite(page, 'SELECT 5')
        reply = {
            status: 409,
            json: { message: 'Someone else changed Orders after you opened it.', saved: [{ ...mine, sql: 'SELECT 9' }] }
        }
        await bar.getByRole('button', { name: 'Save changes' }).click()
        await expect(bar.getByRole('alert')).toContainText('Someone else changed Orders')
        await expect(editor(page)).toHaveText('SELECT 5')

        reply = { status: 404, json: { message: 'No query results for model' } }
        await bar.getByRole('button', { name: 'Save changes' }).click()
        await expect(bar.getByRole('alert')).toContainText('Someone else deleted Orders. Your SQL is still here')
        await expect(editor(page)).toHaveText('SELECT 5')
    })

    test('it suggests the tables and columns that are really there', async ({ page }) => {
        await withTables(page)
        await page.goto(`${DATA}?tab=sql`)
        await editor(page).click()
        await page.keyboard.type('SELECT * FROM peo', { delay: 30 })
        await expect(page.getByRole('option', { name: 'people', exact: true })).toBeVisible()
        await page.waitForTimeout(120)
        await page.keyboard.press('Enter')
        await expect(editor(page)).toContainText('SELECT * FROM people')
    })
})

for (const theme of ['light', 'dark'] as const) {
    test(`looking at data and running SQL have no serious or critical violations in ${theme}`, async ({ page }) => {
        await useTheme(page, theme)
        await withTables(page)
        await answering(page, 'rows', people)
        await answering(page, 'sql', (body) =>
            body.changes ? { dangers: ['It empties people.'], backup: null } : ran()
        )
        await page.goto(`${DATA}?table=people`)
        await page.getByRole('button', { name: 'Filter' }).click()
        await expect(rows(page).getByTestId('data-row')).toHaveCount(3)
        expect(await blockingViolations(page), `the rows in ${theme}`).toEqual([])

        await page.getByRole('button', { name: 'Open row 1', exact: true }).click()
        await expect(dialog(page)).toBeVisible()
        expect(await blockingViolations(page), `a row in ${theme}`).toEqual([])
        await page.keyboard.press('Escape')

        await rows(page).getByRole('link', { name: 'Open in SQL' }).click()
        await run(page).click()
        await expect(page.getByTestId('sql-result')).toBeVisible()
        expect(await blockingViolations(page), `SQL in ${theme}`).toEqual([])
        await page.getByLabel('Allow changes').click()
        await run(page).click()
        await expect(dialog(page)).toContainText('Coresmith has no backup of ledger_production yet.')
        expect(await blockingViolations(page), `the question in ${theme}`).toEqual([])
    })
}

asMember("someone who can't see the password isn't offered the data", async ({ page }) => {
    const asked: Request[] = []
    page.on('request', (request) => /\/data([/?]|$)/.test(request.url()) && asked.push(request))
    await gotoDatabase(page, 'forge-01', 'ledger_production')

    await expect(page.getByRole('link', { name: 'Browse data' })).toHaveCount(0)
    expect(asked).toEqual([])
    expect((await page.goto(DATA))?.status()).toBe(403)
})
