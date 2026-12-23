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
const minute = (ago: number) => new Date(Date.now() - ago * 60_000).toISOString().slice(0, 16)
const NEWEST = `${minute(3)}:32`
const card = (page: Page) => page.getByTestId('history-card')
const dialog = (page: Page) => page.getByRole('dialog')

const ON = {
    engine: 'PostgreSQL',
    restarts: true,
    state: 'on',
    error: null,
    plan_note: null,
    needs_bucket: false,
    windows: [{ from: `${minute(4 * 1440)}:00`, until: NEWEST }],
    starting_up: false,
    room: '3.1 GB',
    can_change: true,
    can_turn_off: true,
    can_go_back: true,
    places: [{ id: '01k0000000000000000000000a', name: 'forge-01', reason: null }]
}
const OTHER = '01k0000000000000000000000b'
const OFF = { ...ON, state: 'off', windows: [], room: null, can_turn_off: false, can_go_back: false }

async function showing(page: Page, history: Record<string, unknown> | null) {
    const current = { history }
    await withProps(page, PAGE, (props) => {
        const home = (props.server as { id: string } | undefined)?.id
        const places = (current.history?.places as Record<string, unknown>[] | undefined) ?? []

        props.history =
            current.history && home
                ? { ...current.history, places: places.map((place, at) => (at === 0 ? { ...place, id: home } : place)) }
                : current.history
    })
    await gotoDatabase(page, 'forge-01', 'ledger_production')

    return current
}

