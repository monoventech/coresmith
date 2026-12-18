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
    main,
    noSidewaysScroll,
    streamFleet,
    test,
    useTheme,
    withProps
} from './support/fixtures'

const none = {
    engine: 'PostgreSQL',
    state: 'off',
    stuck: false,
    plan_note: null,
    places: [],
    left: [],
    can_change: true,
    on: null,
    error: null,
    progress: null,
    size: null,
    behind: null,
    catching_up: false,
    current_until: null,
    down: false,
    address: null,
    switch: null,
    apps: [],
    unlinked: []
}

const following = {
    ...none,
    state: 'following',
    on: { name: 'forge-02', href: '/servers/forge-02' },
    size: '1.2 GB',
    current_until: 'Dec 17, 07:42:11 UTC',
    address: { here: '127.0.0.1:5432', elsewhere: '10.206.0.2:5432' }
}

const places = [
    { id: '01k0000000000000000000000a', name: 'forge-02', reason: null },
    { id: '01k0000000000000000000000b', name: 'web-01', reason: 'It has PostgreSQL databases of its own.' },
    {
        id: '01k0000000000000000000000c',
        name: 'web-02',
        reason: 'It runs Debian 13, and forge-01 runs Ubuntu 24.04. Both need the same.'
    }
]

const card = (page: Page) => page.getByTestId('replica-card')

async function showing(page: Page, replica: Record<string, unknown>) {
    await withProps(page, /\/databases\/[\w.-]+$/, (props) => {
        props.replica = replica
    })
    await gotoDatabase(page, 'forge-01', 'ledger_production')
}

async function sent(page: Page, path: RegExp, act: () => Promise<void>): Promise<string> {
    const asked = page.waitForRequest((request) => path.test(request.url()) && request.method() !== 'GET')
    const loaded = page.waitForEvent('load')
    await page.route(path, (route) =>
        route.request().method() === 'GET'
            ? route.fallback()
            : route.fulfill({ status: 409, headers: { 'x-inertia-location': page.url() } })
    )
    await act()
    const body = (await asked).postData() ?? ''
    await loaded

    return body
}

