import type { Locator, Page } from '@playwright/test'
import {
    asNarrowed,
    asPartlyShared,
    blockingViolations,
    expect,
    gotoServer,
    isMobile,
    main,
    nav,
    runCommand,
    streamFleet,
    test,
    toast,
    useTheme,
    withInertia
} from './support/fixtures'

function explorer(page: Page): Locator {
    return page.getByRole('navigation', { name: 'Explorer' })
}

async function showAll(group: Locator) {
    await expect(group).toBeVisible()

    const more = group.getByRole('button', { name: /^Show \d+ more$/ })

    if ((await more.count()) > 0) {
        await more.click()
    }
}

function trail(page: Page): Locator {
    return page.getByRole('navigation', { name: 'Breadcrumb' })
}

type CrowdApp = { name: string }

function crowdProjects(body: { props: Record<string, unknown> }) {
    const props = body.props.explorer as { projects: unknown[]; unfiled: CrowdApp[] } | undefined

    if (!props) {
        return
    }

    const ledger = props.unfiled.find((app) => app.name === 'ledger')

    props.unfiled = props.unfiled.filter((app) => app !== ledger)
    props.projects = Array.from({ length: 24 }, (_, index) => {
        const name = `client-${String(index + 1).padStart(2, '0')}`
        const apps = ['web', 'api'].map((part) => ({
            id: `${name}-${part}`,
            name: `${name}-${part}`,
            tags: [],
            href: `/crowd/${name}/${part}`,
            state: { key: 'live', label: 'Live', tone: 'success' },
            alert: null,
            server: 'forge-01'
        }))

        return {
            id: name,
            name,
            href: `/crowd/${name}`,
            deploying: false,
            apps: index === 2 && ledger ? [...apps, ledger] : apps,
            databases: []
        }
    })
}

const PUSHED = {
    id: 'pushed',
    name: 'pushed-01',
    href: '/dashboard',
    state: { key: 'healthy', label: 'Healthy', tone: 'success' },
    note: '0 apps'
}

async function failSecondFleetSubscription(page: Page) {
    await page.addInitScript(() => {
        type Subscription = { bind: (event: string, ...rest: unknown[]) => unknown }
        type PusherClass = { prototype: { subscribe: (this: unknown, name: string) => Subscription } }
        let pusher: PusherClass | undefined

        Object.defineProperty(window, 'Pusher', {
            configurable: true,
            get: () => pusher,
            set(value: PusherClass) {
                const subscribe = value.prototype.subscribe

                value.prototype.subscribe = function (this: unknown, name: string) {
                    const subscription = subscribe.call(this, name)
                    const bind = subscription.bind.bind(subscription)
                    let binds = 0

                    subscription.bind = (event, ...rest) => {
                        if (event === 'fleet.changed' && ++binds > 1) {
                            throw new Error('This subscription failed')
                        }

                        return bind(event, ...rest)
                    }

                    return subscription
                }
                pusher = value
            }
        })
    })
}

