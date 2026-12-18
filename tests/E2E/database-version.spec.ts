// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { Page } from '@playwright/test'
import {
    blockingViolations,
    dialog,
    expect,
    gotoDatabase,
    gotoServerTab,
    noSidewaysScroll,
    test,
    useTheme,
    withProps
} from './support/fixtures'

const version = {
    type: 'postgresql',
    name: 'PostgreSQL',
    current: '16.11',
    newer: [19, 18, 17],
    note: null,
    labels: {},
    state: null,
    back: false,
    step: null,
    from: null,
    to: null,
    error: null,
    when: null,
    kept: null,
    kept_until: null,
    apps: [
        { id: '01aaaaaaaaaaaaaaaaaaaaaaaa', name: 'ledger', uses: true, running: true },
        { id: '01bbbbbbbbbbbbbbbbbbbbbbbb', name: 'docs', uses: false, running: true }
    ],
    can_change: true
}

const upgraded = {
    current: '19.0',
    newer: [],
    state: 'done',
    from: 16,
    to: 19,
    when: 'today 10:20',
    kept: 16,
    kept_until: 'Dec 23'
}

async function versionShowing(page: Page, props: Record<string, unknown> = {}) {
    await withProps(page, /\/databases\/[\w.-]+$/, (current) => {
        current.version = { ...version, ...props }
    })
}

const card = (page: Page) => page.getByTestId('version-card')

test.describe('PostgreSQL versions', () => {
    test('an upgrade picks the version, offers to stop the apps that use it, and says what it does', async ({
        page
    }) => {
        await versionShowing(page)
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await expect(card(page)).toContainText('forge-01 runs PostgreSQL 16.11. The newest is 19.')
        await card(page).getByRole('button', { name: 'Upgrade' }).click()

        await expect(dialog(page).getByRole('heading', { name: 'Upgrade PostgreSQL on forge-01' })).toBeVisible()
        await expect(dialog(page)).toContainText('Every PostgreSQL database on forge-01 moves together.')
        await expect(dialog(page)).toContainText('stays on forge-01 for a week, so you can go back')
        await expect(dialog(page).getByRole('checkbox', { name: 'ledger' })).toBeChecked()
        await expect(dialog(page).getByRole('checkbox', { name: 'docs' })).not.toBeChecked()
        await dialog(page).getByLabel('Upgrade to').selectOption('18')
        await noSidewaysScroll(page)

        await page.route('**/engine/version', (route) =>
            route.fulfill({ status: 409, headers: { 'x-inertia-location': page.url() } })
        )
        const sent = page.waitForRequest(
            (request) => request.url().endsWith('/engine/version') && request.method() === 'PUT'
        )
        const loaded = page.waitForEvent('load')
        await dialog(page).getByRole('button', { name: 'Upgrade to 18' }).click()
        expect((await sent).postDataJSON()).toEqual({ to: 18, stop: [version.apps[0].id] })
        await loaded
    })

    test('each step shows while it runs, and nothing else can start', async ({ page }) => {
        await versionShowing(page, { state: 'running', step: 'backing_up', from: 16, to: 19 })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(card(page).getByRole('status')).toContainText(
            'Upgrading to 19. Backing up every PostgreSQL database.'
        )
        await expect(card(page).getByRole('button')).toHaveCount(0)
    })

    test('an upgrade that failed says why and can be tried again', async ({ page }) => {
        const error = "PostgreSQL 19 doesn't have timescaledb, which databases here use. Nothing changed."
        await versionShowing(page, { state: 'failed', error, from: 16, to: 19 })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(card(page).getByRole('alert')).toHaveText(error)
        await expect(card(page).getByRole('button', { name: 'Upgrade' })).toBeEnabled()
    })

    test('going back says what is lost and waits for the server to be typed', async ({ page }) => {
        await versionShowing(page, upgraded)
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await expect(page.getByTestId('version-kept')).toContainText(
            'PostgreSQL 16 stays on forge-01 until Dec 23, in case you need to go back.'
        )
        await card(page).getByRole('button', { name: 'Go back to 16' }).click()

        await expect(dialog(page)).toContainText('Anything written since then is lost.')
        const confirm = dialog(page).getByRole('button', { name: 'Go back to 16' })
        await expect(confirm).toBeDisabled()
        await dialog(page).getByLabel('Type forge-01 to confirm').fill('forge-01')
        await expect(confirm).toBeEnabled()
    })

    test('someone who may not change the server only reads it', async ({ page }) => {
        await versionShowing(page, { can_change: false, apps: [] })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(card(page)).toContainText('forge-01 runs PostgreSQL 16.11.')
        await expect(card(page).getByRole('button')).toHaveCount(0)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the card and its questions have no serious or critical violations in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await versionShowing(page, { ...upgraded, newer: [20] })
            await gotoDatabase(page, 'forge-01', 'ledger_production')
            await expect(card(page)).toBeVisible()
            expect(await blockingViolations(page), `the card in ${theme}`).toEqual([])

            await card(page).getByRole('button', { name: 'Upgrade' }).click()
            await expect(dialog(page)).toBeVisible()
            expect(await blockingViolations(page), `upgrading in ${theme}`).toEqual([])
            await page.keyboard.press('Escape')
            await expect(dialog(page)).toHaveCount(0)

            await card(page).getByRole('button', { name: 'Go back to 16' }).click()
            await expect(dialog(page)).toBeVisible()
            expect(await blockingViolations(page), `going back in ${theme}`).toEqual([])
        })
    }
})

