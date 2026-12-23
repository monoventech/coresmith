// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { Page } from '@playwright/test'
import {
    blockingViolations,
    dialog,
    expect,
    gotoApplication,
    gotoDatabase,
    main,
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
        current.extensions = { on, offered, restarts: [], change: null, can_change: true, ...props }
    })
}

const card = (page: Page) => page.getByTestId('extensions-card')

test.describe('PostgreSQL extensions', () => {
    test('the list says when an extension can restart PostgreSQL', async ({ page }) => {
        await extensionsShowing(page)
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await card(page).getByRole('button', { name: 'Turn on an extension' }).click()
        await expect(dialog(page)).toContainText("PostgreSQL doesn't restart, and your apps keep running.")

        await extensionsShowing(page, { restarts: ['pgvector'] })
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await card(page).getByRole('button', { name: 'Turn on an extension' }).click()
        await expect(dialog(page)).toContainText(
            "pgvector can bring a PostgreSQL update along. If it does, PostgreSQL restarts, and apps can't reach their databases for a few seconds."
        )
        expect(await blockingViolations(page)).toEqual([])
    })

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
        const loaded = page.waitForEvent('load')
        await dialog(page).getByRole('button', { name: 'Turn on pgvector' }).click()
        expect((await sent).postDataJSON()).toEqual({ name: 'vector' })
        await loaded
    })

    test('a deploy that failed for want of one leads to it and back', async ({ page }) => {
        let deploy = ''
        const current = {
            extensions: {
                on: [] as typeof on,
                offered,
                restarts: [] as string[],
                change: null as unknown,
                can_change: true
            }
        }

        await withProps(page, /\/databases\/[\w.-]+(\?.*)?$/, (props) => {
            props.extensions = current.extensions
            props.needed_extension = { name: 'vector', label: 'pgvector', deploy_href: deploy }
        })
        await withProps(page, /\/deployments\/[\w-]+/, (props) => {
            const application = props.application as { href: string; extensions_href: string | null }
            const deployment = props.deployment as Record<string, unknown>

            application.extensions_href = application.href.replace(
                /\/servers\/.*/,
                '/servers/forge-01/databases/ledger_production?deploy=1'
            )
            deployment.missing_extension = { name: 'vector', label: 'pgvector' }
            deployment.failure_reason =
                "It needs pgvector, a PostgreSQL extension that isn't on in ledger_production. Turn it on under Extensions on that database's page, then deploy again."
        })
        await gotoApplication(page, 'bench-01', 'scripted')
        await page.getByTestId('failed-banner').getByRole('link', { name: 'Read the log' }).click()
        await expect(page.getByTestId('failure-reason')).toContainText('It needs pgvector')
        await noSidewaysScroll(page)
        deploy = page.url()
        await main(page).getByRole('link', { name: 'Turn on pgvector' }).locator('visible=true').click()

        await expect(page).toHaveURL(/\/databases\/ledger_production\?deploy=1&extension=vector$/)
        const notice = page.getByTestId('needed-extension')
        await expect(notice).toContainText(
            "The deploy that failed needs pgvector, which isn't on in this database yet."
        )
        await expect(notice).toBeInViewport()
        await noSidewaysScroll(page)

        await page.route('**/databases/*/extensions', (route) => {
            current.extensions.change = { state: 'running', label: 'pgvector', on: true, error: null }

            return route.fulfill({ status: 409, headers: { 'x-inertia-location': page.url() } })
        })
        const sent = page.waitForRequest(
            (request) => request.url().endsWith('/extensions') && request.method() === 'POST'
        )
        await notice.getByRole('button', { name: 'Turn on pgvector' }).click()
        expect((await sent).postDataJSON()).toEqual({ name: 'vector' })
        await expect(notice).toContainText('Turning on pgvector.')
        await expect(notice.getByRole('button')).toHaveCount(0)

        current.extensions = {
            on: [{ name: 'vector', label: 'pgvector', about: null, version: '0.8.1', can_turn_off: true }],
            offered: [],
            restarts: [],
            change: null,
            can_change: true
        }
        await expect(notice).toContainText('pgvector is on. Now run the deploy again.', { timeout: 15_000 })
        await notice.getByRole('link', { name: 'Back to the deploy' }).click()
        await expect(page.getByRole('heading', { level: 1, name: 'Deploying scripted' })).toBeVisible()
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
            await withProps(page, /\/databases\/[\w.-]+$/, (current) => {
                current.extensions = { on, offered, restarts: [], change: null, can_change: true }
                current.needed_extension = { name: 'vector', label: 'pgvector', deploy_href: null }
            })
            await gotoDatabase(page, 'forge-01', 'ledger_production')
            await expect(page.getByTestId('needed-extension')).toBeVisible()
            await expect(card(page)).toBeVisible()
            expect(await blockingViolations(page), `the card in ${theme}`).toEqual([])

            await card(page).getByRole('button', { name: 'Turn on an extension' }).click()
            await expect(dialog(page)).toBeVisible()
            expect(await blockingViolations(page), `the list in ${theme}`).toEqual([])
        })
    }
})
