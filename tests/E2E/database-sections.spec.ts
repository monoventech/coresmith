// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { Page } from '@playwright/test'
import {
    blockingViolations,
    expect,
    gotoDatabase,
    isMobile,
    noSidewaysScroll,
    test,
    useTheme,
    withProps
} from './support/fixtures'

const PAGE = /\/databases\/[\w.-]+$/
const index = (page: Page) => page.getByTestId('section-index')
const part = (page: Page, name: string) => page.getByRole('region', { name, exact: true })

test.describe("the parts of a database's page", () => {
    test('a PostgreSQL page has four, each with its own cards, and one click goes to any of them', async ({ page }) => {
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        const parts = ['Connect', 'Health', 'Backups', 'Settings']
        await expect(index(page).getByRole('link')).toHaveText(parts)
        await expect(page.getByTestId('panel-main').getByRole('heading', { level: 2 })).toHaveText([
            ...parts,
            'Danger zone'
        ])
        await expect(part(page, 'Connect').getByRole('heading', { name: 'Connection', exact: true })).toBeVisible()
        await expect(part(page, 'Health').getByTestId('health-card')).toBeVisible()
        await expect(part(page, 'Backups').getByTestId('history-card')).toBeVisible()
        await expect(part(page, 'Settings').getByTestId('engine-card')).toBeVisible()

        for (const name of ['Settings', 'Backups', 'Connect']) {
            const link = index(page).getByRole('link', { name, exact: true })

            await link.click()
            await expect(part(page, name).getByRole('heading', { level: 2 })).toBeInViewport()
            await expect(link).toHaveAttribute('aria-current', 'location')
            await expect(page).toHaveURL(new RegExp(`#${name.toLowerCase()}$`))
        }
    })

    test('a link to one part opens there', async ({ page }) => {
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        const tab = await page.context().newPage()

        await tab.goto(`${page.url().split('#')[0]}#backups`)
        await expect(part(tab, 'Health').getByTestId('numbers-card')).toBeVisible()
        await expect(part(tab, 'Backups').getByRole('heading', { level: 2 })).toBeInViewport()
        await tab.close()
    })

    test('Redis has no backups to show, and a SQLite file needs no parts', async ({ page }) => {
        await gotoDatabase(page, 'forge-01', 'cache_production')
        await expect(index(page).getByRole('link')).toHaveText(['Connect', 'Health', 'Settings'])
        await expect(part(page, 'Settings').getByTestId('redis-memory')).toBeVisible()

        await gotoDatabase(page, 'outpost-01', 'relay-edge.sqlite')
        await expect(page.getByTestId('sqlite-card')).toBeVisible()
        await expect(index(page)).toHaveCount(0)
    })

    test('running out of connections links to where the limit is raised', async ({ page }) => {
        await withProps(page, PAGE, (props) => {
            props.health = { ...(props.health as object), state: 'read', crowded: true, tables: [] }
        })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await part(page, 'Health').getByRole('link', { name: 'Memory and connections' }).click()
        await expect(part(page, 'Settings').getByTestId('engine-card')).toBeInViewport()
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the whole page has no serious or critical violations in ${theme}`, async ({ page }, testInfo) => {
            await useTheme(page, theme)
            await gotoDatabase(page, 'forge-01', 'ledger_production')
            await expect(part(page, 'Settings')).toBeVisible()
            expect(await blockingViolations(page)).toEqual([])

            if (isMobile(testInfo)) {
                await noSidewaysScroll(page)
            }
        })
    }
})