test.describe('A replica on another server', () => {
    test('adding one shows which servers can keep it and why the others cannot', async ({ page }) => {
        await showing(page, { ...none, places })
        await expect(card(page)).toContainText('A second server that keeps a live copy of every PostgreSQL database')
        await card(page).getByRole('button', { name: 'Add a replica' }).click()

        await expect(dialog(page).getByRole('radio', { name: 'forge-02' })).toBeChecked()
        await expect(dialog(page).getByRole('radio', { name: 'web-01' })).toBeDisabled()
        await expect(dialog(page)).toContainText('It has PostgreSQL databases of its own.')
        await expect(dialog(page)).toContainText('It runs Debian 13, and forge-01 runs Ubuntu 24.04.')

        const body = await sent(page, /\/replica$/, () =>
            dialog(page).getByRole('button', { name: 'Copy to forge-02' }).click()
        )
        expect(body).toContain(places[0].id)
    })

    test('with no server that can keep it, the way on is to add one', async ({ page }) => {
        await showing(page, none)
        await card(page).getByRole('button', { name: 'Add a replica' }).click()
        await expect(dialog(page)).toContainText("forge-01 is this team's only server. Add another one first.")
        await expect(dialog(page).getByRole('link', { name: 'Add a server' })).toBeVisible()
    })

    test('it keeps up while the rest of the page refreshes all the time', async ({ page }) => {
        const current: { replica: Record<string, unknown> } = {
            replica: { ...following, apps: [{ name: 'atlas', href: '#atlas', error: 'It did not start.' }] }
        }
        const fleet = await streamFleet(page, (props) => {
            if ('replica' in props) {
                props.replica = current.replica
            }
        })
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await fleet.subscribed()
        await expect(page.getByTestId('replica-apps')).toContainText('atlas still has the old address.')

        current.replica = following
        const busy = setInterval(() => fleet.changed(), 900)
        await expect(page.getByTestId('replica-apps'))
            .toHaveCount(0, { timeout: 15_000 })
            .finally(() => clearInterval(busy))
    })

    test('an old copy on a server that is away is said to go once it answers', async ({ page }) => {
        await showing(page, { ...none, places, left: ['forge-02'] })
        await expect(page.getByTestId('replica-left')).toHaveText(
            'forge-02 still has an old copy. Coresmith clears it once that server answers.'
        )
        await expect(card(page).getByRole('button', { name: 'Add a replica' })).toBeEnabled()
    })

    test('a copy on its way says how far it is', async ({ page }) => {
        await showing(page, { ...following, state: 'copying', progress: 42, address: null })
        await expect(card(page)).toContainText('Copying 1.2 GB to forge-02. forge-01 keeps working meanwhile.')
        await expect(card(page).getByRole('progressbar', { name: 'Copied so far' })).toBeVisible()
        await expect(card(page)).toContainText('42%')

        await card(page).getByRole('button', { name: 'Stop copying' }).click()
        await expect(dialog(page).getByRole('heading')).toHaveText('Stop copying?')
        await sent(page, /\/replica$/, () => dialog(page).getByRole('button', { name: 'Stop and remove it' }).click())
    })

    test('one that follows can be read from, switched to and removed', async ({ page }) => {
        await showing(page, following)
        await expect(page.getByTestId('replica-state')).toContainText('forge-02 has every change.')
        await expect(page.getByTestId('replica-address')).toContainText('10.206.0.2:5432')

        await card(page).getByRole('button', { name: 'Switch to forge-02' }).click()
        await expect(dialog(page)).toContainText('forge-02 takes over with every change')
        const body = await sent(page, /\/replica\/switch$/, () =>
            dialog(page).getByRole('button', { name: 'Switch to forge-02' }).click()
        )
        expect(body).toContain('"without":false')
    })

    test('when its server is gone, the page offers the switch and says what may be missing', async ({ page }) => {
        await showing(page, { ...following, down: true })
        const notice = page.getByTestId('replica-down')
        await expect(notice).toContainText(
            "forge-01 isn't answering. forge-02 has every change up to Dec 17, 07:42:11 UTC."
        )
        await notice.getByRole('button', { name: 'Switch to forge-02' }).click()
        await expect(dialog(page).getByRole('heading')).toHaveText('Switch to forge-02 without forge-01?')
        await expect(dialog(page)).toContainText("Anything saved on forge-01 after that isn't there.")
        const body = await sent(page, /\/replica\/switch$/, () =>
            dialog(page).getByRole('button', { name: 'Switch to forge-02' }).click()
        )
        expect(body).toContain('"without":true')
    })

    test('a switch says what it is doing, and what came of it', async ({ page }) => {
        await showing(page, {
            ...following,
            state: 'switching',
            address: null,
            switch: { step: 'stopping', error: null, when: null, from: 'forge-01' }
        })
        await expect(page.getByTestId('replica-switching')).toContainText(
            'Switching to forge-02. Stopping PostgreSQL on forge-01.'
        )

        await showing(page, {
            ...following,
            switch: {
                step: null,
                error: "The replica on forge-02 didn't get the last changes within a minute, so nothing changed.",
                when: 'now',
                from: 'forge-01'
            }
        })
        await expect(page.getByTestId('replica-not-switched')).toContainText(
            "The switch didn't go through. The replica on forge-02 didn't get the last changes"
        )

        await showing(page, {
            ...following,
            on: { name: 'forge-02', href: null },
            apps: [
                { name: 'storefront', href: '/servers/forge-01/apps/storefront', error: null },
                { name: 'atlas', href: '/servers/forge-01/apps/atlas', error: 'web-01 is out of reach.' }
            ]
        })
        await expect(page.getByTestId('replica-apps')).toContainText(
            'atlas still has the old address. web-01 is out of reach.'
        )
        await sent(page, /\/replica\/apps$/, () =>
            page.getByTestId('replica-apps').getByRole('button', { name: 'Try again' }).click()
        )
    })

    test('one that broke says why, with a way to try again or remove it', async ({ page }) => {
        await showing(page, {
            ...following,
            state: 'failed',
            address: null,
            error: 'The replica needs 12 GB free on forge-02, and 3 GB is free below the 85% where Coresmith stops.'
        })
        await expect(card(page)).toContainText('The replica needs 12 GB free on forge-02')
        await sent(page, /\/replica\/again$/, () => card(page).getByRole('button', { name: 'Try again' }).click())
        await showing(page, following)
        await card(page).getByRole('button', { name: 'Remove' }).click()
        await expect(dialog(page)).toContainText('Coresmith deletes the copy and PostgreSQL from forge-02')
        await sent(page, /\/replica$/, () => dialog(page).getByRole('button', { name: 'Remove the replica' }).click())
    })

    test('MariaDB restarts once before the copy, and the dialog and the card say so', async ({ page }) => {
        await showing(page, { ...none, engine: 'MariaDB', restarts: true, places })
        await expect(card(page)).toContainText('a live copy of every MariaDB database')
        await card(page).getByRole('button', { name: 'Add a replica' }).click()
        await expect(dialog(page)).toContainText(
            "MariaDB on forge-01 restarts once first, so apps can't reach it for a few seconds."
        )
        await expect(dialog(page)).not.toContainText('keeps working meanwhile')

        await showing(page, { ...following, engine: 'MariaDB', state: 'starting', restarts: true, address: null })
        await expect(card(page)).toContainText(
            "Getting forge-02 ready. MariaDB on forge-01 restarts once, so apps can't reach it for a few seconds."
        )
        await showing(page, {
            ...following,
            engine: 'MariaDB',
            state: 'copying',
            restarts: true,
            progress: 10,
            address: null
        })
        await expect(card(page)).toContainText('Copying 1.2 GB to forge-02. forge-01 keeps working meanwhile.')
    })

    test('a server that holds replicas says whose they are, and sends a new database of that kind there', async ({
        page
    }) => {
        const holding = (type: string, engine: string, server: string) => ({
            type,
            engine,
            server,
            href: `/servers/${server}/databases`,
            create_href: `/servers/${server}/databases/create`
        })
        await withProps(page, /\/databases(\/create)?$/, (props) => {
            props.holds = [holding('mysql', 'MySQL', 'db-02'), holding('postgresql', 'PostgreSQL', 'db-01')]
        })
        await gotoServerTab(page, 'forge-01', 'Databases')
        await expect(page.getByTestId('holds-replica')).toHaveText([
            'This server holds the replica of MySQL on db-02. Its databases are listed there.',
            'This server holds the replica of PostgreSQL on db-01. Its databases are listed there.'
        ])
        await expect(page.getByTestId('holds-replica').last().getByRole('link', { name: 'db-01' })).toHaveAttribute(
            'href',
            /\/servers\/db-01\/databases$/
        )
        expect(await blockingViolations(page)).toEqual([])
        await noSidewaysScroll(page)

        await page.getByRole('link', { name: 'Create a database' }).click()

        for (const [engine, name, server] of [
            ['postgresql', 'PostgreSQL', 'db-01'],
            ['mysql', 'MySQL', 'db-02']
        ]) {
            await page.getByLabel('Engine').selectOption(engine)
            await expect(page.getByTestId('replica-here')).toContainText(
                `forge-01 holds the replica of ${name} on ${server}.`
            )
            await expect(page.getByRole('link', { name: `Create it on ${server}` })).toHaveAttribute(
                'href',
                new RegExp(`/servers/${server}/databases/create$`)
            )
            await expect(page.getByRole('button', { name: 'Create the database' })).toBeDisabled()
        }

        expect(await blockingViolations(page)).toEqual([])
        await noSidewaysScroll(page)

        await page.getByLabel('Engine').selectOption('redis')
        await expect(page.getByTestId('replica-here')).toHaveCount(0)
        await expect(page.getByRole('button', { name: 'Create the database' })).toBeEnabled()
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the card, its notices and its dialogs have no serious or critical violations in ${theme}`, async ({
            page
        }) => {
            await useTheme(page, theme)
            await showing(page, { ...none, places })
            await card(page).getByRole('button', { name: 'Add a replica' }).click()
            await expect(dialog(page)).toBeVisible()
            expect(await blockingViolations(page)).toEqual([])

            await showing(page, { ...following, down: true })
            expect(await blockingViolations(page)).toEqual([])
            await noSidewaysScroll(page)
            await expect(main(page)).toBeVisible()
        })
    }
})