test.describe('the explorer', () => {
    test.skip(
        ({ isMobile }) => isMobile,
        'The rail and explorer start at 640px; phones use the bottom tabs and the fleet lists'
    )

    test('it lists projects with their apps and tags, the other apps and the servers', async ({ page }) => {
        await page.goto('/dashboard')

        const atlas = explorer(page).getByTestId('explorer-project').filter({ hasText: 'Atlas' })

        await expect(atlas.getByRole('link', { name: /^Atlas, / })).toBeVisible()
        await expect(atlas.getByRole('link', { name: /^atlas, production,/ })).toBeVisible()
        await expect(atlas.getByRole('link', { name: /^atlas-staging, Deploying on forge-02, staging/ })).toBeVisible()
        await expect(atlas.getByRole('link', { name: /^atlas_production,/ })).toBeVisible()
        await expect(atlas.getByRole('link', { name: /^atlas, production,/ }).getByTestId('app-tags')).toHaveText(
            'production'
        )

        const others = explorer(page).getByTestId('explorer-apps')

        await showAll(others)

        for (const name of ['ledger', 'relay', 'warehouse']) {
            await expect(others.getByRole('link', { name: new RegExp(`^${name},`) })).toBeVisible()
        }

        const servers = explorer(page).getByTestId('explorer-servers')

        for (const name of ['forge-01', 'forge-02', 'anvil-01', 'outpost-01']) {
            await expect(servers.getByRole('link', { name: new RegExp(`^${name},`) })).toBeVisible()
        }
    })

    test('app rows show their tags and never the server, which the tooltip names, and sections fold', async ({
        page
    }) => {
        await page.goto('/dashboard')

        const others = explorer(page).getByTestId('explorer-apps')
        const ledger = others.getByRole('link', { name: /^ledger,/ })

        await showAll(others)
        await expect(ledger).not.toContainText('forge-01')
        await expect(ledger).toHaveAttribute('title', /on forge-01$/)

        await others.getByRole('button', { name: 'Apps' }).click()

        await expect(others.getByRole('button', { name: 'Apps' })).toHaveAttribute('aria-expanded', 'false')
        await expect(ledger).toHaveCount(0)

        await page.reload()
        await expect(
            explorer(page)
                .getByTestId('explorer-apps')
                .getByRole('link', { name: /^ledger,/ })
        ).toHaveCount(0)

        await explorer(page).getByTestId('explorer-apps').getByRole('button', { name: 'Apps' }).click()
        await showAll(explorer(page).getByTestId('explorer-apps'))
        await expect(
            explorer(page)
                .getByTestId('explorer-apps')
                .getByRole('link', { name: /^ledger,/ })
        ).toBeVisible()
    })

    test('an app opens from it and is marked as the current page', async ({ page }) => {
        await page.goto('/dashboard')
        await showAll(explorer(page).getByTestId('explorer-apps'))

        await explorer(page)
            .getByRole('link', { name: /^ledger,/ })
            .click()

        await page.waitForURL(/\/servers\/[^/]+\/applications\/[^/]+$/)
        await expect(page.getByRole('heading', { level: 1, name: 'ledger' })).toBeVisible()
        await expect(explorer(page).getByRole('link', { name: /^ledger,/ })).toHaveAttribute('aria-current', 'page')
    })

    test('a long list scrolls inside it and never stretches the page', async ({ page }) => {
        await page.goto('/dashboard')
        const apps = explorer(page).getByRole('button', { name: /^Show \d+ more$/ })

        while ((await apps.count()) > 0) {
            await apps.first().click()
        }

        await expect
            .poll(() =>
                page.evaluate(() => document.documentElement.scrollHeight - document.documentElement.clientHeight)
            )
            .toBe(0)
    })

    test('folding a project is remembered across a reload', async ({ page }) => {
        await page.goto('/dashboard')

        const fold = explorer(page).getByRole('button', { name: 'Atlas', exact: true })

        await expect(fold).toHaveAttribute('aria-expanded', 'true')
        await fold.click()
        await expect(fold).toHaveAttribute('aria-expanded', 'false')
        await expect(explorer(page).getByRole('link', { name: /^atlas,/ })).toBeHidden()

        await page.reload()
        await expect(explorer(page).getByRole('button', { name: 'Atlas', exact: true })).toHaveAttribute(
            'aria-expanded',
            'false'
        )
        await expect(explorer(page).getByRole('link', { name: /^atlas,/ })).toBeHidden()
    })

    test('hiding it is remembered, and the top bar brings it back', async ({ page }) => {
        await page.goto('/dashboard')

        await explorer(page).getByRole('button', { name: 'Hide the explorer' }).click()
        await expect(explorer(page)).toBeHidden()

        await page.reload()
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible()
        await expect(explorer(page)).toBeHidden()

        await page.getByRole('button', { name: 'Show the explorer' }).click()
        await expect(explorer(page)).toBeVisible()
    })

    test('below 1280 pixels it opens over the page and closes when you go somewhere', async ({ page }) => {
        await page.setViewportSize({ width: 1024, height: 768 })
        await page.goto('/dashboard')

        await expect(page.getByRole('heading', { level: 1 })).toBeVisible()
        await expect(explorer(page)).toBeHidden()

        await page.getByRole('button', { name: 'Show the explorer' }).click()
        await expect(explorer(page)).toBeVisible()
        await showAll(explorer(page).getByTestId('explorer-apps'))
        await explorer(page)
            .getByRole('link', { name: /^ledger,/ })
            .click()
        await page.waitForURL(/\/applications\/[^/]+$/)
        await expect(explorer(page)).toBeHidden()

        await page.getByRole('button', { name: 'Show the explorer' }).click()
        await expect(explorer(page)).toBeVisible()
        await page.keyboard.press('Escape')
        await expect(explorer(page)).toBeHidden()
    })

    test('on a touch screen every control in the explorer is at least 44 pixels tall', async ({
        browser
    }, testInfo) => {
        const context = await browser.newContext({
            storageState: 'tests/E2E/.auth/user.json',
            baseURL: testInfo.project.use.baseURL,
            viewport: { width: 1024, height: 768 },
            hasTouch: true,
            isMobile: true
        })
        const page = await context.newPage()

        await page.goto('/dashboard')
        await page.getByRole('button', { name: 'Show the explorer' }).click()
        await expect(explorer(page)).toBeVisible()

        const heights = await explorer(page)
            .locator('a, button')
            .evaluateAll((controls) =>
                controls
                    .filter((control) => control.getClientRects().length > 0)
                    .map((control) => Math.round(control.getBoundingClientRect().height))
            )

        expect(heights.length).toBeGreaterThan(10)
        expect(Math.min(...heights)).toBeGreaterThanOrEqual(44)
        await context.close()
    })

    test('with a mouse the explorer keeps its compact rows', async ({ page }, testInfo) => {
        test.skip(
            isMobile(testInfo),
            'Phones show the bottom tabs instead of the explorer, as the phone prototype does'
        )

        await page.goto('/dashboard')
        await showAll(explorer(page).getByTestId('explorer-apps'))

        const row = explorer(page).getByRole('link', { name: /^ledger,/ })

        await expect(row).toBeVisible()
        expect(Math.round((await row.boundingBox())?.height ?? 0)).toBe(30)
    })

    test('one field finds things, and with nothing found Enter searches everything for what you typed', async ({
        page
    }) => {
        await page.goto('/dashboard')

        await expect(explorer(page).getByRole('searchbox')).toHaveCount(1)
        await expect(explorer(page).getByRole('button', { name: 'Search everything' })).toHaveCount(0)

        const field = explorer(page).getByRole('searchbox', { name: 'Find an app, server or project' })

        await field.fill('nothing-is-called-this')
        await field.press('Enter')

        const palette = page.getByRole('dialog', { name: 'Command palette' })
        const search = palette.getByRole('combobox', { name: 'Search commands' })

        await expect(palette).toBeVisible()
        await expect(search).toBeFocused()
        await expect(search).toHaveValue('nothing-is-called-this')
    })

    test('typing narrows the explorer to the names that match, and Enter opens the first', async ({ page }) => {
        await page.goto('/dashboard')

        const filter = explorer(page).getByRole('searchbox', { name: 'Find an app, server or project' })
        const results = explorer(page).getByTestId('explorer-results')

        await filter.fill('ledg')

        await expect(explorer(page).getByTestId('explorer-lists')).toBeHidden()
        await expect(results).toContainText('1 match. Enter opens it.')
        await expect(results.getByRole('link')).toHaveCount(1)
        await expect(results.getByRole('link')).toContainText('ledger')
        await expect(results.getByRole('link')).toContainText('app · forge-01')
        await expect(results.locator('mark')).toHaveText('ledg')

        await filter.press('Enter')

        await expect(page.getByRole('heading', { level: 1, name: 'ledger' })).toBeVisible()
        await expect(results.getByRole('link')).toHaveAttribute('aria-current', 'page')
    })

    test('the arrows move through the matches, and Escape goes back to the filter and clears it', async ({ page }) => {
        await page.goto('/dashboard')

        const filter = explorer(page).getByRole('searchbox', { name: 'Find an app, server or project' })
        const matches = explorer(page).getByTestId('explorer-results').getByRole('link')

        await filter.fill('forge-0')
        await expect(explorer(page).getByTestId('explorer-results')).toContainText(
            '2 matches. Enter opens the first, ↓ moves down.'
        )
        await expect(matches).toHaveCount(2)

        await filter.press('ArrowDown')
        await expect(matches.nth(0)).toBeFocused()
        await page.keyboard.press('ArrowDown')
        await expect(matches.nth(1)).toBeFocused()
        await page.keyboard.press('ArrowUp')
        await expect(matches.nth(0)).toBeFocused()

        await page.keyboard.press('Escape')
        await expect(filter).toBeFocused()
        await page.keyboard.press('Escape')
        await expect(filter).toHaveValue('')
        await expect(explorer(page).getByTestId('explorer-lists')).toBeVisible()
    })

    test('a filter that matches nothing says so and offers the search', async ({ page }) => {
        await page.goto('/dashboard')

        await explorer(page)
            .getByRole('searchbox', { name: 'Find an app, server or project' })
            .fill('nothing-is-called-this')

        const results = explorer(page).getByTestId('explorer-results')

        await expect(results).toContainText('Nothing matches “nothing-is-called-this”. Enter searches everything.')
        await expect(results.getByRole('link')).toHaveCount(0)
        await results.getByRole('button', { name: 'Search everything' }).click()
        await expect(page.getByRole('dialog', { name: 'Command palette' })).toBeVisible()
    })

    test('an app pinned from its page sits at the top of the explorer until it is unpinned', async ({ page }) => {
        await page.goto('/dashboard')
        await expect(explorer(page).getByTestId('explorer-pinned')).toHaveCount(0)
        await showAll(explorer(page).getByTestId('explorer-apps'))

        await explorer(page)
            .getByTestId('explorer-apps')
            .getByRole('link', { name: /^ledger,/ })
            .click()
        await expect(page.getByRole('heading', { level: 1, name: 'ledger' })).toBeVisible()

        const pin = page.getByRole('button', { name: 'Pin to the explorer' })

        await expect(pin).toHaveAttribute('aria-pressed', 'false')
        await pin.click()
        await expect(pin).toHaveAttribute('aria-pressed', 'true')

        const pinned = explorer(page).getByTestId('explorer-pinned')

        await expect(pinned.getByRole('link', { name: /^ledger,/ })).toHaveAttribute('aria-current', 'page')
        await expect(pinned.getByTestId('explorer-count')).toHaveText('1')

        await page.reload()
        await expect(
            explorer(page)
                .getByTestId('explorer-pinned')
                .getByRole('link', { name: /^ledger,/ })
        ).toBeVisible()

        await page.getByRole('button', { name: 'Pin to the explorer' }).click()
        await expect(explorer(page).getByTestId('explorer-pinned')).toHaveCount(0)
    })

    test('rows that are not live say so in a word, and each section counts its rows', async ({ page }) => {
        await page.goto('/dashboard')

        const staging = explorer(page)
            .getByTestId('explorer-project')
            .filter({ hasText: 'Atlas' })
            .getByRole('link', { name: /^atlas-staging, Deploying on forge-02, staging/ })

        await expect(staging).toContainText('deploying')
        await expect(staging.getByTestId('app-tags')).toHaveCount(0)
        await expect(
            explorer(page)
                .getByTestId('explorer-apps')
                .getByRole('link', { name: /^busy-blog,/ })
        ).toContainText('sleeping')

        for (const section of ['explorer-apps', 'explorer-servers']) {
            const group = explorer(page).getByTestId(section)

            await showAll(group)

            const rows = await group.getByRole('link', { name: /, / }).count()

            await expect(group.getByTestId('explorer-count')).toHaveText(String(rows))
        }
    })

    test('what needs attention is counted on its section and named on its row, and only the top bar lists it', async ({
        page
    }) => {
        await page.goto('/dashboard')

        await expect(explorer(page).getByTestId('explorer-attention')).toHaveCount(0)

        const servers = explorer(page).getByTestId('explorer-servers')
        const toggle = servers.getByRole('button', { name: /^Servers/ })
        const flagged = Number(await servers.getByTestId('explorer-alerts').textContent())

        expect(flagged).toBeGreaterThan(0)
        await expect(toggle).toHaveAccessibleName(new RegExp(`${flagged} needs? attention$`))
        await expect(servers.getByRole('link', { name: /^outpost-01, / })).toContainText(/disk \d+%/)
    })

    test('a long section shows twenty rows and every row that needs attention, then the rest on request', async ({
        page
    }) => {
        await page.goto('/dashboard')

        const apps = explorer(page).getByTestId('explorer-apps')
        const total = Number(await apps.getByTestId('explorer-count').textContent())
        const shown = await apps.getByRole('link', { name: /, / }).count()
        const more = apps.getByRole('button', { name: /^Show \d+ more$/ })

        expect(total).toBeGreaterThan(20)
        expect(shown).toBeGreaterThanOrEqual(20)
        await expect(more).toHaveText(`Show ${total - shown} more`)
        await expect(more).toHaveAttribute('aria-expanded', 'false')

        await more.click()
        await expect(apps.getByRole('link', { name: /, / })).toHaveCount(total)

        const fewer = apps.getByRole('button', { name: 'Show fewer' })

        await expect(fewer).toHaveAttribute('aria-expanded', 'true')
        await fewer.click()
        await expect(apps.getByRole('link', { name: /, / })).toHaveCount(shown)
    })

    test('an app you opened lately stays in a long section without Show more', async ({ page }) => {
        await page.goto('/dashboard')

        const apps = explorer(page).getByTestId('explorer-apps')
        const warehouse = apps.getByRole('link', { name: /^warehouse,/ })
        const more = apps.getByRole('button', { name: /^Show \d+ more$/ })
        const hidden = Number((await more.textContent())?.match(/\d+/)?.[0])

        await expect(warehouse).toHaveCount(0)
        await more.click()
        await warehouse.click()
        await page.waitForURL(/\/servers\/[^/]+\/applications\/[^/]+$/)
        await page.goto('/dashboard')

        await expect(warehouse).toBeVisible()
        await expect(warehouse).not.toHaveAttribute('aria-current', 'page')
        await expect(more).toHaveText(`Show ${hidden - 1} more`)
    })

    test('projects that would not fit start closed, twenty show, and the one you are in opens', async ({ page }) => {
        await withInertia(page, /.*/, crowdProjects)
        await page.goto('/dashboard')
        await nav(page).getByRole('link', { name: 'Releases', exact: true }).click()

        const projects = explorer(page).getByRole('group', { name: 'Projects', exact: true })
        const folds = projects.getByRole('button', { name: /^client-\d+$/ })

        await expect(folds).toHaveCount(20)

        for (const fold of await folds.all()) {
            await expect(fold).toHaveAttribute('aria-expanded', 'false')
        }

        await expect(projects.getByRole('button', { name: 'Show 4 more' })).toBeVisible()

        const field = explorer(page).getByTestId('explorer-filter')

        await field.fill('ledger')
        await field.press('Enter')
        await page.waitForURL(/\/servers\/[^/]+\/applications\/[^/]+$/)
        await field.fill('')

        await expect(projects.getByRole('button', { name: 'client-03', exact: true })).toHaveAttribute(
            'aria-expanded',
            'true'
        )
        await expect(projects.getByRole('link', { name: /^ledger,/ })).toHaveAttribute('aria-current', 'page')
        await expect(projects.getByRole('button', { name: 'client-04', exact: true })).toHaveAttribute(
            'aria-expanded',
            'false'
        )
    })

    test('in a crowded list Right opens a project, Left closes it, and one you open stays open', async ({ page }) => {
        await withInertia(page, /.*/, crowdProjects)
        await page.goto('/dashboard')
        await nav(page).getByRole('link', { name: 'Releases', exact: true }).click()

        const projects = explorer(page).getByRole('group', { name: 'Projects', exact: true })
        const fold = projects.getByRole('button', { name: 'client-05', exact: true })

        await expect(fold).toHaveAttribute('aria-expanded', 'false')
        await projects.getByRole('link', { name: /^client-05,/ }).focus()
        await page.keyboard.press('ArrowRight')
        await expect(fold).toHaveAttribute('aria-expanded', 'true')
        await page.keyboard.press('ArrowLeft')
        await expect(fold).toHaveAttribute('aria-expanded', 'false')
        await page.keyboard.press('ArrowRight')
        await expect(projects.getByRole('link', { name: /^client-05-web,/ })).toBeVisible()

        await page.reload()
        await nav(page).getByRole('link', { name: 'Deploys', exact: true }).click()
        await expect(fold).toHaveAttribute('aria-expanded', 'true')
        await expect(projects.getByRole('button', { name: 'client-06', exact: true })).toHaveAttribute(
            'aria-expanded',
            'false'
        )
    })

    test('the rows are one stop for Tab, and the arrow keys move through them', async ({ page }) => {
        await page.goto('/dashboard')

        const field = explorer(page).getByRole('searchbox', { name: 'Find an app, server or project' })
        const rows = explorer(page).getByTestId('explorer-lists').locator('[data-explorer-row]')

        await expect(rows.first()).toBeVisible()
        await expect(
            explorer(page).getByTestId('explorer-lists').locator('[data-explorer-row][tabindex="0"]')
        ).toHaveCount(1)

        await field.focus()
        await page.keyboard.press('ArrowDown')
        await expect(rows.nth(0)).toBeFocused()
        await page.keyboard.press('ArrowDown')
        await expect(rows.nth(1)).toBeFocused()
        await page.keyboard.press('End')
        await expect(rows.last()).toBeFocused()
        await page.keyboard.press('Home')
        await expect(rows.nth(0)).toBeFocused()
        await page.keyboard.press('ArrowUp')
        await expect(field).toBeFocused()
    })

    test('Skip to content leads every page and moves past the rail and the explorer', async ({ page }) => {
        await page.goto('/dashboard')
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible()

        const first = await page.evaluate(
            () =>
                document
                    .querySelector('a[href], button, input, select, textarea, [tabindex]:not([tabindex="-1"])')
                    ?.textContent?.trim() ?? ''
        )
        const skip = page.getByRole('link', { name: 'Skip to content' })

        expect(first).toBe('Skip to content')
        await skip.focus()
        await expect(skip).toBeVisible()
        await page.keyboard.press('Enter')
        await expect(main(page)).toBeFocused()
    })

    test('the team name opens the team switcher, which leads to the team settings', async ({ page }) => {
        await page.goto('/dashboard')
        await explorer(page).getByTestId('team-switcher-trigger').click()

        const teams = page.getByRole('dialog', { name: 'Teams' })

        await expect(teams).toBeVisible()
        await expect(teams).toContainText('Monoven Ltd')
        await expect(teams.getByRole('button', { name: 'Switch to Acme Labs' })).toBeVisible()
        await teams.getByRole('link', { name: 'Team settings' }).click()
        await page.waitForURL(/\/settings\/team$/)
    })

    test('setup that is not finished leads the rail', async ({ page }) => {
        await withInertia(page, /.*/, (body) => {
            const props = body.props as { panel?: { setup?: unknown } }

            if (props.panel) {
                props.panel.setup = { complete: false, current: 1, total: 4 }
            }
        })
        await page.goto('/dashboard')
        await nav(page).getByRole('link', { name: 'Releases', exact: true }).click()

        const setup = nav(page).getByRole('link', { name: 'Setup step 2 of 4' })

        await expect(setup).toBeVisible()
        await expect(setup).toContainText('2/4')
        await expect(nav(page).getByRole('link').nth(1)).toHaveAccessibleName('Setup step 2 of 4')
    })

    const RESUME = {
        'the rail': (page: Page) =>
            nav(page).getByRole('button', { name: 'Paused, resume live updates', exact: true }).click(),
        'the palette': (page: Page) => runCommand(page, 'Resume live updates')
    }

    for (const [place, resume] of Object.entries(RESUME)) {
        test(`pausing live updates holds the page, and resuming from ${place} catches up at once`, async ({ page }) => {
            let changed = false
            const fleet = await streamFleet(page, (props) => {
                if (changed) {
                    props.explorer?.servers.unshift(PUSHED)
                }
            })

            await page.goto('/dashboard')
            await nav(page).getByRole('link', { name: 'Releases', exact: true }).click()
            await page.waitForURL(/\/releases|\/applications\//)
            await fleet.subscribed()

            const paused = nav(page).getByText('Paused', { exact: true })
            const pushed = explorer(page).getByRole('link', { name: /^pushed-01,/ })

            await expect(paused).toHaveCount(0)
            await runCommand(page, 'Pause live updates')
            await expect(toast(page)).toContainText('Live updates paused.')
            await expect(paused).toBeVisible()

            changed = true
            fleet.changed()
            await page.waitForTimeout(2500)
            await expect(pushed).toHaveCount(0)

            await resume(page)
            await expect(toast(page)).toContainText('Live updates resumed.')
            await expect(paused).toHaveCount(0)
            await expect(pushed).toBeVisible({ timeout: 10_000 })
        })
    }

    for (const theme of ['light', 'dark'] as const) {
        test(`the explorer with a filter typed and an app pinned is accessible in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await page.goto('/dashboard')
            await showAll(explorer(page).getByTestId('explorer-apps'))
            await explorer(page)
                .getByTestId('explorer-apps')
                .getByRole('link', { name: /^ledger,/ })
                .click()
            await page.getByRole('button', { name: 'Pin to the explorer' }).click()
            await expect(explorer(page).getByTestId('explorer-pinned')).toBeVisible()

            expect(await blockingViolations(page)).toEqual([])

            await explorer(page).getByRole('searchbox', { name: 'Find an app, server or project' }).fill('a')
            await expect(explorer(page).getByTestId('explorer-results').getByRole('link').first()).toBeVisible()

            expect(await blockingViolations(page)).toEqual([])
        })
    }

    test('a running deploy shows at its foot and is counted on Deploys', async ({ page }) => {
        await page.goto('/dashboard')

        const running = explorer(page).getByRole('link', { name: /^Deploying now/ })

        await expect(running).toBeVisible()
        await expect(running.getByTestId('phase-segments')).toBeVisible()
        await expect(running).toContainText(/[a-z0-9-]+ to [a-z0-9-]+/)
        await expect(nav(page).getByTestId('deploys-live')).toHaveText(/^\d+$/)
        await expect(nav(page).getByRole('link', { name: 'Deploys', exact: true })).toHaveAccessibleDescription(
            /^\d+ running$/
        )

        await running.click()
        await page.waitForURL(/\/deployments\/[^/]+$/)
    })

    test('it refreshes when the fleet changes', async ({ page }) => {
        let changed = false
        const fleet = await streamFleet(page, (props) => {
            if (changed) {
                props.explorer?.servers.unshift(PUSHED)
            }
        })

        await page.goto('/dashboard')
        await nav(page).getByRole('link', { name: 'Releases', exact: true }).click()
        await page.waitForURL(/\/releases|\/applications\//)
        await fleet.subscribed()
        changed = true
        fleet.changed()

        await expect(explorer(page).getByRole('link', { name: /^pushed-01,/ })).toBeVisible({ timeout: 10_000 })
    })

    test('a subscription that fails leaves the others refreshing', async ({ page }) => {
        await failSecondFleetSubscription(page)

        let changed = false
        const fleet = await streamFleet(page, (props) => {
            if (changed) {
                props.explorer?.servers.unshift(PUSHED)
            }
        })

        await gotoServer(page, 'forge-01')
        await fleet.subscribed()
        changed = true
        fleet.changed()

        await expect(explorer(page).getByRole('link', { name: /^pushed-01,/ })).toBeVisible({ timeout: 10_000 })
    })
})

test.describe('the breadcrumb trail', () => {
    test.skip(({ isMobile }) => isMobile, 'The trail starts at 640px; phones keep each page’s back link')

    test('it names where you are and leads back up', async ({ page }) => {
        await page.goto('/dashboard')
        await explorer(page)
            .getByRole('link', { name: /^atlas,/ })
            .click()
        await page.waitForURL(/\/applications\/[^/]+$/)

        await expect(trail(page).getByRole('listitem')).toHaveText(['Monoven Ltd', 'Atlas', 'atlas'])
        await expect(trail(page).getByText('atlas', { exact: true })).toHaveAttribute('aria-current', 'page')

        await trail(page).getByRole('link', { name: 'Atlas', exact: true }).click()
        await page.waitForURL(/\/projects\/[^/]+$/)
        await expect(page.getByRole('heading', { level: 1, name: 'Atlas' })).toBeVisible()
    })

    test('the arrows beside a crumb switch to another app, then another server', async ({ page }) => {
        await page.goto('/dashboard')
        await explorer(page)
            .getByRole('link', { name: /^atlas,/ })
            .click()
        await page.waitForURL(/\/applications\/[^/]+$/)

        await trail(page).getByRole('button', { name: 'Switch to another app' }).click()

        const panel = page.getByRole('dialog', { name: 'Switch to another app' })

        await expect(panel.getByRole('option', { name: /^atlas\s*production/ })).toHaveAttribute('data-checked', 'true')
        await page.keyboard.type('ledger')
        await page.keyboard.press('Enter')
        await expect(page.getByRole('heading', { level: 1, name: 'ledger' })).toBeVisible()
        await expect(trail(page).getByRole('listitem')).toHaveText(['Monoven Ltd', 'Fleet', 'forge-01', 'ledger'])

        await trail(page).getByRole('button', { name: 'Switch to another server' }).click()
        await page.keyboard.type('forge-02')
        await page.keyboard.press('Enter')
        await expect(page.getByRole('heading', { level: 1, name: 'forge-02' })).toBeVisible()
    })

    test('the arrows beside a project crumb switch projects', async ({ page }) => {
        await page.goto('/projects')
        await page.getByTestId('project-card').getByRole('link', { name: 'Atlas', exact: true }).click()
        await expect(page.getByRole('heading', { level: 1, name: 'Atlas' })).toBeVisible()

        await trail(page).getByRole('button', { name: 'Switch to another project' }).click()
        await page.keyboard.type('Storefront')
        await page.keyboard.press('Enter')
        await expect(page.getByRole('heading', { level: 1, name: 'Storefront' })).toBeVisible()
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`an open crumb switcher is accessible in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await gotoServer(page, 'forge-01')
            await trail(page).getByRole('button', { name: 'Switch to another server' }).click()
            await expect(page.getByTestId('crumb-switcher-panel')).toBeVisible()

            expect(await blockingViolations(page)).toEqual([])
        })
    }

    test('a rename made elsewhere reaches it on the next live refresh', async ({ page }) => {
        let renamed = false
        const fleet = await streamFleet(page, (props) => {
            if (renamed && props.crumbs) {
                props.crumbs[props.crumbs.length - 1].label = 'forge-renamed'
            }
        })

        await gotoServer(page, 'forge-01')
        await expect(trail(page).getByRole('listitem').last()).toHaveText('forge-01')
        await fleet.subscribed()
        renamed = true
        fleet.changed()

        await expect(trail(page).getByRole('listitem').last()).toHaveText('forge-renamed', { timeout: 10_000 })
    })
})