const mysql = { type: 'mysql', name: 'MySQL', current: '8.0.46', newer: [804], labels: { 800: '8.0', 804: '8.4' } }

const arm =
    'Oracle makes MySQL 8.4 for Ubuntu only for x86_64 servers, and forge-01 is an Arm server. To run 8.4, restore a backup as a new database on a server with Ubuntu 26.04, which comes with it.'

test.describe('MySQL versions', () => {
    test('an upgrade to 8.4 names the version as people know it and says a copy of the data stays', async ({
        page
    }) => {
        await versionShowing(page, mysql)
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await expect(card(page)).toContainText('forge-01 runs MySQL 8.0.46. The newest is 8.4.')
        await card(page).getByRole('button', { name: 'Upgrade' }).click()

        await expect(dialog(page).getByRole('heading', { name: 'Upgrade MySQL on forge-01' })).toBeVisible()
        await expect(dialog(page)).toContainText('keeps a copy of the data, then starts the new version on it')
        await expect(dialog(page)).toContainText('A copy of the data as it is now stays on forge-01 for a week')
        await expect(dialog(page).getByLabel('Upgrade to').locator('option')).toHaveText(['MySQL 8.4'])
        await expect(dialog(page).getByRole('button', { name: 'Upgrade to 8.4' })).toBeEnabled()
        await noSidewaysScroll(page)
    })

    test('while it switches, the card says it keeps a copy and starts 8.4', async ({ page }) => {
        await versionShowing(page, { ...mysql, state: 'running', step: 'switching', from: 800, to: 804 })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(card(page).getByRole('status')).toContainText(
            'Upgrading to 8.4. Keeping a copy of the data and starting MySQL 8.4.'
        )
    })

    test('after the upgrade, the card names the copy it keeps and offers to go back to 8.0', async ({ page }) => {
        await versionShowing(page, { ...mysql, ...upgraded, current: '8.4.13', from: 800, to: 804, kept: 800 })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(page.getByTestId('version-kept')).toContainText(
            'Upgraded from 8.0 today 10:20. A copy of the data from MySQL 8.0 stays on forge-01 until Dec 23, in case you need to go back.'
        )
        await expect(card(page).getByRole('button', { name: 'Go back to 8.0' })).toBeVisible()
    })

    test('going back that failed says why and can be tried again', async ({ page }) => {
        const error =
            "MySQL's packages on forge-01 stayed on 8.4.13, so Coresmith put everything back as it was. If they're locked to one version, unlock them, then try again."
        await versionShowing(page, {
            ...mysql,
            ...upgraded,
            current: '8.4.13',
            state: 'failed',
            back: true,
            from: 804,
            to: 800,
            kept: 800,
            error
        })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(card(page).getByRole('alert')).toHaveText(error)
        await expect(page.getByTestId('version-kept')).toContainText(
            'Upgraded from 8.0. A copy of the data from MySQL 8.0 stays on forge-01 until Dec 23'
        )
        await expect(card(page).getByRole('button', { name: 'Go back to 8.0' })).toBeEnabled()
    })

    test('on an Arm server with Ubuntu, the card says why it stays on 8.0 and offers no upgrade', async ({ page }) => {
        await versionShowing(page, { ...mysql, newer: [], note: arm })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(card(page)).toContainText(`forge-01 runs MySQL 8.0.46. ${arm}`)
        await expect(card(page)).not.toContainText("That's the newest.")
        await expect(card(page).getByRole('button')).toHaveCount(0)
        await noSidewaysScroll(page)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the MySQL card on an Arm server has no serious or critical violations in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await versionShowing(page, { ...mysql, newer: [], note: arm })
            await gotoDatabase(page, 'forge-01', 'ledger_production')
            await expect(card(page)).toContainText('Oracle makes MySQL 8.4')
            expect(await blockingViolations(page), `the card in ${theme}`).toEqual([])
        })

        test(`the MySQL card and its question have no serious or critical violations in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await versionShowing(page, mysql)
            await gotoDatabase(page, 'forge-01', 'ledger_production')
            await expect(card(page)).toBeVisible()
            expect(await blockingViolations(page), `the card in ${theme}`).toEqual([])

            await card(page).getByRole('button', { name: 'Upgrade' }).click()
            await expect(dialog(page)).toBeVisible()
            expect(await blockingViolations(page), `upgrading in ${theme}`).toEqual([])
        })
    }
})

test.describe('the first PostgreSQL database on a server', () => {
    test('picks its version, and other engines have nothing to pick', async ({ page }) => {
        await withProps(page, /\/databases\/create$/, (current) => {
            current.postgres = { versions: [16, 17, 18, 19], shipped: 16, system: 'Ubuntu' }
        })
        await gotoServerTab(page, 'anvil-01', 'Databases')
        await page.getByRole('link', { name: 'Create a database' }).click()
        const version = page.getByLabel('Version', { exact: true })

        await expect(version).toHaveValue('16')
        await expect(version.locator('option')).toHaveText(['16, the one Ubuntu ships', '17', '18', '19, the newest'])
        await expect(page.getByText("It's the first PostgreSQL database on anvil-01")).toBeVisible()
        await version.selectOption('19')
        await noSidewaysScroll(page)
        expect(await blockingViolations(page)).toEqual([])

        await page.getByLabel('Engine').selectOption('mysql')
        await expect(version).toHaveCount(0)
    })

    test('starts on a newer one where the system ships an old one, which can still be picked', async ({ page }) => {
        await withProps(page, /\/databases\/create$/, (current) => {
            current.postgres = { versions: [18, 13, 16, 17, 19], shipped: 13, system: 'Rocky Linux' }
        })
        await gotoServerTab(page, 'anvil-01', 'Databases')
        await page.getByRole('link', { name: 'Create a database' }).click()
        const version = page.getByLabel('Version', { exact: true })

        await expect(version).toHaveValue('18')
        await expect(version.locator('option')).toHaveText([
            '18',
            '13, the one Rocky Linux ships',
            '16',
            '17',
            '19, the newest'
        ])
    })
})
