// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { Page } from '@playwright/test'
import {
    blockingViolations,
    captureClipboard,
    clipboardText,
    dialog,
    expect,
    gotoDatabase,
    isMobile,
    noSidewaysScroll,
    test,
    useTheme
} from './support/fixtures'

const KEYS = '/servers/forge-01/databases/cache_production/keys'

const key = (name: string, props: Record<string, unknown> = {}) => ({
    id: Buffer.from(name).toString('hex'),
    name,
    kind: 'string',
    expires: null,
    bytes: 96,
    size: '96 B',
    ...props
})

const numbers = [
    { number: 0, keys: 120 },
    { number: 1, keys: 18400 }
]

const found = (props: Record<string, unknown> = {}) => ({
    number: 0,
    numbers,
    keys: [
        key('atlas_cache:settings', { expires: 740_000 }),
        key('queues:default', { kind: 'list', size: '1.2 MB' }),
        key('user:9', { kind: 'hash', size: '512 B' })
    ],
    cursor: '17',
    looked: 100,
    ...props
})

const item = (text: string, name: string | null = null, props: Record<string, unknown> = {}) => ({
    name,
    text,
    length: text.length,
    kept: text.length,
    ...props
})

const value = (props: Record<string, unknown> = {}) => ({
    value: {
        kind: 'string',
        expires: null,
        bytes: 96,
        size: '96 B',
        total: 1,
        after: null,
        shown: true,
        items: [item('{"theme":"dark","id":12345678901234567890}')],
        ...props
    }
})

type Answer = Record<string, unknown> | ((body: Record<string, unknown>) => Record<string, unknown>)

async function answering(page: Page, path: string, answer: Answer): Promise<Record<string, unknown>[]> {
    const asked: Record<string, unknown>[] = []

    await page.route(`**/keys/${path}`, async (route) => {
        const body = (route.request().postDataJSON() ?? {}) as Record<string, unknown>
        asked.push(body)
        await route.fulfill({ json: typeof answer === 'function' ? answer(body) : answer })
    })

    return asked
}

const list = (page: Page) => page.getByTestId('key-list')
const shown = (page: Page) => page.getByTestId('key-value')
const pick = (page: Page, name: string) => list(page).getByRole('button', { name }).click()