test.describe('the attention status', () => {
    test.skip(({ isMobile }) => isMobile, 'The top bar starts at 640px; phones see attention on the fleet page')

    test('it lists what needs attention and leads there', async ({ page }) => {
        await page.goto('/dashboard')

        const status = page.getByTestId('fleet-status')

        await expect(status).toHaveText(/\d+ needs? attention/)
        await status.click()

        const list = page.getByRole('dialog', { name: 'Needs attention' })

        await expect(list.getByRole('link', { name: /outpost-01/ })).toBeVisible()
        await list.getByRole('link', { name: /outpost-01/ }).click()
        await page.waitForURL(/\/servers\/[^/]+(\/[a-z]+)?$/)
    })
})

test.describe('the bottom tabs', () => {
    test.skip(({ isMobile }) => !isMobile, 'Wider screens navigate with the rail; the bottom tabs are for phones')

    test('they count a running deploy on Deploys', async ({ page }) => {
        await page.goto('/dashboard')

        await expect(nav(page).getByRole('link', { name: 'Deploys', exact: true })).toHaveAccessibleDescription(
            /^\d+ running$/
        )
        await expect(nav(page).getByTestId('deploys-live')).toHaveText(/^\d+$/)
    })

    test('setup that is not finished shows in the header and opens the setup', async ({ page }) => {
        await withInertia(page, /.*/, (body) => {
            const props = body.props as { panel?: { setup?: unknown } }

            if (props.panel) {
                props.panel.setup = { complete: false, current: 1, total: 4 }
            }
        })
        await page.goto('/dashboard')
        await nav(page).getByRole('link', { name: 'Releases', exact: true }).click()

        const setup = page.getByTestId('phone-setup')

        await expect(setup).toHaveAccessibleName('Setup step 2 of 4')
        await expect(setup).toContainText('Setup')
        await expect(setup.getByText('2/4', { exact: true })).toBeVisible()
        expect(Math.round((await setup.boundingBox())?.height ?? 0)).toBeGreaterThanOrEqual(44)
    })
})

