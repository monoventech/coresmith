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
const card = (page: Page) => page.getByTestId('numbers-card')
const value = (page: Page, chart: string) => card(page).getByTestId(`trend-${chart}`).getByTestId('trend-value')

test.describe("a database's numbers over time", () => {
    test('a PostgreSQL database shows a day of its size, connections, transactions and reads', async ({ page }) => {
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(card(page).getByRole('heading', { level: 4 })).toHaveText([
            'Size',
            'Connections',
            'Transactions a second',
            'Reads from memory'
        ])
        await expect(value(page, 'bytes')).toHaveText(/^1\.\d\sGB$/)
        await expect(value(page, 'from-memory')).toHaveText(/^\d+(\.\d)?%$/)
        await expect(card(page).getByTestId('trend-bytes')).toContainText(/Grew \d+(\.\d)?\sMB/)
        await expect(card(page).getByTestId('numbers-note')).toHaveCount(0)
        await noSidewaysScroll(page)
    })

    test('a week starts seven days ago', async ({ page }) => {
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        const day = card(page).getByRole('button', { name: '24 hours' })
        const week = card(page).getByRole('button', { name: '7 days' })
        const size = card(page).getByTestId('trend-bytes')

        await expect(day).toHaveAttribute('aria-pressed', 'true')
        await expect(size).toContainText(/\d\d:\d\d/)
        await week.click()
        await expect(week).toHaveAttribute('aria-pressed', 'true')
        await expect(day).toHaveAttribute('aria-pressed', 'false')
        await expect(size).toContainText(/(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sept?|Oct|Nov|Dec) \d+/)
    })

    test('the arrow keys read another moment in every chart', async ({ page }) => {
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        const moment = card(page).getByRole('slider', { name: 'Moment' })
        await expect(moment).toHaveAttribute('aria-valuetext', 'Now')

        await moment.focus()
        await page.keyboard.press('Home')
        await expect(moment).toHaveAttribute('aria-valuenow', '0')
        await expect(moment).toHaveAttribute(
            'aria-valuetext',
            /: Size 1\.\d\sGB, Connections \d+, Transactions a second [\d.]+, Reads from memory [\d.]+%$/
        )
        await expect(card(page).getByTestId('trend-dot')).toHaveCount(4)
        const first = await value(page, 'per-second').innerText()

        await page.keyboard.press('ArrowUp')
        await expect(moment).toHaveAttribute('aria-valuenow', '1')
        await page.keyboard.press('ArrowLeft')
        await page.keyboard.press('PageUp')
        await expect(moment).toHaveAttribute('aria-valuenow', '12')
        await expect(value(page, 'per-second')).not.toHaveText(first)

        await moment.blur()
        await expect(card(page).getByTestId('trend-dot')).toHaveCount(0)
        await expect(moment).toHaveAttribute('aria-valuetext', 'Now')
    })

    test('pointing at one chart reads the same moment in the others', async ({ page }) => {
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        const chart = card(page).getByTestId('trend-connections').getByRole('presentation')
        await chart.scrollIntoViewIfNeeded()
        const box = (await chart.boundingBox()) ?? { x: 0, y: 0, width: 0, height: 0 }

        await chart.dispatchEvent('pointermove', {
            clientX: box.x + box.width / 2,
            clientY: box.y + 10,
            pointerType: 'mouse'
        })
        await expect(card(page).getByTestId('trend-dot')).toHaveCount(4)
        await expect(card(page).getByTestId('numbers-moment')).toHaveText(/ \d+, \d\d:\d\d$/)

        await chart.dispatchEvent('pointerleave', { pointerType: 'mouse' })
        await expect(card(page).getByTestId('trend-dot')).toHaveCount(0)
    })

    test('the same numbers are there as a table', async ({ page }) => {
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await card(page).getByRole('button', { name: 'Show as a table' }).click()

        const table = card(page).getByRole('table', { name: 'Hour by hour, newest first' })
        await expect(table.getByRole('columnheader')).toHaveText([
            'Hour',
            'Size',
            'Connections',
            'Transactions a second',
            'Reads from memory'
        ])
        expect(await table.getByRole('rowheader').count()).toBeLessThanOrEqual(25)

        await card(page).getByRole('button', { name: '7 days' }).click()
        const days = card(page).getByRole('table', { name: 'Day by day, newest first' })
        expect(await days.getByRole('rowheader').count()).toBeLessThanOrEqual(8)

        await card(page).getByRole('button', { name: 'Hide the table' }).click()
        await expect(card(page).getByRole('table')).toHaveCount(0)
    })

    test('a MySQL that reads from the disk a lot is told what that means', async ({ page }) => {
        await gotoDatabase(page, 'anvil-01', 'warehouse')

        await expect(card(page).getByRole('heading', { level: 4 }).nth(2)).toHaveText('Queries a second')
        await expect(card(page).getByTestId('numbers-note')).toContainText(
            'Fewer than 90% of reads came from memory, so MySQL often waits for the disk.'
        )
    })

    test('a Redis shows its memory, keys, commands and hit rate', async ({ page }) => {
        await gotoDatabase(page, 'forge-01', 'cache_production')

        await expect(card(page).getByRole('heading', { level: 4 })).toHaveText([
            'Memory',
            'Keys',
            'Commands a second',
            'Hit rate'
        ])
        await expect(value(page, 'keys')).toHaveText(/^\d\d,\d{3}$/)
        await expect(card(page).getByTestId('numbers-note')).toHaveText(
            'The hit rate is how often a key an app asked for was there.'
        )
    })

    test('before the second reading, the card says when the charts come', async ({ page }) => {
        const empty = { from: 0, step: 300, values: {} as Record<string, null[]> }

        for (const name of ['bytes', 'connections', 'keys', 'per_second', 'hits', 'misses']) {
            empty.values[name] = Array.from({ length: 288 }, () => null)
        }

        await withProps(page, PAGE, (props) => {
            props.numbers = { engine: 'PostgreSQL', whole_engine: false, shared: false, day: empty, week: empty }
        })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(card(page).getByTestId('numbers-waiting')).toHaveText(
            'Coresmith reads PostgreSQL every 5 minutes. The first charts show here after two readings.'
        )
        await expect(card(page).getByRole('button')).toHaveCount(0)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the card has no serious or critical violations in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await gotoDatabase(page, 'forge-01', 'ledger_production')
            await card(page).getByRole('button', { name: 'Show as a table' }).click()
            await card(page).getByRole('slider', { name: 'Moment' }).focus()
            await page.keyboard.press('Home')
            expect(await blockingViolations(page)).toEqual([])
            await noSidewaysScroll(page)
        })
    }
})
