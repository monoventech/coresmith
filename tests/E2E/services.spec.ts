import type { Page } from '@playwright/test'
import {
    asDeveloper,
    asMember,
    asNarrowed,
    asPartlyShared,
    blockingViolations,
    captureClipboard,
    clipboardText,
    dialog,
    expect,
    gotoServer,
    gotoServerTab,
    gotoSettings,
    main,
    noSidewaysScroll,
    own,
    runCommand,
    searchFor,
    test,
    toast,
    useTheme,
    withProps
} from './support/fixtures'

async function gotoService(page: Page, name: string) {
    await gotoServerTab(page, 'agents-01', 'Services')
    await page
        .getByTestId('services-table')
        .getByRole('link', { name: new RegExp(`^${name} `) })
        .click()
    await page.waitForURL(new RegExp(`/services/${name}$`))
}

async function serviceShowing(page: Page, change: Record<string, unknown>, terminal?: Record<string, unknown>) {
    await withProps(page, /\/services\/[\w-]+$/, (props) => {
        props.service = { ...(props.service as Record<string, unknown>), ...change }

        if (terminal) {
            props.terminal = { ...(props.terminal as Record<string, unknown>), ...terminal }
        }
    })
}

const OPENS = { asks_password: true, unavailable: null }

function pickedServers(page: Page) {
    return page.getByRole('list', { name: 'Servers' })
}