test.describe('going back in time', () => {
    test('turning it on says what happens first, then the card follows along', async ({ page }) => {
        const current = await showing(page, OFF)

        await expect(card(page)).toContainText(
            'Make a new database as ledger_production was at any minute of the last 7 days'
        )
        await card(page).getByRole('button', { name: 'Turn on' }).click()
        await expect(dialog(page)).toContainText('It covers every PostgreSQL database on forge-01.')
        await expect(dialog(page)).toContainText(
            "PostgreSQL restarts once now, so apps can't reach it for a few seconds."
        )

        await page.route('**/history', (route) => {
            current.history = { ...ON, state: 'starting', windows: [], room: null, can_go_back: false }

            return route.fulfill({ status: 409, headers: { 'x-inertia-location': page.url() } })
        })
        const sent = page.waitForRequest((request) => request.url().endsWith('/history') && request.method() === 'POST')
        const loaded = page.waitForEvent('load')
        await dialog(page).getByRole('button', { name: 'Turn it on' }).click()
        await sent
        await loaded
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await expect(card(page).getByRole('status')).toHaveText('Turning it on. PostgreSQL on forge-01 restarts once.')
    })

    test('on MySQL it names MySQL and promises no restart, and MariaDB says it restarts', async ({ page }) => {
        const current = await showing(page, { ...OFF, engine: 'MySQL', restarts: false })
        await expect(card(page)).toContainText(
            "Coresmith keeps every change to forge-01's MySQL databases in your bucket."
        )
        await card(page).getByRole('button', { name: 'Turn on' }).click()
        await expect(dialog(page)).toContainText('It covers every MySQL database on forge-01.')
        await expect(dialog(page)).toContainText('keeps 7 days of them. Nothing restarts.')

        current.history = {
            ...ON,
            engine: 'MySQL',
            restarts: false,
            state: 'starting',
            windows: [],
            can_go_back: false
        }
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await expect(card(page).getByRole('status')).toHaveText('Turning it on.')

        current.history = { ...ON, engine: 'MariaDB', state: 'starting', windows: [], can_go_back: false }
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await expect(card(page).getByRole('status')).toHaveText('Turning it on. MariaDB on forge-01 restarts once.')
    })

    test('the card waits for the first full copy and then offers its minutes by itself', async ({ page }) => {
        const current = await showing(page, { ...ON, windows: [], starting_up: true, room: null, can_go_back: false })
        await expect(card(page).getByTestId('history-first')).toContainText(
            "Copying forge-01's PostgreSQL databases to your bucket."
        )

        current.history = { ...ON, windows: [], room: '1 GB', can_go_back: false }
        await expect(card(page).getByTestId('history-first')).toContainText(
            'Coresmith keeps every change to ledger_production.',
            { timeout: 15_000 }
        )

        current.history = ON
        await expect(card(page).getByTestId('history-window')).toContainText(
            'Coresmith can make ledger_production as it was at any minute from',
            { timeout: 15_000 }
        )
        await expect(card(page).getByLabel('Moment, in UTC')).toBeVisible()
    })

    test('a quick pick fills in the moment, and the database is made from it', async ({ page }) => {
        await showing(page, ON)
        const moment = card(page).getByLabel('Moment, in UTC')
        const make = card(page).getByRole('button', { name: 'Make a database as it was' })

        await expect(make).toBeDisabled()
        await card(page).getByRole('button', { name: 'An hour ago' }).click()
        await expect(moment).not.toHaveValue('')
        const value = await moment.inputValue()
        await expect(card(page)).toContainText('While it works, forge-01 needs 3.1 GB of free disk.')

        await page.route('**/back', (route) =>
            route.fulfill({ status: 409, headers: { 'x-inertia-location': page.url() } })
        )
        const asked = page.waitForRequest((request) => request.url().endsWith('/back') && request.method() === 'POST')
        const loaded = page.waitForEvent('load')
        await make.click()
        expect((await asked).postDataJSON()).toMatchObject({
            moment: `${value.slice(0, 16)}:00`,
            on: expect.stringMatching(/^\w{26}$/)
        })
        await loaded
    })

    test('the newest moment it has is one click away, to the second', async ({ page }) => {
        await showing(page, ON)
        const asked = page.waitForRequest((request) => request.url().endsWith('/back') && request.method() === 'POST')

        await card(page).getByRole('button', { name: 'The newest moment' }).click()
        expect(await card(page).getByLabel('Moment, in UTC').inputValue()).toContain(NEWEST)
        await page.route('**/back', (route) => route.abort())
        await card(page).getByRole('button', { name: 'Make a database as it was' }).click()
        expect((await asked).postDataJSON()).toMatchObject({ moment: NEWEST })
    })

    test('a minute it never kept is refused before anything is sent', async ({ page }) => {
        await showing(page, ON)
        await card(page)
            .getByLabel('Moment, in UTC')
            .fill(minute(9 * 1440))
        await card(page).getByRole('button', { name: 'Make a database as it was' }).click()

        await expect(card(page).getByRole('alert')).toContainText('Pick a minute from')
        await expect(card(page).getByLabel('Moment, in UTC')).toHaveAttribute('aria-invalid', 'true')
        await expect(page).toHaveURL(/ledger_production$/)
    })

    test('a hole in what was kept is listed, and trouble is named', async ({ page }) => {
        await showing(page, {
            ...ON,
            error: "The bucket refused PostgreSQL's changes with 403. Check its keys and permissions in Settings, Team.",
            windows: [
                { from: '2026-12-09T02:41:00', until: '2026-12-12T14:02:08' },
                { from: '2026-12-12T14:31:00', until: '2026-12-16T11:58:55' }
            ]
        })

        await expect(card(page).getByRole('alert')).toHaveText(
            "The bucket refused PostgreSQL's changes with 403. Check its keys and permissions in Settings, Team."
        )
        await expect(card(page).getByRole('listitem')).toHaveText([
            'Dec 9, 02:41 to Dec 12, 14:02',
            'Dec 12, 14:31 to Dec 16, 11:58'
        ])
        await noSidewaysScroll(page)

        await card(page).getByLabel('Moment, in UTC').fill('2026-12-12T14:15')
        await card(page).getByRole('button', { name: 'Make a database as it was' }).click()
        await expect(
            card(page).getByText('Coresmith has no changes from that minute. Pick one within the times above.')
        ).toBeVisible()
    })

    test('without a bucket or the plan, the card says what it needs and offers nothing else', async ({ page }) => {
        const current = await showing(page, { ...OFF, needs_bucket: true })
        await expect(card(page).getByTestId('history-bucket')).toContainText('It needs a bucket.')
        await expect(card(page).getByRole('link', { name: 'Connect one in Settings, Team' })).toHaveAttribute(
            'href',
            /\/settings\/team$/
        )
        await expect(card(page).getByRole('button')).toHaveCount(0)

        current.history = { ...OFF, plan_note: 'Going back in time is part of Business.' }
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await expect(card(page).getByTestId('plan-note')).toContainText('Going back in time is part of Business.')
        await expect(card(page).getByRole('button')).toHaveCount(0)
    })

    test('when turning it off failed, the card says so and offers it again', async ({ page }) => {
        const current = await showing(page, {
            ...OFF,
            state: 'failed',
            can_turn_off: true,
            error: "Coresmith couldn't turn this off everywhere. Check the server is online, then turn it off again."
        })

        await expect(card(page).getByRole('alert')).toContainText("Coresmith couldn't turn this off everywhere.")
        await expect(card(page).getByRole('button', { name: 'Turn on' })).toBeVisible()
        await card(page).getByRole('button', { name: 'Turn off' }).click()
        await expect(dialog(page)).toContainText('Turn off going back in time?')
        await dialog(page).getByRole('button', { name: 'Cancel' }).click()

        current.history = { ...OFF, state: 'failed', error: "PostgreSQL on forge-01 couldn't restart." }
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await expect(card(page).getByRole('alert')).toContainText("PostgreSQL on forge-01 couldn't restart.")
        await expect(card(page).getByRole('button')).toHaveText(['Turn on'])
    })

    test('turning it off says what is deleted', async ({ page }) => {
        await showing(page, ON)
        await card(page).getByRole('button', { name: 'Turn off' }).click()
        await expect(dialog(page)).toContainText('deletes these copies from your bucket. Your other backups carry on.')
        await dialog(page).getByRole('button', { name: 'Cancel' }).click()
        await expect(dialog(page)).toHaveCount(0)
    })

    test('with the server gone, a moment is made again on another one', async ({ page }) => {
        await showing(page, {
            ...ON,
            places: [
                { id: '01k0000000000000000000000a', name: 'forge-01', reason: "isn't answering" },
                { id: OTHER, name: 'forge-02', reason: null }
            ]
        })
        await expect(card(page).getByLabel('Make it on')).toHaveValue(OTHER)
        await expect(card(page)).toContainText(
            'While it works, forge-02 needs 3.1 GB of free disk and holds a copy of every PostgreSQL database on forge-01.'
        )
        expect(await blockingViolations(page)).toEqual([])
        await noSidewaysScroll(page)

        const asked = page.waitForRequest((request) => /\/back$/.test(request.url()) && request.method() === 'POST')
        await card(page).getByRole('button', { name: 'Make a database as it was' }).click()
        expect((await asked).postDataJSON()).toMatchObject({ on: OTHER, moment: NEWEST })
    })

    test('the servers to pick from show up once the first copy is there', async ({ page }) => {
        const current = await showing(page, {
            ...ON,
            windows: [],
            starting_up: true,
            room: null,
            can_go_back: false,
            places: []
        })
        await expect(page.getByTestId('history-first')).toBeVisible()

        current.history = { ...ON, places: [...ON.places, { id: OTHER, name: 'forge-02', reason: null }] }
        await expect(card(page).getByLabel('Make it on')).toHaveValue(/^\w{26}$/, { timeout: 15_000 })
        await expect(card(page).getByLabel('Make it on').locator('option:checked')).toHaveText('forge-01')
    })

    test('a team with one server reads why that one cannot do it', async ({ page }) => {
        await showing(page, {
            ...ON,
            places: [{ id: OTHER, name: 'forge-01', reason: 'is having its PostgreSQL changed' }]
        })
        await card(page).getByRole('button', { name: 'An hour ago' }).click()
        await expect(card(page).getByRole('status')).toHaveText('forge-01 is having its PostgreSQL changed.')
        await expect(card(page).getByLabel('Make it on')).toHaveCount(0)
        await expect(card(page).getByRole('button', { name: 'Make a database as it was' })).toBeDisabled()
        expect(await blockingViolations(page)).toEqual([])
    })

    test('a database made from a moment says so while it fills and once it has', async ({ page }) => {
        const state = {
            restore: {
                state: 'running',
                when: 'Dec 16, 11:20',
                step: 'rebuilding',
                error: null,
                copy_of: 'ledger_production',
                apps: [],
                back: true,
                import: null
            } as Record<string, unknown>
        }
        await withProps(page, PAGE, (props) => {
            props.restore = state.restore
        })
        await gotoDatabase(page, 'forge-01', 'atlas_production')
        const status = page.getByTestId('restore-status')
        await expect(status).toContainText('Making atlas_production as ledger_production was at Dec 16, 11:20 UTC.')
        await expect(status).toContainText('Rebuilding that moment from the copies in your bucket.')

        state.restore = { ...state.restore, state: 'done', step: null }
        await expect(status).toContainText('atlas_production holds ledger_production as it was at Dec 16, 11:20 UTC.', {
            timeout: 10_000
        })
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the card has no serious or critical violations in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await showing(page, ON)
            await card(page).getByRole('button', { name: 'An hour ago' }).click()
            expect(await blockingViolations(page), `the card in ${theme}`).toEqual([])

            await card(page).getByRole('button', { name: 'Turn off' }).click()
            await dialog(page).evaluate((element) =>
                Promise.all(element.getAnimations({ subtree: true }).map((each) => each.finished))
            )
            expect(await blockingViolations(page), `the dialog in ${theme}`).toEqual([])
        })
    }
})