asNarrowed.describe('the explorer of a narrowed member', () => {
    asNarrowed.skip(({ isMobile }) => isMobile, 'The explorer starts at 640px')

    asNarrowed('it shows only what they were given', async ({ page }) => {
        await page.goto('/dashboard')

        await expect(explorer(page).getByTestId('explorer-project')).toHaveCount(0)
        await expect(
            explorer(page)
                .getByTestId('explorer-servers')
                .getByRole('link', { name: /^forge-01,/ })
        ).toBeVisible()
        await expect(
            explorer(page)
                .getByTestId('explorer-servers')
                .getByRole('link', { name: /^forge-02,/ })
        ).toHaveCount(0)
        await expect(
            explorer(page)
                .getByTestId('explorer-apps')
                .getByRole('link', { name: /^warehouse,/ })
        ).toBeVisible()
    })
})

asPartlyShared.describe('the explorer of a member a project is shared with in part', () => {
    asPartlyShared.skip(({ isMobile }) => isMobile, 'The explorer starts at 640px')

    asPartlyShared('it shows the project with only the app shared from it', async ({ page }) => {
        await page.goto('/dashboard')

        const project = explorer(page).getByTestId('explorer-project')

        await expect(project).toHaveCount(1)
        await expect(project.getByRole('link', { name: /^Storefront, / })).toBeVisible()
        await expect(project.getByRole('link', { name: /^storefront-staging, staging,/ })).toBeVisible()
        await expect(project.getByRole('link', { name: /^storefront, production,/ })).toHaveCount(0)
        await expect(explorer(page).getByTestId('explorer-servers')).toHaveCount(0)
    })
})