test.describe('services', () => {
    test('a server lists its services with what they run and whether they are up', async ({ page }, testInfo) => {
        await gotoServerTab(page, 'agents-01', 'Services')

        const table = page.getByTestId('services-table')
        const bot = table.getByRole('link', { name: new RegExp(`^${own(testInfo, 'bot')} `) })

        await expect(bot).toContainText('Running')
        await expect(table.getByRole('link', { name: new RegExp(`^${own(testInfo, 'runner')} `) })).toContainText(
            'Needs sign-in'
        )
        await noSidewaysScroll(page)
    })

    test('a server without services says what one is and offers to add it', async ({ page }) => {
        await gotoServerTab(page, 'anvil-01', 'Services')

        await expect(page.getByText('No services on this server.')).toBeVisible()
        await main(page).getByRole('link', { name: 'Add a service' }).click()
        await expect(page.getByRole('heading', { name: 'Add a service' })).toBeVisible()
    })

    test('a server offers Add a service beside Add an app, and opens its form', async ({ page }) => {
        const button = page.getByTestId('server-add-service')

        await gotoServer(page, 'bench-01')
        await expect(page.getByTestId('applications-table')).toBeVisible()
        await expect(button).toHaveText('Add a service')

        const app = await page.getByTestId('server-primary').boundingBox()
        const service = await button.boundingBox()

        expect(service?.y).toBe(app?.y)
        expect(service?.x).toBeGreaterThan(app?.x ?? Infinity)
        await noSidewaysScroll(page)

        await gotoServerTab(page, 'bench-01', 'Activity')
        await button.click()

        await expect(page).toHaveURL(/\/servers\/bench-01\/services\/create$/)
        await expect(page.getByRole('heading', { level: 1, name: 'Add a service' })).toBeVisible()
        await expect(main(page)).toContainText('A program Coresmith keeps running on bench-01.')
    })

    test('a server without apps still offers Add a service in its header', async ({ page }) => {
        await gotoServer(page, 'full-01')

        await expect(main(page)).toContainText('Nothing deployed here yet.')
        await expect(page.getByTestId('server-primary')).toHaveCount(0)
        await expect(page.getByTestId('server-add-service')).toBeVisible()
    })

    test('the Services tab offers Add a service once, and the Databases tab leaves it out', async ({ page }) => {
        await gotoServerTab(page, 'agents-01', 'Services')
        await expect(page.getByTestId('services-table')).toBeVisible()
        await expect(main(page).getByRole('link', { name: 'Add a service' })).toHaveCount(1)

        await gotoServerTab(page, 'full-01', 'Databases')
        await expect(page.getByTestId('databases-table')).toBeVisible()
        await expect(page.getByTestId('server-primary')).toHaveText('Create a database')
        await expect(main(page).getByRole('link', { name: 'Add a service' })).toHaveCount(0)
    })

    test('adding your own command checks the form, then shows the setup', async ({ page }, testInfo) => {
        const name = own(testInfo, 'worker')

        await page.goto('/servers/agents-01/services/create')
        await page.getByLabel('Name', { exact: true }).fill(name)
        await page.getByLabel('Command', { exact: true }).fill('node worker.js')
        await page.getByRole('button', { name: 'Folder, variables and network' }).click()
        await page.getByLabel('Folder', { exact: true }).fill('../etc')
        await page.getByRole('button', { name: 'Add the service' }).click()

        await expect(
            page.getByText("Use a folder inside the service's home, such as code or projects/bot.")
        ).toBeVisible()

        await page.getByLabel('Folder', { exact: true }).fill('worker')
        await page.getByRole('button', { name: 'Add the service' }).click()
        await page.waitForURL(new RegExp(`/services/${name}$`))

        await expect(page.getByTestId('service-state')).toHaveText('Setting up')
        await expect(page.getByTestId('service-installing')).toContainText(`Setting up ${name}.`)
    })

    test('a ready-made agent asks for a name and a token instead of a command', async ({ page }) => {
        await page.goto('/servers/agents-01/services/create')

        await expect(page.getByLabel('Command', { exact: true })).toBeVisible()
        await page.getByRole('radio', { name: 'Amp runner' }).click()

        await expect(page.getByLabel('Command', { exact: true })).toHaveCount(0)
        await expect(page.getByLabel('Amp access token, optional')).toBeVisible()
        await expect(page.getByLabel('Memory limit')).toHaveValue('4096')

        await page.getByRole('radio', { name: 'Claude Code' }).click()
        await expect(page.getByLabel('Amp access token, optional')).toHaveCount(0)
        await expect(page.getByText('Needs a Claude subscription.')).toBeVisible()
    })

    test('a runner waiting for its sign-in asks for a password, then opens a terminal', async ({ page }, testInfo) => {
        await serviceShowing(page, {}, OPENS)
        await gotoService(page, own(testInfo, 'runner'))

        const card = page.getByTestId('service-sign-in')

        await expect(card).toContainText('Sign in to Amp, then start it')
        await expect(page.getByTestId('service-log-card')).toHaveCount(0)
        await card.getByRole('button', { name: 'Sign in to Amp' }).click()

        await expect(dialog(page)).toContainText("Confirm it's you with your Coresmith password.")
        await expect(dialog(page).getByRole('button', { name: 'Open terminal' })).toBeDisabled()
        await dialog(page).getByLabel('Password', { exact: true }).fill('nope')
        await dialog(page).getByRole('button', { name: 'Open terminal' }).click()

        await expect(dialog(page)).toContainText(
            /That password isn't right\.|Terminals need Coresmith's live connection/
        )
    })

    test('without a live connection the page says why a terminal is not available', async ({ page }, testInfo) => {
        await gotoService(page, own(testInfo, 'runner'))

        await expect(page.getByTestId('service-sign-in')).toContainText("Terminals need Coresmith's live connection")
        await expect(page.getByRole('button', { name: 'Sign in to Amp' })).toBeDisabled()
    })

    test('a service stops and starts from its page', async ({ page }, testInfo) => {
        const name = own(testInfo, 'bot')

        await gotoService(page, name)
        await page.getByRole('button', { name: 'Stop', exact: true }).click()

        await expect(toast(page)).toContainText(`Stopping ${name}. It stays off until you start it.`)
        await expect(page.getByTestId('service-state')).toHaveText('Stopped')

        await page.getByRole('button', { name: 'Start', exact: true }).click()
        await expect(toast(page).last()).toContainText(`Starting ${name}.`)
        await expect(page.getByTestId('service-state')).toHaveText('Starting')
        await expect(page.getByRole('button', { name: 'Restart' })).toBeVisible()
    })

    test('settings save, and a mistake in the variables says which line', async ({ page }, testInfo) => {
        await gotoService(page, own(testInfo, 'bot'))

        const settings = page.getByTestId('service-settings')
        const save = settings.getByRole('button', { name: 'Save' })

        await expect(save).toBeDisabled()
        await settings.getByLabel('Variables').fill('TOKEN=abc\nnope')
        await save.click()
        await expect(settings.getByText('Line 2 is not KEY=value. Fix it or remove it.')).toBeVisible()

        await settings.getByLabel('Variables').fill('TOKEN=abc')
        await settings.getByLabel('Memory limit').selectOption('1024')
        await save.click()
        await expect(toast(page)).toContainText('Saved.')
        await expect(save).toBeDisabled()
    })

    test('what went wrong is on the page, with the way out beside it', async ({ page }, testInfo) => {
        const name = own(testInfo, 'bot')

        await serviceShowing(page, {
            state: { key: 'failed', label: 'Not set up', tone: 'destructive' },
            error: "Amp's installer stopped: Unsupported platform."
        })
        await gotoService(page, name)

        await expect(page.getByTestId('service-failed')).toContainText("Amp's installer stopped: Unsupported platform.")
        await expect(page.getByRole('button', { name: 'Try again' })).toBeVisible()
        await expect(page.getByTestId('service-settings')).toHaveCount(0)
        expect(await blockingViolations(page)).toEqual([])
    })

    test('one found stopped says nothing is starting it, and offers to', async ({ page }, testInfo) => {
        const name = own(testInfo, 'bot')

        await serviceShowing(page, { state: { key: 'down', label: 'Not running', tone: 'destructive' } })
        await gotoService(page, name)

        await expect(page.getByTestId('service-down')).toContainText(`${name} isn't running.`)
        await expect(page.getByTestId('service-down')).toContainText('Start it again here.')
        await expect(page.getByTestId('service-trouble')).toHaveCount(0)
        await expect(page.getByRole('button', { name: 'Start', exact: true })).toBeEnabled()
        expect(await blockingViolations(page)).toEqual([])
    })

    test('a DNS server nearby is named as what a service can still reach', async ({ page }, testInfo) => {
        await serviceShowing(page, {
            local_network: { allowed: false, can_change: true, holds: true, names: ['192.168.1.1'] }
        })
        await gotoService(page, own(testInfo, 'bot'))

        await expect(page.getByTestId('service-settings')).toContainText('The exception is 192.168.1.1, for DNS.')
    })

    test('an agent that keeps stopping offers its sign-in again', async ({ page }, testInfo) => {
        await serviceShowing(
            page,
            {
                state: { key: 'trouble', label: 'Keeps stopping', tone: 'destructive' },
                agent: { name: 'Amp', awaits_sign_in: false }
            },
            OPENS
        )
        await gotoService(page, own(testInfo, 'bot'))

        await expect(page.getByTestId('service-trouble')).toContainText("it stops like this when Amp isn't signed in")
        await expect(page.getByTestId('service-trouble').getByRole('button', { name: 'Sign in to Amp' })).toBeEnabled()
        expect(await blockingViolations(page)).toEqual([])
    })

    test('deleting asks for the name and says everything in its home goes', async ({ page }, testInfo) => {
        const name = own(testInfo, 'doomed')

        await gotoService(page, name)
        await page.getByRole('button', { name: 'Delete this service' }).click()

        await expect(dialog(page)).toContainText(`/home/coresmith-svc-${name}`)
        await expect(dialog(page).getByRole('button', { name: 'Delete service' })).toBeDisabled()
        await dialog(page).getByRole('textbox').fill(name)
        await dialog(page).getByRole('button', { name: 'Delete service' }).click()
        await page.waitForURL(/\/agents-01\/services$/)

        await expect(toast(page)).toContainText(`Deleting ${name} and everything in its home folder.`)
        await expect(
            page.getByTestId('services-table').getByRole('link', { name: new RegExp(`^${name} `) })
        ).toContainText('Deleting')
    })

    test('its logs open on their own page and lead back', async ({ page }, testInfo) => {
        const name = own(testInfo, 'bot')

        await gotoService(page, name)
        await page.getByRole('link', { name: 'Open logs' }).click()
        await page.waitForURL(new RegExp(`/services/${name}/logs$`))

        await expect(page.getByRole('heading', { name: 'Logs' }).first()).toBeVisible()
        await expect(page.getByTestId('logs-glance')).toHaveCount(0)
        await page.getByRole('link', { name }).first().click()
        await page.waitForURL(new RegExp(`/services/${name}$`))
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the service screens are accessible in ${theme}`, async ({ page }, testInfo) => {
            await useTheme(page, theme)
            await gotoServerTab(page, 'agents-01', 'Services')
            expect(await blockingViolations(page)).toEqual([])

            await page.goto('/servers/agents-01/services/create')
            await page.getByRole('radio', { name: 'Amp runner' }).click()
            await page.getByRole('button', { name: 'Folder, variables and network' }).click()
            expect(await blockingViolations(page)).toEqual([])
            await noSidewaysScroll(page)

            await page.goto(`/servers/agents-01/services/${own(testInfo, 'runner')}`)
            expect(await blockingViolations(page)).toEqual([])

            await page.goto(`/servers/agents-01/services/${own(testInfo, 'bot')}`)
            expect(await blockingViolations(page)).toEqual([])
            await noSidewaysScroll(page)
        })
    }
})

test.describe('adding a service from anywhere', () => {
    test('search asks which server runs it, then opens its form', async ({ page }) => {
        await page.goto('/dashboard')
        await runCommand(page, 'Add a service')

        await expect(page.getByRole('heading', { level: 1, name: 'Add a service' })).toBeVisible()
        await expect(main(page)).toContainText('Pick the server that runs it.')
        await expect(pickedServers(page).getByRole('listitem').filter({ hasText: 'agents-01' })).toContainText(
            /\d+ services/
        )
        await expect(pickedServers(page)).not.toContainText('destroying-server')

        await pickedServers(page)
            .getByRole('link', { name: /agents-01/ })
            .click()

        await page.waitForURL(/\/servers\/agents-01\/services\/create$/)
        await expect(page.getByRole('heading', { level: 1, name: 'Add a service' })).toBeVisible()
    })

    test('search finds it by the kind of program as well', async ({ page }) => {
        await page.goto('/dashboard')
        const palette = await searchFor(page, 'agent')

        await expect(palette.getByRole('option', { name: /^Add a service/ })).toBeVisible()
    })

    test('a long list of servers comes in pages, in order of name', async ({ page }) => {
        await page.goto('/services/new')

        const pager = page.getByRole('navigation', { name: 'Server pages' })

        await expect(pickedServers(page).getByRole('listitem')).toHaveCount(50)
        await expect(pickedServers(page).getByRole('listitem').first()).toContainText('agents-01')
        await expect(pager.getByTestId('pager-range')).toHaveText(/^1–50 of \d+ servers$/)

        await pager.getByRole('link', { name: 'Next' }).click()

        await expect(page).toHaveURL(/\/services\/new\?page=2$/)
        await expect(pager.getByTestId('pager-range')).toHaveText(/^51–\d+ of \d+ servers$/)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the server list is accessible in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await page.goto('/services/new')
            await expect(pickedServers(page)).toBeVisible()

            expect(await blockingViolations(page)).toEqual([])
            await noSidewaysScroll(page)
        })
    }
})

test.describe('adding a service from the explorer', () => {
    test.skip(
        ({ isMobile }) => isMobile,
        'The rail and explorer start at 640px; phones use the bottom tabs and the fleet lists'
    )

    test('the Services heading adds a service', async ({ page }) => {
        const explorer = page.getByRole('navigation', { name: 'Explorer' })

        await page.goto('/dashboard')
        await explorer.getByRole('link', { name: 'Add a service' }).click()

        await expect(page.getByRole('heading', { level: 1, name: 'Add a service' })).toBeVisible()
        await expect(main(page)).toContainText('Pick the server that runs it.')
    })
})

asNarrowed.describe('adding a service with one server to run it', () => {
    asNarrowed('search opens the form for that server straight away', async ({ page }) => {
        await page.goto('/dashboard')
        await runCommand(page, 'Add a service')

        await page.waitForURL(/\/servers\/forge-01\/services\/create$/)
        await expect(page.getByRole('heading', { level: 1, name: 'Add a service' })).toBeVisible()
    })
})

asPartlyShared.describe('adding a service with no server to run it', () => {
    asPartlyShared('the page says why and offers to provision one', async ({ page }) => {
        await page.goto('/services/new')

        await expect(page.getByRole('heading', { level: 1, name: 'Add a service' })).toBeVisible()
        await expect(main(page)).toContainText('No server can take a service yet.')
        await expect(main(page).getByRole('link', { name: 'Provision a server' })).toBeVisible()
    })
})

asMember.describe('a deployer', () => {
    asMember('finds the services in search but is not offered Add a service', async ({ page }) => {
        await page.goto('/dashboard')
        const palette = await searchFor(page, 'service')

        await expect(palette.getByRole('group', { name: 'Services' })).toBeVisible()
        await expect(palette.getByRole('option', { name: /^Add a service/ })).toHaveCount(0)
    })
})

asDeveloper.describe('a developer', () => {
    asDeveloper('can add an app or a service on a shared server, but not rename it', async ({ page }) => {
        await gotoServer(page, 'forge-02')

        await expect(page.getByTestId('server-primary')).toHaveText('Add an app')
        await expect(page.getByTestId('server-add-service')).toBeVisible()
        await expect(main(page).getByRole('button', { name: 'Rename', exact: true })).toHaveCount(0)
    })

    asDeveloper('adding a service from search offers only the servers they can see', async ({ page }) => {
        await page.goto('/dashboard')
        await runCommand(page, 'Add a service')

        await expect(pickedServers(page)).toContainText('forge-02')
        await expect(pickedServers(page)).toContainText('lena-01')
        await expect(pickedServers(page)).not.toContainText('bench-01')
    })

    asDeveloper('sees only the services they added on a shared server, and can add another', async ({ page }) => {
        await gotoServerTab(page, 'forge-02', 'Services')

        await expect(page.getByTestId('services-table').getByRole('link')).toHaveCount(1)
        await expect(page.getByTestId('services-table')).toContainText('lena-runner')

        await main(page).getByRole('link', { name: 'Add a service' }).click()
        await page.getByRole('button', { name: 'Folder, variables and network' }).click()
        await expect(page.getByLabel('Let it reach the local network')).toBeDisabled()
        await expect(page.getByText('Only someone who manages forge-02 can change this.')).toBeVisible()
    })
})

test.describe('check-in links', () => {
    test('adding one gives its link and the line to put on the machine', async ({ page }, testInfo) => {
        const name = own(testInfo, 'attic')

        await captureClipboard(page)
        await gotoSettings(page, 'Notifications')

        const card = page.getByTestId('check-ins-card')

        await card.getByRole('button', { name: 'Add a check-in link' }).click()
        await dialog(page).getByLabel('Name', { exact: true }).fill(name)
        await dialog(page).getByLabel('Email after').selectOption('15')
        await dialog(page).getByRole('button', { name: 'Add link' }).click()

        const link = page.getByRole('dialog', { name: `Link for ${name}` })

        await expect(link.getByTestId('check-in-link')).toHaveText(/\/api\/check-in\/[A-Za-z0-9]{40}$/)
        await expect(link.getByTestId('check-in-line')).toHaveText(/^\* \* \* \* \* curl -fsS /)

        await link.getByRole('radio', { name: 'A program on it' }).click()
        await link.getByLabel('Part of its command').fill('amp --no-tui')
        await expect(link.getByTestId('check-in-line')).toContainText("pgrep -f '[a]mp --no-tui' > /dev/null && curl")

        await link.getByRole('button', { name: 'Copy line' }).click()
        expect(await clipboardText(page)).toContain("pgrep -f '[a]mp --no-tui'")
        await link.getByRole('button', { name: 'Done' }).click()

        await expect(card.getByTestId('check-in').filter({ hasText: name })).toContainText('Waiting for the first call')
    })

    test('a daily job on a short wait is told to wait longer, and the form opens on it', async ({ page }) => {
        await gotoSettings(page, 'Notifications')
        await page.getByRole('button', { name: 'Show the link for garage-pi' }).click()
        await expect(dialog(page).getByTestId('check-in-too-soon')).toHaveCount(0)

        await dialog(page).getByRole('radio', { name: 'A scheduled job' }).click()
        await expect(dialog(page).getByTestId('check-in-too-soon')).toContainText(
            'This link emails after 5 minutes without a call, and the line below runs once a day.'
        )

        await dialog(page).getByRole('button', { name: 'Change' }).click()
        await expect(page.getByRole('dialog', { name: 'Change garage-pi' }).getByLabel('Email after')).toHaveValue('5')
    })

    test('one can be paused, resumed and deleted', async ({ page }, testInfo) => {
        const name = own(testInfo, 'pi')

        await gotoSettings(page, 'Notifications')

        const row = page.getByTestId('check-in').filter({ hasText: name })
        const more = row.getByRole('button', { name: `More for ${name}` })

        await expect(row).toContainText('Calling')
        await more.click()
        await page.getByRole('menuitem', { name: 'Pause' }).click()
        await expect(row).toContainText('Paused')

        await more.click()
        await page.getByRole('menuitem', { name: 'Resume' }).click()
        await expect(row).toContainText('Waiting for the first call')

        await more.click()
        await page.getByRole('menuitem', { name: 'Delete' }).click()
        await expect(dialog(page)).toContainText(`Delete ${name}?`)
        await dialog(page).getByRole('button', { name: 'Delete', exact: true }).click()
        await expect(page.getByTestId('check-in').filter({ hasText: name })).toHaveCount(0)
    })

    test('a quiet one is first on Fleet', async ({ page }) => {
        await page.goto('/dashboard')

        const section = page.getByTestId('fleet-check-ins')

        await expect(section.getByRole('listitem').first()).toContainText('garage-pi')
        await expect(section.getByRole('listitem').first()).toContainText('Gone quiet')
        await section.getByRole('link').click()
        await expect(page.getByTestId('check-ins-card')).toBeInViewport()
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the card and the link are accessible in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await gotoSettings(page, 'Notifications')
            expect(await blockingViolations(page)).toEqual([])

            await page.getByRole('button', { name: 'Show the link for garage-pi' }).click()
            await expect(dialog(page)).toContainText('Link for garage-pi')
            expect(await blockingViolations(page)).toEqual([])
            await noSidewaysScroll(page)
        })
    }
})
