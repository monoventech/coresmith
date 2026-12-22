import type { Page } from '@playwright/test'
import {
    asMember,
    blockingViolations,
    captureClipboard,
    clipboardText,
    databaseRow,
    dialog,
    expect,
    gotoApplication,
    gotoDatabase,
    gotoServerTab,
    main,
    noSidewaysScroll,
    own,
    pageData,
    refuseClipboard,
    test,
    toast,
    useTheme,
    withInertia,
    withProps
} from './support/fixtures'

async function showPassword(page: Page): Promise<string> {
    await page.getByRole('button', { name: 'Show password' }).click()
    await expect(page.getByTestId('database-password')).toHaveText(/^password \S{20,}$/)

    return ((await page.getByTestId('database-password').textContent()) ?? '').replace(/^password /, '')
}

async function databaseShowing(page: Page, database: Record<string, unknown>) {
    await withProps(page, /\/databases\/[\w.-]+$/, (props) => {
        props.database = { ...(props.database as Record<string, unknown>), ...database }
    })
}

test.describe('databases', () => {
    test('a server lists its databases with engine and user', async ({ page }) => {
        await gotoServerTab(page, 'forge-01', 'Databases')

        await expect(databaseRow(page, 'atlas_production')).toBeVisible()
        await expect(databaseRow(page, 'ledger_production')).toBeVisible()
        await expect(page.getByTestId('databases-table')).toContainText(
            "Databases Coresmith installed listen on localhost only; it doesn't control network access for the rest."
        )
        await expect(databaseRow(page, 'legacy_reports')).toContainText('existing server')
    })

    test('a server whose databases are all its own installs keeps the plain caption', async ({ page }) => {
        await gotoServerTab(page, 'anvil-01', 'Databases')

        await expect(page.getByTestId('databases-table')).toContainText(
            'Databases listen on localhost only. Each one has its own credentials, never shared between apps.'
        )
    })

    test('a server with more than fifty databases pages them by name, with no sideways scroll', async ({ page }) => {
        await gotoServerTab(page, 'full-01', 'Databases')

        const pager = page.getByRole('navigation', { name: 'Database pages' })

        await expect(pager.getByTestId('pager-range')).toHaveText('1–50 of 55 databases')
        await expect(databaseRow(page, 'archive_01')).toBeVisible()
        await expect(databaseRow(page, 'archive_51')).toHaveCount(0)
        await expect(pager.getByRole('link', { name: 'Previous' })).toHaveCount(0)
        await noSidewaysScroll(page)

        await pager.getByRole('link', { name: 'Next' }).click()
        await page.waitForURL(/[?&]page=2#databases$/)

        await expect(pager.getByTestId('pager-range')).toHaveText('51–55 of 55 databases')
        await expect(databaseRow(page, 'archive_51')).toBeInViewport()
        await expect(databaseRow(page, 'archive_55')).toBeVisible()
        await expect(pager.getByRole('link', { name: 'Previous' })).toBeVisible()
        await expect(pager.getByRole('link', { name: 'Next' })).toHaveCount(0)
    })

    test('a server without databases explains and offers to create one', async ({ page }) => {
        await gotoServerTab(page, 'forge-02', 'Databases')

        await expect(page.getByText('No databases on this server.')).toBeVisible()
        await expect(page.getByRole('link', { name: 'Create a database' })).toBeVisible()
    })

    test('a server that is not connected cannot create one yet', async ({ page }) => {
        await gotoServerTab(page, 'empty-server', 'Databases')

        await expect(page.getByText('No databases on this server.')).toBeVisible()
        await expect(page.getByRole('link', { name: 'Create a database' })).toHaveCount(0)
    })

    test('a database is created for an app, named after it, and the app is then marked as using it', async ({
        page
    }, testInfo) => {
        const app = own(testInfo, 'stock')
        const name = app.replace('-', '_')

        await gotoServerTab(page, 'bench-01', 'Databases')
        await page.getByRole('link', { name: 'Create a database' }).click()

        await expect(page.getByRole('heading', { level: 1, name: 'Create a database' })).toBeVisible()
        await expect(page.getByTestId('database-name-preview')).toHaveText(
            'Coresmith names the database after the app you pick.'
        )
        await page.getByLabel('App', { exact: true }).selectOption({ label: app })
        await expect(page.getByTestId('database-name-preview')).toHaveText(
            `Called ${name}, with a user of the same name.`
        )
        await page.getByRole('button', { name: 'Create the database' }).click()

        await expect(toast(page)).toContainText(
            `Creating ${name} for ${app}. Its connection is already in ${app}'s variables, so deploy ${app} to use it.`
        )
        await expect(databaseRow(page, name)).toBeVisible()

        await page.getByRole('link', { name: 'Create a database' }).click()
        await expect(page.getByRole('option', { name: `${app} (already uses ${name})` })).toBeDisabled()
    })

    test('a Redis database gets an instance of its own and is named after its app', async ({ page }, testInfo) => {
        const app = own(testInfo, 'stock')
        const name = `${app.replace('-', '_')}_redis`

        await gotoServerTab(page, 'bench-01', 'Databases')
        await page.getByRole('link', { name: 'Create a database' }).click()
        await page.getByLabel('Engine').selectOption('redis')

        await expect(page.getByLabel('Privileges')).toHaveCount(0)
        await expect(page.getByTestId('redis-instance-note')).toHaveText(
            "It gets an instance of its own on a free port, with its own password. Coresmith adds the host, port and password to the app's variables."
        )
        await expect(page.getByRole('main')).toContainText(
            'An instance of its own, its own port, process and data, apart from every other app'
        )

        await page.getByLabel('App', { exact: true }).selectOption({ label: app })
        await expect(page.getByTestId('database-name-preview')).toHaveText(`Called ${name}.`)
        await page.getByRole('button', { name: 'Create the database' }).click()

        await expect(toast(page)).toContainText(`Creating ${name} for ${app}.`)
        await expect(databaseRow(page, name)).toContainText('password')
        await expect(databaseRow(page, name)).toContainText(/63[89]\d|64[0-7]\d/)
    })

    test('a Redis database on its own instance shows its port and promises its own password', async ({ page }) => {
        await gotoServerTab(page, 'forge-01', 'Databases')

        await expect(databaseRow(page, 'cache_production')).toContainText('password')
        await expect(databaseRow(page, 'cache_production')).toContainText('6380')
        await databaseRow(page, 'cache_production').click()

        await expect(page.getByRole('main')).toContainText('Redis · on forge-01 · localhost only')
        await expect(page.getByTestId('database-url')).toHaveText(/^redis:\/\/[^@]+:6380$/)
        await expect(page.getByRole('main')).toContainText(
            'An instance of its own. Only apps with its password get in.'
        )
        await expect(page.getByRole('main')).not.toContainText('privileges')
        await expect(page.getByRole('button', { name: 'Show password' })).toBeVisible()
        await expect(page.getByRole('button', { name: 'Back up now' })).toHaveCount(0)
        await expect(page.getByRole('main')).toContainText(
            'Stops and removes its Redis instance on forge-01, with everything in it.'
        )
    })

    test('a Redis of its own shows its memory, and its limit and role can be changed', async ({ page }, testInfo) => {
        await gotoDatabase(page, 'bench-01', own(testInfo, 'memo', '_'))

        const memory = page.getByTestId('redis-memory')

        await expect(memory).toContainText(
            "How much memory this Redis may use on bench-01, and what it drops when it's full."
        )
        await expect(memory.getByRole('radio', { name: 'Cache, queues and sessions' })).toBeChecked()
        await expect(memory.getByRole('button', { name: 'Save' })).toBeDisabled()

        await memory.getByLabel('Memory limit').fill('256')
        await memory.getByRole('radio', { name: 'Cache only' }).click()
        await memory.getByRole('button', { name: 'Save' }).click()

        await expect(toast(page)).toContainText('Saved. Redis takes the new settings in a moment, without a restart.')
        await expect(memory.getByRole('status')).toContainText('Not on bench-01 yet.')
        await expect(memory.getByLabel('Memory limit')).toHaveValue('256')
        await expect(memory.getByRole('radio', { name: 'Cache only' })).toBeChecked()
        await expect(memory.getByRole('button', { name: 'Save' })).toBeDisabled()
    })

    test('a Redis whose new settings were refused can be saved again as it is', async ({ page }) => {
        const refused =
            'Redis holds 500 MB now, more than the 64 MB you chose, so Coresmith kept its limit at 819 MB. Choose a higher limit, or clear keys it no longer needs, then save again.'

        await withProps(page, /\/databases\/[\w.-]+$/, (current) => {
            const memory = current.redis_memory as Record<string, unknown> | null

            if (memory) {
                Object.assign(memory, { read: true, used_mb: 500, applied: true, error: refused })
            }
        })
        await gotoDatabase(page, 'forge-01', 'cache_production')

        const memory = page.getByTestId('redis-memory')

        await expect(memory.getByRole('alert')).toHaveText(refused)
        await expect(memory.getByRole('button', { name: 'Save' })).toBeEnabled()
    })

    test('a database shows how to connect but never a password', async ({ page }) => {
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        await expect(page.getByRole('heading', { name: 'Connection', exact: true })).toBeVisible()
        await expect(page.getByRole('main')).toContainText('PostgreSQL · on forge-01 · localhost only · Atlas')
        await expect(page.getByRole('main')).toContainText('postgresql://atlas_app@')

        const html = await pageData(page)

        expect(html).toContain('atlas_production')
        expect(html).not.toContain('db_password')
    })

    test('the page gives an SSH tunnel to copy, and the address to use once it is open', async ({ page }) => {
        await captureClipboard(page)
        await withProps(page, /\/databases\/atlas_production$/, (props) => {
            props.tunnel = {
                user: 'deploy',
                host: '203.0.113.40',
                port: 2222,
                local_port: 15432,
                own_machine: false,
                signs_in: false,
                allowed: true
            }
        })
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        const card = page.getByTestId('tunnel-card')
        const command = 'ssh -N -p 2222 -L 15432:127.0.0.1:5432 deploy@203.0.113.40'

        await expect(card.getByTestId('tunnel-command')).toHaveText(command)
        await expect(card.getByTestId('tunnel-url')).toHaveText(
            /^postgresql:\/\/[\w]+@127\.0\.0\.1:15432\/atlas_production$/
        )
        await expect(card.getByTestId('tunnel-no-key')).toContainText("Your SSH key isn't on forge-01.")
        await card.getByRole('button', { name: 'Copy the command' }).click()
        await expect(card.getByRole('button', { name: 'Copied' })).toBeVisible()
        expect(await clipboardText(page)).toBe(command)
        await expect(card.getByRole('link', { name: 'Open in TablePlus' })).toHaveAttribute(
            'href',
            /^postgresql\+ssh:\/\/deploy@203\.0\.113\.40:2222\/[\w]+@127\.0\.0\.1:5432\/atlas_production\?name=atlas_production&usePrivateKey=true$/
        )
    })

    test("on Coresmith's own machine, the person puts in their own sign-in", async ({ page }) => {
        await withProps(page, /\/databases\/atlas_production$/, (props) => {
            props.tunnel = {
                user: 'you',
                host: 'beelink',
                port: 22,
                local_port: 15432,
                own_machine: true,
                signs_in: true,
                allowed: true
            }
        })
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        const card = page.getByTestId('tunnel-card')

        await expect(card.getByTestId('tunnel-command')).toHaveText('ssh -N -L 15432:127.0.0.1:5432 you@beelink')
        await expect(card.getByTestId('tunnel-own-machine')).toContainText(
            'Replace you@beelink with how you sign in to this machine.'
        )
        await expect(card.getByRole('link', { name: 'Open in TablePlus' })).toHaveCount(0)
    })

    test('the page shows how a database is doing, and warns before connections run out', async ({ page }) => {
        const health = {
            state: 'read',
            size: '1.2 GB',
            version: 'PostgreSQL 16.4',
            running: '41 days',
            connections: 91,
            max_connections: 100,
            crowded: true,
            tables: [
                { name: 'orders', rows: 120431, size: '700 MB', share: 100 },
                { name: 'audit.events', rows: 1, size: '70 MB', share: 10 }
            ]
        }

        await withProps(page, /\/databases\/atlas_production$/, (props) => {
            props.health = health
        })
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        const card = page.getByTestId('health-card')

        await expect(card.getByTestId('health-size')).toHaveText('1.2 GB')
        await expect(card.getByTestId('health-connections')).toHaveText('91 of 100')
        await expect(card.getByTestId('health-version')).toHaveText('PostgreSQL 16.4')
        await expect(card.getByTestId('health-running-for')).toHaveText('41 days')
        await expect(card.getByTestId('health-crowded')).toContainText(
            'PostgreSQL on forge-01 has almost no connections left.'
        )
        await expect(card.getByTestId('health-tables').getByRole('listitem').first()).toContainText('120,431 rows')
        await expect(card.getByTestId('health-tables').getByRole('listitem').last()).toContainText('1 row')
        await noSidewaysScroll(page)
        expect(await blockingViolations(page)).toEqual([])
    })

    test('a database Coresmith could not read says what to check', async ({ page }) => {
        await withProps(page, /\/databases\/atlas_production$/, (props) => {
            props.health = { ...(props.health as object), state: 'unread', tables: [] }
        })
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        await expect(page.getByTestId('health-waiting')).toHaveText(
            "Coresmith couldn't read atlas_production just now. Check forge-01 is online, then reload the page."
        )
    })

    test('a backup is started from the database', async ({ page }) => {
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        await page.getByRole('button', { name: 'Back up now' }).click()

        await expect(toast(page)).toContainText('Backup started.')
    })

    test('deleting asks for the name, then a shared Redis database leaves Coresmith', async ({ page }, testInfo) => {
        const name = own(testInfo, 'doomed', '_')

        await gotoDatabase(page, 'bench-01', name)

        await page.getByRole('button', { name: 'Delete this database' }).click()
        await expect(dialog(page)).toContainText(`Delete ${name}?`)
        await expect(dialog(page)).toContainText(
            "It's removed from Coresmith. The shared Redis on bench-01 keeps running and keeps what's in it."
        )
        await expect(dialog(page).getByRole('button', { name: 'Delete it' })).toBeDisabled()
        await dialog(page).getByLabel(`Type ${name} to confirm`).fill(`${name}x`)
        await expect(dialog(page).getByRole('button', { name: 'Delete it' })).toBeDisabled()
        await dialog(page).getByLabel(`Type ${name} to confirm`).fill(name)
        await dialog(page).getByRole('button', { name: 'Delete it' }).click()

        await expect(toast(page)).toContainText(`Removed ${name}. The shared Redis on bench-01 keeps what's in it.`)
        await expect(databaseRow(page, name)).toHaveCount(0)
    })

    test('the delete dialog copies the name to paste into the field', async ({ page }) => {
        await captureClipboard(page)
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        await page.getByRole('button', { name: 'Delete this database' }).click()
        await dialog(page).getByRole('button', { name: 'Copy name' }).click()

        await expect(dialog(page).getByRole('button', { name: 'Copied' })).toBeVisible()
        expect(await clipboardText(page)).toBe('atlas_production')
    })

    test('when the browser refuses to copy, the delete dialog says to type the name', async ({ page }) => {
        await refuseClipboard(page)
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        await page.getByRole('button', { name: 'Delete this database' }).click()
        await dialog(page).getByRole('button', { name: 'Copy name' }).click()

        await expect(dialog(page)).toContainText('This browser blocked copying. Type the name instead.')
        await expect(dialog(page).getByRole('button', { name: 'Copy name' })).toBeVisible()
    })

    test('a database Coresmith cannot drop from its server stays, and the page says why', async ({ page }) => {
        await gotoDatabase(page, 'vault-01', 'vault_production')

        await page.getByRole('button', { name: 'Delete this database' }).click()
        await expect(dialog(page)).toContainText(
            "Coresmith drops it and its user from vault-01, and apps using it stop working. For 7 days, you can bring it back from its backups on the server's Databases tab. Back it up first to keep changes since the last one."
        )
        await dialog(page).getByLabel('Type vault_production to confirm').fill('vault_production')
        await dialog(page).getByRole('button', { name: 'Delete it' }).click()

        await expect(toast(page)).toContainText(
            "Coresmith couldn't delete vault_production from vault-01, so it's still there. Check the server is online and nothing is using the database, then try again."
        )
        await expect(dialog(page)).toHaveCount(0)
        await expect(page.getByRole('heading', { level: 1, name: 'vault_production' })).toBeVisible()
    })
})

test.describe('a database on a server that was already there', () => {
    test('it says Coresmith leaves that server alone and does not promise localhost only', async ({ page }) => {
        await gotoDatabase(page, 'forge-01', 'legacy_reports')

        await expect(page.getByTestId('external-database-note')).toContainText(
            'It never reconfigures, restarts or removes that server'
        )
        await expect(page.getByRole('main')).toContainText('existing server')
        await expect(page.getByRole('main')).not.toContainText('localhost only')
    })
})

test.describe('database passwords', () => {
    test('a password is shown once, joins the connection URL, and is never offered again', async ({
        page
    }, testInfo) => {
        const name = own(testInfo, 'reveal', '_')

        await gotoDatabase(page, 'bench-01', name)

        await expect(page.getByTestId('database-password')).toHaveCount(0)
        await expect(page.getByTestId('database-password-note')).toHaveText(
            'The password can be shown once, then only rotating gives you a new one. Both are recorded in the audit log.'
        )

        const password = await showPassword(page)

        await expect(page.getByTestId('database-url')).toContainText(`mysql://${name}:${password}@`)
        await expect(page.getByTestId('database-password-note')).toHaveText(
            "Copy it now. It isn't shown again; rotate it if you lose it."
        )
        await expect(page.getByRole('button', { name: 'Copy password' })).toBeVisible()
        await expect(page.getByRole('button', { name: 'Copy URL' })).toBeVisible()

        await gotoDatabase(page, 'bench-01', name)

        await expect(page.getByTestId('database-password')).toHaveCount(0)
        await expect(page.getByTestId('database-url')).not.toContainText(password)
        await expect(page.getByRole('button', { name: 'Show password' })).toHaveCount(0)
        await expect(page.getByTestId('database-password-note')).toHaveText(
            'The password was shown once and is encrypted at rest. Rotate it if you lose it.'
        )
        await expect(page.getByRole('button', { name: 'Rotate password' })).toBeVisible()
    })

    test('rotating asks first, and a server Coresmith cannot reach changes nothing', async ({ page }) => {
        await gotoDatabase(page, 'vault-01', 'vault_production')

        await page.getByRole('button', { name: 'Rotate password' }).click()
        await expect(dialog(page)).toContainText('Rotate the password of vault_production?')
        await expect(dialog(page)).toContainText(
            'Apps using the current password lose access until you give them the new one.'
        )
        await dialog(page).getByRole('button', { name: 'Rotate it' }).click()

        await expect(toast(page)).toContainText(
            "Coresmith couldn't change the password on vault-01, so the old one still works. Check the server is online, then try again."
        )
        await expect(dialog(page)).toHaveCount(0)
        await expect(page.getByTestId('database-password')).toHaveCount(0)
        await expect(page.getByTestId('database-password-note')).toHaveText(
            'The password can be shown once, then only rotating gives you a new one. Both are recorded in the audit log.'
        )
    })

    test('a database lists the apps connected to it, and rotating names the ones Coresmith updates', async ({
        page
    }) => {
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        const connected = page.getByTestId('connected-apps')

        await expect(connected).toContainText(
            'Their variables hold its password, so anyone who can edit their variables can read it.'
        )

        await page.getByRole('button', { name: 'Rotate password' }).click()
        await expect(dialog(page)).toContainText(
            'Coresmith gives the new password to atlas and restarts it, which takes a few seconds.'
        )
        await dialog(page).getByRole('button', { name: 'Keep it' }).click()

        await connected.getByRole('link', { name: 'atlas', exact: true }).click()
        await expect(page.getByRole('heading', { level: 1, name: 'atlas', exact: true })).toBeVisible()
    })

    test('moving off the shared Redis names the connected apps that restart', async ({ page }) => {
        await databaseShowing(page, { type: 'redis', port: 6379, has_password: false, shared_redis: true })
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        await page.getByRole('button', { name: 'Give it its own Redis' }).click()

        await expect(dialog(page)).toContainText(
            'Coresmith gives the new port and password to atlas and restarts it, which takes a few seconds.'
        )
    })

    test('a database Coresmith could not create says so, and trying again starts it over', async ({
        page
    }, testInfo) => {
        const name = own(testInfo, 'stuck', '_')

        await gotoDatabase(page, 'bench-01', name)

        const banner = page.getByTestId('database-not-created')

        await expect(banner).toContainText(
            `Coresmith couldn't create ${name} on bench-01. Check the server is online, then try again.`
        )
        await expect(page.getByRole('button', { name: /Back up now|password/ })).toHaveCount(0)
        await banner.getByRole('button', { name: 'Try again' }).click()

        await expect(toast(page)).toContainText(`Creating ${name} again.`)
        await expect(banner).toHaveCount(0)
        await expect(page.getByTestId('database-creating')).toHaveText(
            "Coresmith is creating it on bench-01. This page updates when it's ready."
        )
        await expect(page.getByRole('button', { name: /Back up now|password/ })).toHaveCount(0)
    })

    test('a page left open while a database is created fills in by itself', async ({ page }) => {
        let creating = true
        await withProps(page, /\/databases\/[\w.-]+$/, (props) => {
            if (creating) {
                Object.assign(props.database as Record<string, unknown>, { status: 'creating' })
                Object.assign(props.can as Record<string, unknown>, { backup: false })
                Object.assign(props, { data_href: null, engine: null, version: null, extensions: null, users: null })
            }
        })
        await gotoDatabase(page, 'forge-01', 'atlas_production')
        await expect(page.getByTestId('database-creating')).toBeVisible()
        await expect(page.getByTestId('browse-data')).toHaveCount(0)
        await expect(page.getByRole('button', { name: /Back up now|password/ })).toHaveCount(0)

        creating = false
        await expect(page.getByTestId('browse-data')).toBeVisible()
        await expect(page.getByTestId('database-creating')).toHaveCount(0)
        await expect(page.getByRole('button', { name: 'Back up now' }).first()).toBeVisible()
        await expect(page.getByRole('button', { name: 'Rotate password' })).toBeVisible()
    })

    test('the databases tab says which databases are still being created and which could not be', async ({ page }) => {
        await gotoServerTab(page, 'bench-01', 'Databases')

        await expect(databaseRow(page, 'fresh_db')).toContainText('Creating')
        await expect(databaseRow(page, 'broken_db')).toContainText('Not created')
    })

    test('a Redis database on the shared instance says it has no password and offers none', async ({ page }) => {
        await databaseShowing(page, { type: 'redis', port: 6379, has_password: false, shared_redis: true })
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        await expect(page.getByTestId('shared-redis-note')).toHaveText(
            "It has no password, so every app on forge-01 can read and change what's in it."
        )
        await expect(page.getByTestId('database-url')).toHaveText(/^redis:\/\/[^@]+:6379$/)
        await expect(page.getByRole('main')).toContainText('No user of its own. Every app on forge-01 shares it.')
        await expect(page.getByRole('button', { name: 'Show password' })).toHaveCount(0)
        await expect(page.getByRole('button', { name: 'Rotate password' })).toHaveCount(0)
    })

    test.describe('accessibility', () => {
        test.use({ reducedMotion: 'reduce' })

        for (const theme of ['light', 'dark'] as const) {
            test(`a paged list of databases has no serious or critical violations in ${theme}`, async ({ page }) => {
                await useTheme(page, theme)
                await gotoServerTab(page, 'full-01', 'Databases')
                await expect(page.getByTestId('pager')).toBeVisible()

                expect(await blockingViolations(page), `paged databases in ${theme}`).toEqual([])
            })

            test(`a shown password and the rotate dialog have no serious or critical violations in ${theme}`, async ({
                page
            }) => {
                await useTheme(page, theme)
                await withInertia(page, /\/databases\/[\w.-]+$/, (body) => {
                    body.flash = { ...body.flash, databasePassword: 'Kq3vX9pLm2Rt7Yw4Zb8Nc1Hd' }
                })
                await gotoDatabase(page, 'forge-01', 'atlas_production')
                await expect(page.getByTestId('database-password')).toHaveText('password Kq3vX9pLm2Rt7Yw4Zb8Nc1Hd')
                expect(await blockingViolations(page), `shown password in ${theme}`).toEqual([])

                await page.getByRole('button', { name: 'Rotate password' }).click()
                await expect(dialog(page)).toBeVisible()
                expect(await blockingViolations(page), `rotate dialog in ${theme}`).toEqual([])
            })

            test(`a database Coresmith could not create has no serious or critical violations in ${theme}`, async ({
                page
            }) => {
                await useTheme(page, theme)
                await gotoDatabase(page, 'bench-01', 'broken_db')
                await expect(page.getByTestId('database-not-created')).toBeVisible()

                expect(await blockingViolations(page), `not created banner in ${theme}`).toEqual([])
            })

            test(`creating a Redis database has no serious or critical violations in ${theme}`, async ({ page }) => {
                await useTheme(page, theme)
                await gotoServerTab(page, 'anvil-01', 'Databases')
                await page.getByRole('link', { name: 'Create a database' }).click()
                await page.getByLabel('Engine').selectOption('redis')
                await expect(page.getByTestId('redis-instance-note')).toBeVisible()

                expect(await blockingViolations(page), `redis form in ${theme}`).toEqual([])
            })

            test(`the delete dialog has no serious or critical violations in ${theme}`, async ({ page }) => {
                await useTheme(page, theme)
                await gotoDatabase(page, 'forge-01', 'atlas_production')
                await page.getByRole('button', { name: 'Delete this database' }).click()
                await dialog(page).getByLabel('Type atlas_production to confirm').fill('atlas_production')

                expect(await blockingViolations(page), `delete dialog in ${theme}`).toEqual([])
            })
        }
    })
})

test.describe('backups and restore', () => {
    const rows = [
        { stamp: '20261111020000', when: 'Nov 11, 02:00', size: '2 KB', on_server: true, in_s3: true },
        { stamp: '20261110023000', when: 'Nov 10, 02:30', size: '1.5 MB', on_server: true, in_s3: false },
        { stamp: '20261109023000', when: 'Nov 9, 02:30', size: '1.4 MB', on_server: false, in_s3: true }
    ]

    async function dialogSettled(page: Page) {
        await dialog(page).evaluate((element) =>
            Promise.all(element.getAnimations({ subtree: true }).map((animation) => animation.finished))
        )
    }

    async function backupsShowing(
        page: Page,
        props: Record<string, unknown> | ((current: Record<string, unknown>) => Record<string, unknown>) = {}
    ) {
        await withProps(page, /\/databases\/[\w.-]+(\/take-over)?$/, (current) => {
            current.backups = { rows, server_error: null, s3_error: null }
            current.offsite = { sent: 'today 02:30', error: null }
            current.restore = null
            current.apps = [
                { id: 'app-storefront', name: 'atlas', uses: true, running: true },
                { id: 'app-relay', name: 'relay', uses: false, running: true },
                { id: 'app-ledger', name: 'ledger', uses: true, running: false }
            ]
            current.can = { ...(current.can as Record<string, unknown>), restore: true, backup: true }
            Object.assign(current, typeof props === 'function' ? props(current) : props)
        })
    }

    test('the Backups card lists dumps on the server and copies in S3', async ({ page }) => {
        await backupsShowing(page)
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        const card = page.getByTestId('backups-card')
        await expect(card.getByTestId('backups-schedule')).toHaveText(
            'Coresmith backs up atlas_production every night at 02:30 and keeps the newest 7 on forge-01, with a copy of each in S3. Restoring replaces everything in atlas_production.'
        )
        await expect(card.getByTestId('backup-error')).toHaveCount(0)
        await expect(card.getByTestId('backup-row')).toHaveText([
            'Nov 11, 02:00 · 2 KB · on forge-01 and in S3 Restore',
            'Nov 10, 02:30 · 1.5 MB · on forge-01 Restore',
            'Nov 9, 02:30 · 1.4 MB · in S3 Restore'
        ])
    })

    test('backups Coresmith has already listed show without asking the server again', async ({ page }) => {
        await gotoDatabase(page, 'bench-01', 'bench_archive')

        await expect(page.getByTestId('backups-card').getByTestId('backup-row')).toHaveText([
            'Dec 1, 02:30 · 1.4 MB · on bench-01 Restore',
            'Nov 30, 02:30 · 2 KB · on bench-01 Restore'
        ])
        await expect(page.getByTestId('backups-loading')).toHaveCount(0)
    })

    test('no backups explains and offers Back up now', async ({ page }) => {
        await backupsShowing(page, { backups: { rows: [], server_error: null, s3_error: null } })
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        const card = page.getByTestId('backups-card')
        await expect(card.getByTestId('backups-empty')).toHaveText(
            'No backups yet. The first one runs tonight at 02:30.'
        )
        await expect(card.getByRole('button', { name: 'Back up now' })).toBeVisible()
    })

    test('a database kept on its own server says when it was last backed up', async ({ page }) => {
        await backupsShowing(page, {
            offsite: null,
            schedule: { every: 'night', kept: 7, last: 'today 02:31', error: null }
        })
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        await expect(page.getByTestId('backup-status')).toHaveText('Last backed up today 02:31')
        await expect(page.getByTestId('offsite-status')).toHaveCount(0)
        await expect(page.getByTestId('backups-schedule')).toContainText('keeps the newest 7 on forge-01.')
    })

    test('an hourly schedule, and a backup that went wrong, are on the card', async ({ page }) => {
        const error =
            "There isn't room on forge-01 for a backup of atlas_production: it would fill the disk past 85%. Free some space on it, then back up again."

        await backupsShowing(page, { schedule: { every: 'hour', kept: 7, last: null, error } })
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        const card = page.getByTestId('backups-card')
        await expect(card.getByTestId('backups-schedule')).toContainText(
            'Coresmith backs up atlas_production at half past every hour and keeps the newest 7 on forge-01'
        )
        await expect(card.getByTestId('backup-error')).toHaveText(error)
    })

    test('a database that stopped being backed up says so in the list and on its page', async ({ page }) => {
        const error =
            'The last backup of atlas_production is from Dec 14, 02:31, and there should be a newer one. Check that forge-01 is online, then back up now.'

        await withProps(page, /\/servers\/forge-01\/databases$/, (props) => {
            const rows = props.databases as { name: string; backups_failing: boolean }[]
            rows.find((row) => row.name === 'atlas_production')!.backups_failing = true
        })
        await gotoServerTab(page, 'forge-01', 'Databases')

        await expect(databaseRow(page, 'atlas_production')).toContainText('Not backed up')
        await expect(databaseRow(page, 'ledger_production')).toContainText('Ready')

        await withProps(page, /\/databases\/atlas_production$/, (props) => {
            props.database = { ...(props.database as object), backups_failing: true }
            props.schedule = { every: 'night', kept: 7, last: 'Dec 14, 02:31', error }
        })
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        await expect(page.getByRole('main')).toContainText('Not backed up')
        await expect(page.getByTestId('backup-error')).toHaveText(error)
    })

    test('an unreachable server is named and S3 copies still show', async ({ page }) => {
        await backupsShowing(page, {
            backups: {
                rows: [rows[2]],
                server_error: "Coresmith couldn't reach forge-01 to list its backups.",
                s3_error: null
            }
        })
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        const card = page.getByTestId('backups-card')
        await expect(card.getByTestId('backups-server-error')).toHaveText(
            "Coresmith couldn't reach forge-01 to list its backups."
        )
        await expect(card.getByTestId('backup-row')).toHaveText(['Nov 9, 02:30 · 1.4 MB · in S3 Restore'])
    })

    test('while the list is on its way, the card says so', async ({ page }) => {
        await backupsShowing(page, { backups: null })
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        await expect(page.getByTestId('backups-loading')).toHaveText('Listing backups…')
    })

    test('the restore step copies the name to paste into the field', async ({ page }) => {
        await captureClipboard(page)
        await backupsShowing(page)
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        await page.getByRole('button', { name: 'Restore the backup from Nov 10, 02:30' }).click()
        await dialog(page).getByRole('button', { name: 'Continue' }).click()
        await expect(dialog(page).getByRole('heading', { name: 'Type atlas_production to restore it.' })).toBeVisible()
        await dialog(page).getByRole('button', { name: 'Copy name' }).click()

        await expect(dialog(page).getByRole('button', { name: 'Copied' })).toBeVisible()
        expect(await clipboardText(page)).toBe('atlas_production')
    })

    test('restoring takes two steps and names what is lost', async ({ page }) => {
        await backupsShowing(page)
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        await page.getByRole('button', { name: 'Restore the backup from Nov 10, 02:30' }).click()
        await expect(
            dialog(page).getByRole('heading', { name: 'Restore atlas_production from Nov 10, 02:30?' })
        ).toBeVisible()
        await expect(dialog(page)).toContainText(
            'Everything in atlas_production is replaced with the backup from Nov 10, 02:30. Changes since then are lost.'
        )
        await expect(dialog(page)).toContainText(
            'Coresmith backs up atlas_production as it is now first, so you can go back.'
        )
        await expect(dialog(page).getByLabel('atlas')).toBeChecked()
        await expect(dialog(page).getByLabel('relay')).not.toBeChecked()
        await expect(dialog(page).getByLabel('ledger')).toHaveCount(0)
        await expect(dialog(page)).toContainText("Visitors see the maintenance page and workers stop until it's done.")

        await dialog(page).getByLabel('relay').click()
        await dialog(page).getByRole('button', { name: 'Continue' }).click()

        await expect(dialog(page).getByRole('heading', { name: 'Type atlas_production to restore it.' })).toBeVisible()
        const restore = dialog(page).getByRole('button', { name: 'Restore atlas_production' })
        await expect(restore).toBeDisabled()
        await dialog(page).getByLabel('Type atlas_production to restore it').fill('atlas_productio')
        await expect(restore).toBeDisabled()
        await dialog(page).getByLabel('Type atlas_production to restore it').fill('atlas_production')

        await page.route('**/databases/*/restore', (route) =>
            route.fulfill({ status: 409, headers: { 'x-inertia-location': page.url() } })
        )
        const sent = page.waitForRequest((request) => request.url().endsWith('/restore') && request.method() === 'POST')
        const reloaded = page.waitForEvent('load')
        await restore.click()

        expect((await sent).postDataJSON()).toEqual({
            stamp: '20261110023000',
            name: 'atlas_production',
            stop: ['app-storefront', 'app-relay']
        })
        await reloaded
    })

    test('a refused restore says why and keeps the chosen apps', async ({ page }) => {
        await backupsShowing(page)
        await gotoDatabase(page, 'forge-01', 'atlas_production')
        await page.getByRole('button', { name: 'Restore the backup from Nov 10, 02:30' }).click()
        await dialog(page).getByLabel('atlas').click()
        await dialog(page).getByLabel('relay').click()
        await dialog(page).getByRole('button', { name: 'Continue' }).click()
        await dialog(page).getByLabel('Type atlas_production to restore it').fill('atlas_production')
        await dialog(page).getByRole('button', { name: 'Restore atlas_production' }).click()

        await expect(dialog(page)).toContainText(
            'Only apps on forge-01, or connected to atlas_production, can be stopped.'
        )
        await expect(dialog(page).getByLabel('atlas')).not.toBeChecked()
        await expect(dialog(page).getByLabel('relay')).toBeChecked()
    })

    test('cancelling either step restores nothing', async ({ page }) => {
        await backupsShowing(page)
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        await page.getByRole('button', { name: 'Restore the backup from Nov 11, 02:00' }).click()
        await dialog(page).getByRole('button', { name: 'Cancel' }).click()
        await expect(dialog(page)).toHaveCount(0)

        await page.getByRole('button', { name: 'Restore the backup from Nov 11, 02:00' }).click()
        await dialog(page).getByRole('button', { name: 'Continue' }).click()
        await expect(dialog(page).getByRole('heading', { name: 'Type atlas_production to restore it.' })).toBeVisible()
        await dialog(page).getByRole('button', { name: 'Cancel' }).click()
        await expect(dialog(page)).toHaveCount(0)
    })

    test('a backup can become a new database, and the one in use stays as it is', async ({ page }) => {
        await backupsShowing(page, {
            can: { viewCredentials: true, backup: true, delete: true, restore: true, copy: true, retry: false }
        })
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        await page.getByRole('button', { name: 'More for the backup from Nov 11, 02:00' }).click()
        await page.getByRole('menuitem', { name: 'Restore as a new database' }).click()

        await expect(
            dialog(page).getByRole('heading', { name: 'Restore the backup from Nov 11, 02:00 as a new database?' })
        ).toBeVisible()
        await expect(dialog(page)).toContainText('atlas_production and the apps using it stay as they are.')

        const asked = page.waitForRequest((request) => request.method() === 'POST' && /\/copy$/.test(request.url()))
        await dialog(page).getByRole('button', { name: 'Create the database' }).click()

        expect((await asked).postDataJSON()).toMatchObject({ stamp: '20261111020000' })
        await expect(toast(page)).toContainText("Coresmith couldn't reach forge-01 to list its backups.", {
            timeout: 20_000
        })
        await expect(dialog(page)).toHaveCount(0)
    })

    test('a backup in S3 can go to another server, and one that is not says so', async ({ page }) => {
        await backupsShowing(page, (current) => ({
            can: { viewCredentials: true, backup: true, delete: true, restore: true, copy: true, retry: false },
            restore_places: [
                {
                    id: (current.server as { id: string } | undefined)?.id ?? '',
                    name: 'forge-01',
                    reason: "isn't answering"
                },
                { id: '01k0000000000000000000000a', name: 'forge-02', reason: null },
                {
                    id: '01k0000000000000000000000b',
                    name: 'web-01',
                    reason: 'has PostgreSQL 16, and this needs 18 or newer'
                }
            ]
        }))
        await gotoDatabase(page, 'forge-01', 'atlas_production')
        const ask = async (when: string) => {
            await page.getByRole('button', { name: `More for the backup from ${when}` }).click()
            await page.getByRole('menuitem', { name: 'Restore as a new database' }).click()
        }

        await ask('Nov 10, 02:30')
        const server = dialog(page).getByLabel('Make it on')
        await expect(server.getByRole('option', { name: "forge-02 (this backup isn't in S3)" })).toBeDisabled()
        await expect(dialog(page).getByRole('button', { name: 'Create the database' })).toBeDisabled()
        await dialog(page).getByRole('button', { name: 'Cancel' }).click()

        await ask('Nov 11, 02:00')
        await expect(server).toHaveValue('01k0000000000000000000000a')
        await expect(dialog(page)).toContainText("forge-01 isn't answering.")
        await expect(server.getByRole('option', { name: "forge-01 (isn't answering)" })).toBeDisabled()
        await expect(
            server.getByRole('option', { name: 'web-01 (has PostgreSQL 16, and this needs 18 or newer)' })
        ).toBeDisabled()
        expect(await blockingViolations(page)).toEqual([])
        await noSidewaysScroll(page)

        const asked = page.waitForRequest((request) => request.method() === 'POST' && /\/copy$/.test(request.url()))
        await dialog(page).getByRole('button', { name: 'Create the database' }).click()
        expect((await asked).postDataJSON()).toEqual({ stamp: '20261111020000', on: '01k0000000000000000000000a' })
        await expect(dialog(page)).toContainText('Pick a server from the list.')
    })

    test('a server that is away says so, and points at the copies', async ({ page }) => {
        await backupsShowing(page, (current) => ({
            database: { ...(current.database as Record<string, unknown>), status: 'away' },
            can: { viewCredentials: true, backup: true, delete: true, restore: true, copy: true, retry: false },
            restore_places: [
                { id: 'here', name: 'forge-01', reason: "isn't answering" },
                { id: '01k0000000000000000000000a', name: 'forge-02', reason: null }
            ]
        }))
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        await expect(main(page).getByText('Unreachable', { exact: true })).toBeVisible()
        await expect(page.getByRole('button', { name: 'Back up now' }).first()).toBeDisabled()
        const notice = page.getByTestId('server-away')
        await expect(notice).toContainText(
            "forge-01 isn't answering. If it's gone, make atlas_production again on another server, from its newest backup."
        )
        expect(await blockingViolations(page)).toEqual([])
        await noSidewaysScroll(page)
        await notice.getByRole('link', { name: 'Go to its backups' }).click()
        await expect(page.getByTestId('backups-card')).toBeInViewport()
    })

    const switching = (name: string, more: Record<string, unknown> = {}) => ({
        name,
        href: `/servers/forge-01/apps/${name}`,
        state: null,
        error: null,
        away: null,
        ...more
    })

    test('a finished copy takes the apps of the first database over, one by one', async ({ page }) => {
        let apps = [switching('atlas'), switching('relay')]
        page.on('request', (request) => {
            if (request.url().endsWith('/take-over')) {
                apps = apps.map(({ name }) => switching(name, { state: 'switching' }))
            }
        })
        await backupsShowing(page, () => ({
            restore: {
                state: 'done',
                when: 'Nov 11, 02:00',
                step: null,
                error: null,
                copy_of: 'atlas_production',
                apps
            }
        }))
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        const status = page.getByTestId('restore-status')
        await expect(status).toContainText('ledger_production holds the Nov 11, 02:00 backup of atlas_production.')
        await expect(status).toContainText('atlas and relay still use atlas_production.')
        expect(await blockingViolations(page)).toEqual([])
        await noSidewaysScroll(page)

        await status.getByRole('button', { name: 'Switch to ledger_production' }).click()
        await expect(
            dialog(page).getByRole('heading', { name: 'Switch atlas and relay to ledger_production?' })
        ).toBeVisible()
        await expect(dialog(page)).toContainText("An app that doesn't start goes back to atlas_production.")
        await expect(dialog(page)).toContainText(
            "Anything saved in atlas_production since Nov 11, 02:00 isn't in ledger_production."
        )
        await dialogSettled(page)
        expect(await blockingViolations(page)).toEqual([])

        const asked = page.waitForRequest((request) => /\/take-over$/.test(request.url()))
        await dialog(page).getByRole('button', { name: 'Switch to ledger_production' }).click()
        expect((await asked).method()).toBe('POST')
        await expect(dialog(page)).toHaveCount(0)
        await expect(status).toContainText('Switching atlas and relay to ledger_production.')
        await expect(status).toBeFocused()
        await expect(status.getByRole('button')).toHaveCount(0)
        await expect(status.locator('svg')).not.toHaveCSS('stroke', 'none')
        expect(await blockingViolations(page)).toEqual([])

        apps = [switching('relay', { state: 'failed', error: "It didn't start. It uses atlas_production again." })]
        await expect(status).toContainText('atlas uses ledger_production now.', { timeout: 10_000 })
        await expect(status.getByTestId('not-switched')).toHaveText(
            "relay didn't switch. It didn't start. It uses atlas_production again."
        )
        expect(await blockingViolations(page)).toEqual([])
        await noSidewaysScroll(page)

        await status.getByRole('button', { name: 'Try again' }).click()
        await expect(status).toContainText('Switching relay to ledger_production. It restarts with the new address.')
        await expect(status).toBeFocused()

        apps = []
        await expect(status).toContainText('atlas and relay use ledger_production now.', { timeout: 10_000 })
        await expect(status.getByRole('button')).toHaveCount(0)
    })

    test('an app whose server is away gets the copy for when it runs again', async ({ page }) => {
        await backupsShowing(page, {
            restore: {
                state: 'done',
                when: 'Nov 11, 02:00',
                step: null,
                error: null,
                copy_of: 'atlas_production',
                apps: [switching('atlas', { away: 'forge-01' }), switching('relay')]
            }
        })
        await gotoDatabase(page, 'forge-01', 'ledger_production')
        await page.getByTestId('restore-status').getByRole('button', { name: 'Switch to ledger_production' }).click()

        await expect(dialog(page)).toContainText(
            "Coresmith gives relay the new address and password, then restarts it. If it doesn't start, it goes back to atlas_production."
        )
        await expect(dialog(page)).toContainText(
            "forge-01 isn't answering, so atlas gets the new address and password for when it runs again. To bring it back sooner, move it to another server after this."
        )
        await dialogSettled(page)
        await noSidewaysScroll(page)
        expect(await blockingViolations(page)).toEqual([])
    })

    test('a backup is downloaded from its menu, by someone who may see the password', async ({ page }) => {
        await backupsShowing(page, {
            can: { viewCredentials: true, backup: true, delete: true, restore: true, copy: true, retry: false }
        })
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        const asked = page.waitForRequest((request) => /\/backups\/20261111020000$/.test(request.url()))
        await page.getByRole('button', { name: 'More for the backup from Nov 11, 02:00' }).click()
        await page.getByRole('menuitem', { name: 'Download' }).click()
        await asked
    })

    test('someone who may neither copy nor download gets no menu', async ({ page }) => {
        await backupsShowing(page, {
            can: { viewCredentials: false, backup: false, delete: false, restore: false, copy: false, retry: false }
        })
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        await expect(page.getByTestId('backup-row').first()).toBeVisible()
        await expect(page.getByRole('button', { name: /^More for the backup/ })).toHaveCount(0)
    })

    test('a new database says what it is being filled with', async ({ page }) => {
        const filling = {
            when: 'Nov 11, 02:00',
            step: 'restoring',
            error: null,
            copy_of: 'atlas_production',
            apps: []
        }

        await backupsShowing(page, { restore: { ...filling, state: 'running' } })
        await gotoDatabase(page, 'forge-01', 'ledger_production')

        await expect(page.getByTestId('restore-status')).toContainText(
            'Filling ledger_production from the Nov 11, 02:00 backup of atlas_production.'
        )
        await expect(page.getByTestId('restore-status')).toContainText('Loading the backup.')
    })

    test('a running restore shows its progress and a failed one says why', async ({ page }) => {
        await backupsShowing(page, {
            restore: { state: 'running', when: 'Nov 10, 02:30', step: 'restoring', error: null }
        })
        await gotoDatabase(page, 'forge-01', 'atlas_production')

        const status = page.getByTestId('restore-status')
        await expect(status).toContainText('Restoring atlas_production from Nov 10, 02:30…')
        await expect(status).toContainText("Replacing what's in atlas_production.")
        await expect(page.getByRole('button', { name: 'Restore the backup from Nov 11, 02:00' })).toBeDisabled()
        await expect(page.getByRole('button', { name: 'Back up now' }).first()).toBeDisabled()
        await page.unrouteAll({ behavior: 'ignoreErrors' })

        await backupsShowing(page, {
            restore: {
                state: 'failed',
                when: 'Nov 10, 02:30',
                step: null,
                error: "Coresmith couldn't restore the backup from Nov 10, 02:30, so it put back the copy it took first. ERROR 1064"
            }
        })
        await page.reload()

        await expect(page.getByTestId('restore-status')).toHaveText(
            "Coresmith couldn't restore the backup from Nov 10, 02:30, so it put back the copy it took first. ERROR 1064"
        )
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the Backups card and both restore steps have no serious or critical violations in ${theme}`, async ({
            page
        }) => {
            await useTheme(page, theme)
            await backupsShowing(page, {
                restore: { state: 'done', when: 'Nov 9, 02:30', step: null, error: null }
            })
            await gotoDatabase(page, 'forge-01', 'atlas_production')
            await expect(page.getByTestId('backup-row').first()).toBeVisible()
            expect(await blockingViolations(page), `backups card in ${theme}`).toEqual([])

            await page.getByRole('button', { name: 'Restore the backup from Nov 10, 02:30' }).click()
            await expect(dialog(page)).toBeVisible()
            await dialogSettled(page)
            expect(await blockingViolations(page), `restore step 1 in ${theme}`).toEqual([])

            await dialog(page).getByRole('button', { name: 'Continue' }).click()
            await expect(
                dialog(page).getByRole('heading', { name: 'Type atlas_production to restore it.' })
            ).toBeVisible()
            expect(await blockingViolations(page), `restore step 2 in ${theme}`).toEqual([])
        })
    }
})

test.describe('the SQLite files of an app', () => {
    const row = { stamp: '20261111020000', when: 'Nov 11, 02:00', size: '4 MB', on_server: true, in_s3: false }

    async function filesShowing(page: Page, props: Record<string, unknown> = {}) {
        await withProps(page, /\/databases\/[\w.-]+$/, (current) => {
            current.backups = { rows: [row], server_error: null, s3_error: null }
            Object.assign(current, props)
        })
    }

    test('they are on the Databases tab, with a page that lists the files and the backups', async ({ page }) => {
        await filesShowing(page)
        await gotoServerTab(page, 'outpost-01', 'Databases')
        await expect(databaseRow(page, 'relay-edge.sqlite')).toContainText('Ready')
        await expect(page.getByTestId('databases-notes')).toHaveText(
            'SQLite databases are files that only their app can open.'
        )
        await noSidewaysScroll(page)

        await gotoDatabase(page, 'outpost-01', 'relay-edge.sqlite')

        await expect(page.getByTestId('sqlite-file')).toHaveText([
            /storage\/relay\.db\s*18\sMB/,
            /storage\/sessions\.sqlite\s*88\sKB/
        ])
        await expect(page.getByTestId('sqlite-card')).toContainText(
            "relay-edge.sqlite is Coresmith's name for these files. relay-edge keeps them through every deploy, and each backup has a copy of every one."
        )
        await expect(page.getByTestId('backup-row')).toHaveCount(1)
        await expect(page.getByRole('heading', { name: 'Connection', exact: true })).toHaveCount(0)
        await expect(page.getByRole('heading', { name: 'Danger zone' })).toHaveCount(0)
        await noSidewaysScroll(page)

        await page.getByRole('link', { name: 'relay-edge', exact: true }).first().click()
        await expect(page.getByRole('heading', { level: 1, name: 'relay-edge', exact: true })).toBeVisible()
    })

    test('the app says when they were backed up and leads to the backups', async ({ page }, testInfo) => {
        test.skip(testInfo.project.name.startsWith('mobile'), 'The phone layout has no Environment card')

        await gotoApplication(page, 'outpost-01', 'relay-edge')
        await expect(page.getByTestId('sqlite-backups')).toContainText('Its SQLite files were last backed up')
        await page.getByRole('link', { name: 'See the backups' }).click()
        await expect(page.getByRole('heading', { level: 1, name: 'relay-edge.sqlite' })).toBeVisible()
    })

    test('restoring says the app stops, and asks nothing about other apps', async ({ page }) => {
        await filesShowing(page)
        await gotoDatabase(page, 'outpost-01', 'relay-edge.sqlite')
        await page.getByRole('button', { name: 'Restore the backup from Nov 11, 02:00' }).click()

        await expect(dialog(page).getByTestId('restore-stops')).toHaveText(
            "relay-edge stops until it's done, and visitors see the maintenance page."
        )
        await expect(dialog(page).getByTestId('restore-apps')).toHaveCount(0)
    })

    test('files that went missing can be restored, or left behind', async ({ page }) => {
        await filesShowing(page, {
            sqlite: { app: 'relay-edge', href: '/dashboard', running: true, files: [], more: 0, rails: false },
            can: { viewCredentials: true, backup: true, delete: true, restore: true, copy: false, retry: false }
        })
        await gotoDatabase(page, 'outpost-01', 'relay-edge.sqlite')

        await expect(page.getByTestId('sqlite-missing')).toHaveText(
            "Coresmith found none of relay-edge's SQLite files on outpost-01."
        )
        await page.getByRole('button', { name: 'Stop its backups' }).click()
        await expect(dialog(page).getByRole('heading', { name: 'Stop backing up relay-edge.sqlite?' })).toBeVisible()
        await dialog(page).getByRole('button', { name: 'Keep them' }).click()
        await expect(dialog(page)).toHaveCount(0)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the page has no serious or critical violations in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await filesShowing(page)
            await gotoDatabase(page, 'outpost-01', 'relay-edge.sqlite')
            await expect(page.getByTestId('backup-row')).toHaveCount(1)
            expect(await blockingViolations(page), `SQLite page in ${theme}`).toEqual([])
        })
    }
})

test.describe('the shared Redis', () => {
    test('a database on it is offered a Redis of its own, and a server Coresmith cannot reach keeps it shared', async ({
        page
    }) => {
        await gotoDatabase(page, 'vault-01', 'vault_cache')

        await page.getByRole('button', { name: 'Give it its own Redis' }).click()
        await expect(dialog(page)).toContainText('Give vault_cache a Redis of its own?')
        await expect(dialog(page)).toContainText(
            "What's in the shared Redis stays there: queued jobs, sessions and cached values don't move."
        )
        await dialog(page).getByRole('button', { name: 'Give it its own Redis' }).click()

        await expect(toast(page)).toContainText(
            "Coresmith couldn't start a Redis of its own for vault_cache on vault-01, so it's still on the shared Redis. Check the server is online, then try again."
        )
        await expect(page.getByTestId('shared-redis-note')).toBeVisible()
    })

    test('the Databases tab counts the databases still on it', async ({ page }) => {
        await gotoServerTab(page, 'vault-01', 'Databases')

        await expect(page.getByTestId('shared-redis')).toHaveText(
            "1 Redis database still uses the shared Redis on port 6379, which has no password, so every app on vault-01 can read and change what's in it. Give each one a Redis of its own from its page."
        )
        await expect(page.getByRole('button', { name: 'Turn off the shared Redis' })).toHaveCount(0)
    })

    test('an unused shared Redis is offered to be turned off, and a server Coresmith cannot reach keeps it on', async ({
        page
    }) => {
        await gotoServerTab(page, 'vault-02', 'Databases')

        await expect(page.getByTestId('shared-redis')).toContainText(
            'No database uses the shared Redis on port 6379 any more, but it still answers without a password.'
        )
        await page.getByRole('button', { name: 'Turn off the shared Redis' }).click()
        await expect(dialog(page)).toContainText('Turn off the shared Redis on vault-02?')
        await dialog(page).getByRole('button', { name: 'Turn it off' }).click()

        await expect(toast(page)).toContainText(
            "Coresmith couldn't turn off the shared Redis on vault-02. Check the server is online, then try again."
        )
        await expect(page.getByRole('button', { name: 'Turn off the shared Redis' })).toBeVisible()
    })

    test.describe('accessibility', () => {
        test.use({ reducedMotion: 'reduce' })

        for (const theme of ['light', 'dark'] as const) {
            test(`the shared Redis card and its dialogs have no serious or critical violations in ${theme}`, async ({
                page
            }) => {
                await useTheme(page, theme)
                await gotoServerTab(page, 'vault-02', 'Databases')
                await page.getByRole('button', { name: 'Turn off the shared Redis' }).click()
                await expect(dialog(page)).toBeVisible()
                expect(await blockingViolations(page), `turn off dialog in ${theme}`).toEqual([])

                await gotoDatabase(page, 'vault-01', 'vault_cache')
                await page.getByRole('button', { name: 'Give it its own Redis' }).click()
                await expect(dialog(page)).toBeVisible()
                expect(await blockingViolations(page), `move dialog in ${theme}`).toEqual([])
            })
        }
    })
})

asMember('a deployer sees the shared Redis but cannot move a database off it or turn it off', async ({ page }) => {
    await gotoDatabase(page, 'vault-01', 'vault_cache')
    await expect(page.getByTestId('shared-redis-note')).toBeVisible()
    await expect(page.getByRole('button', { name: 'Give it its own Redis' })).toHaveCount(0)

    await gotoServerTab(page, 'vault-02', 'Databases')
    await expect(page.getByTestId('shared-redis')).toBeVisible()
    await expect(page.getByRole('button', { name: 'Turn off the shared Redis' })).toHaveCount(0)
})

asMember('a deployer sees how to connect but cannot show or rotate the password', async ({ page }) => {
    await gotoDatabase(page, 'forge-01', 'atlas_production')

    await expect(page.getByRole('heading', { name: 'Connection', exact: true })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Show password' })).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Rotate password' })).toHaveCount(0)
})