test.describe('looking through a Redis', () => {
    test("its page leads to its keys, and a key to what's in it", async ({ page }, testInfo) => {
        await answering(page, 'find', found())
        const asked = await answering(page, 'read', value())
        await gotoDatabase(page, 'forge-01', 'cache_production')
        await page.getByRole('link', { name: 'Browse data' }).click()

        await expect(page.getByRole('heading', { level: 1, name: 'Data' })).toBeVisible()
        await expect(list(page).getByRole('listitem')).toHaveCount(3)
        await expect(list(page)).toContainText('String · 96 B · expires in 12 minutes')
        await expect(list(page)).toContainText('List · 1.2 MB · no expiry')

        await pick(page, 'atlas_cache:settings')
        const heading = shown(page).getByRole('heading', { name: 'atlas_cache:settings' })
        await (isMobile(testInfo) ? expect(heading).toBeFocused() : expect(heading).toBeVisible())
        await expect(shown(page)).toContainText('"id": 12345678901234567890')
        expect(asked[0]).toEqual({ number: 0, key: Buffer.from('atlas_cache:settings').toString('hex'), after: '' })
        expect(page.url()).not.toContain('settings')

        if (isMobile(testInfo)) {
            await expect(list(page)).toBeHidden()
            await shown(page).getByRole('button', { name: 'All keys' }).click()
            await expect(list(page)).toBeVisible()
        }

        await noSidewaysScroll(page)
    })

    test('searching, the type and the number all start the list again', async ({ page }) => {
        const asked = await answering(page, 'find', (body) =>
            found({
                number: body.number ?? 0,
                ...(body.search === 'nothing' ? { keys: [], cursor: null } : {})
            })
        )
        await page.goto(KEYS)
        await expect(list(page)).toBeVisible()

        await page.getByRole('combobox', { name: 'Database number' }).selectOption('1')
        await expect.poll(() => asked.at(-1)).toMatchObject({ number: 1, cursor: '0' })
        await page.getByRole('combobox', { name: 'Type' }).selectOption('hash')
        await expect.poll(() => asked.at(-1)).toMatchObject({ number: 1, kind: 'hash' })
        await page.getByRole('searchbox', { name: 'Find keys' }).fill('nothing')
        await expect(page.getByTestId('keys-none')).toHaveText('No key in db1 matches.')
        expect(asked.at(-1)).toMatchObject({ number: 1, kind: 'hash', search: 'nothing', cursor: '0' })
    })

    test('a long search says how far it looked, and looks further when asked', async ({ page }) => {
        const asked = await answering(page, 'find', (body) =>
            body.search === 'rare' && body.cursor !== '77'
                ? found({ keys: [], cursor: body.cursor === '0' ? '99' : '77', looked: 50_000 })
                : found()
        )
        await page.goto(KEYS)
        await page.getByRole('searchbox', { name: 'Find keys' }).fill('rare')

        const none = page.getByTestId('keys-none')
        await expect(none).toContainText('Nothing yet in the 50,000 keys Coresmith looked at.')
        await page.getByRole('button', { name: 'Keep looking' }).click()
        await expect(none).toContainText('Nothing yet in the 100,000 keys Coresmith looked at.')
        await page.getByRole('button', { name: 'Keep looking' }).click()
        await expect(list(page)).toBeVisible()
        expect(asked.map((body) => body.cursor).slice(-3)).toEqual(['0', '99', '77'])
    })

    test('pages go on and back', async ({ page }) => {
        const asked = await answering(page, 'find', (body) =>
            body.cursor === '17' ? found({ keys: [key('second:page')], cursor: null }) : found()
        )
        await page.goto(KEYS)
        await list(page).getByRole('button', { name: 'Next' }).click()
        await expect(list(page)).toContainText('second:page')
        await expect(list(page)).toContainText('Page 2')
        await expect(list(page).getByRole('button', { name: 'Next' })).toBeDisabled()

        await list(page).getByRole('button', { name: 'Previous' }).click()
        await expect(list(page)).toContainText('queues:default')
        expect(asked.at(-1)).toMatchObject({ cursor: '0' })
    })

    test('a list shows its items a page at a time, and long ones say they were cut', async ({ page }) => {
        await answering(page, 'find', found())
        const asked = await answering(page, 'read', (body) =>
            value(
                body.after === '100'
                    ? { kind: 'list', total: 101, items: [item('{"job":101}', '100')] }
                    : {
                          kind: 'list',
                          total: 101,
                          after: '100',
                          items: [item('{"job":1}', '0'), item('x'.repeat(50), '1', { length: 9000 })]
                      }
            )
        )
        await page.goto(KEYS)
        await pick(page, 'queues:default')

        await expect(page.getByTestId('key-facts')).toContainText('List · 101 items · 96 B · no expiry')
        await expect(shown(page).getByRole('columnheader')).toHaveText(['Position', 'Value'])
        await expect(shown(page)).toContainText('The first 50 of 9,000 bytes.')
        await shown(page).getByRole('button', { name: 'Next' }).click()
        await expect(shown(page)).toContainText('"job": 101')
        await expect(shown(page).getByRole('button', { name: 'Next' })).toBeDisabled()
        await shown(page).getByRole('button', { name: 'Previous' }).click()
        await expect(shown(page)).toContainText('"job": 1')
        expect(asked.map((body) => body.after)).toEqual(['', '100', ''])
        await noSidewaysScroll(page)
    })

    test('a text can be copied as it is', async ({ page }) => {
        await captureClipboard(page)
        await answering(page, 'find', found())
        await answering(page, 'read', value())
        await page.goto(KEYS)
        await pick(page, 'atlas_cache:settings')
        await shown(page).getByRole('button', { name: 'Copy' }).click()

        await expect(shown(page).getByRole('button', { name: 'Copied' })).toBeVisible()
        expect(await clipboardText(page)).toBe('{"theme":"dark","id":12345678901234567890}')
    })

    test('a key that went meanwhile says so', async ({ page }) => {
        await answering(page, 'find', found())
        await answering(page, 'read', { value: null })
        await page.goto(KEYS)
        await pick(page, 'user:9')
        await expect(page.getByTestId('key-gone')).toHaveText('This key is gone. It expired, or an app deleted it.')
        await expect(shown(page).getByRole('button', { name: 'Delete' })).toHaveCount(0)
    })

    test('deleting a key asks first and takes it off the list', async ({ page }) => {
        await answering(page, 'find', found())
        await answering(page, 'read', value({ kind: 'hash', total: 1, items: [item('Ada', 'name')] }))
        const asked = await answering(page, 'delete', { deleted: true })
        await page.goto(KEYS)
        await pick(page, 'user:9')
        await shown(page).getByRole('button', { name: 'Delete' }).click()
        await expect(dialog(page)).toContainText('user:9 is gone for good')
        await dialog(page).getByRole('button', { name: 'Delete the key' }).click()

        await expect(list(page).getByRole('listitem')).toHaveCount(2)
        await expect(list(page)).not.toContainText('user:9')
        await expect(shown(page)).toHaveCount(0)
        expect(asked).toEqual([{ number: 0, key: Buffer.from('user:9').toString('hex') }])
        await expect(page.getByRole('combobox', { name: 'Database number' })).toContainText('db0 · 119 keys')
    })

    test('what is emptied is the database on screen, even when another one could not be read', async ({ page }) => {
        await answering(page, 'find', (body) =>
            body.number === 1
                ? { trouble: { kind: 'late', text: 'Redis on forge-01 took too long to answer.', words: null } }
                : found()
        )
        let refuse = true
        const asked = await answering(page, 'empty', () =>
            refuse
                ? {
                      trouble: {
                          kind: 'busy',
                          text: 'That was a lot at once. Wait a minute, then try again.',
                          words: null
                      }
                  }
                : { emptied: true }
        )
        await page.goto(KEYS)
        await page.getByRole('combobox', { name: 'Database number' }).selectOption('1')
        await expect(page.getByRole('alert')).toContainText('took too long to answer')
        await expect(page.getByRole('combobox', { name: 'Database number' })).toHaveValue('0')
        await expect(page.getByRole('button', { name: 'Empty db0' })).toHaveCount(0)

        await page.getByRole('button', { name: 'Try again' }).click()
        await page.getByRole('button', { name: 'Empty db0' }).click()
        const name = dialog(page).getByLabel('Type cache_production to confirm')
        await name.fill('cache_production')
        await dialog(page).getByRole('button', { name: 'Empty db0' }).click()
        await expect(dialog(page).getByRole('alert')).toContainText('That was a lot at once.')
        await expect(name).toHaveValue('cache_production')

        refuse = false
        await dialog(page).getByRole('button', { name: 'Empty db0' }).click()
        await expect(dialog(page)).toHaveCount(0)
        expect(asked.map((body) => body.number)).toEqual([0, 0])
    })

    test('emptying a numbered database takes its name first', async ({ page }) => {
        let emptied = false
        await answering(page, 'find', () =>
            emptied ? found({ numbers: [{ number: 0, keys: 0 }, numbers[1]], keys: [], cursor: null }) : found()
        )
        const asked = await answering(page, 'empty', () => ((emptied = true), { emptied: true }))
        await page.goto(KEYS)
        await page.getByRole('button', { name: 'Empty db0' }).click()
        await expect(dialog(page)).toContainText('This deletes 120 keys for good.')
        const sure = dialog(page).getByRole('button', { name: 'Empty db0' })
        await expect(sure).toBeDisabled()
        await dialog(page).getByLabel('Type cache_production to confirm').fill('cache_production')
        await sure.click()

        await expect(page.getByTestId('keys-none')).toHaveText('db0 is empty.')
        await expect(page.getByRole('button', { name: 'Empty db0' })).toHaveCount(0)
        expect(asked).toEqual([{ number: 0, name: 'cache_production' }])
    })

    test('a Redis with nothing in it, and one that does not answer', async ({ page }) => {
        let up = false
        await answering(page, 'find', () =>
            up
                ? found({ numbers: [{ number: 0, keys: 0 }], keys: [], cursor: null })
                : { trouble: { kind: 'blocked', text: "Redis on forge-01 isn't answering.", words: null } }
        )
        await page.goto(KEYS)
        await expect(page.getByRole('alert')).toContainText("Redis on forge-01 isn't answering.")
        up = true
        await page.getByRole('button', { name: 'Try again' }).click()
        await expect(page.getByTestId('keys-empty')).toHaveText(
            'cache_production is empty. Keys show here once an app stores something.'
        )
        await expect(page.getByRole('searchbox', { name: 'Find keys' })).toHaveCount(0)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the page has no serious or critical violations in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await answering(page, 'find', found())
            await answering(
                page,
                'read',
                value({ kind: 'hash', total: 2, items: [item('Ada', 'name'), item('', 'note')] })
            )
            await page.goto(KEYS)
            await pick(page, 'user:9')
            await expect(page.getByTestId('key-items')).toBeVisible()
            expect(await blockingViolations(page), `the page in ${theme}`).toEqual([])

            await shown(page).getByRole('button', { name: 'Delete' }).click()
            await dialog(page).evaluate((element) =>
                Promise.all(element.getAnimations({ subtree: true }).map((each) => each.finished))
            )
            expect(await blockingViolations(page), `the dialog in ${theme}`).toEqual([])
        })
    }
})
