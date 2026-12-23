import type { Page } from '@playwright/test'
import {
    blockingViolations,
    expect,
    expectWayBack,
    gotoApplication,
    main,
    own,
    REPOSITORY_READS,
    test,
    toast,
    useTheme
} from './support/fixtures'

const READ = {
    id: 'q4wz8nx2kd7vjc5bt3hmrf9ylp6sga0e',
    state: 'read',
    commit: '4b1d9e7c2a3f5e6d7c8b9a0f1e2d3c4b5a6f7e8d',
    verdict: 'ready',
    fields: { type: 'php', framework: 'laravel', js_runtime: null, web_directory: '/public', version: '8.4.25' },
    sources: { type: 'From composer.json', framework: 'laravel/framework 12.38.1 in composer.lock' },
    unsettled: {},
    blockers: []
}

function setupCard(page: Page) {
    return page.getByTestId('setup-card')
}

function branch(page: Page) {
    return page.getByLabel('Branch', { exact: true })
}

test.describe("an app's setup", () => {
    test('is changed from the app page, and the next deploy waits for a check of the new setup', async ({
        page
    }, testInfo) => {
        const app = own(testInfo, 'setup')
        const next = `release-${Date.now().toString(36)}`

        await gotoApplication(page, 'bench-01', app)
        await expect(setupCard(page)).toContainText('What Coresmith deploys and how. Changes apply on the next deploy.')
        await expect(setupCard(page)).toContainText(`github.com/monoventech/${app}`)
        await setupCard(page).getByRole('link', { name: 'Edit setup' }).click()

        await expect(main(page)).toContainText(`${app} on bench-01. Changes apply on the next deploy.`)
        await expect(page.getByRole('heading', { level: 1, name: 'Edit setup' })).toBeVisible()
        await expect(page.getByRole('textbox', { name: 'Repository', exact: true })).toHaveValue(
            `https://github.com/monoventech/${app}`
        )
        await expect(page.getByLabel('Name', { exact: true })).toHaveCount(0)
        await expect(page.getByLabel('Domain')).toHaveCount(0)
        await expectWayBack(page, app)

        await branch(page).fill(next)
        await page.getByRole('button', { name: 'Save setup' }).click()

        await expect(toast(page)).toContainText('Saved. Check the repository before the next deploy.')
        await expect(setupCard(page)).toContainText(new RegExp(`Branch\\s*${next}`))

        const banner = page.getByTestId('repository-check-banner')

        await expect(banner).toContainText(
            'The setup changed since Coresmith last read this repository, so the next deploy waits for a check.'
        )
        await expect(banner.getByRole('button', { name: 'Check the repository' })).toBeVisible()
        await expect(page.getByRole('button', { name: 'Deploy', exact: true })).toBeDisabled()
    })

    test('a branch git would refuse is refused next to the field and nothing is saved', async ({ page }, testInfo) => {
        await gotoApplication(page, 'bench-01', own(testInfo, 'setup'))
        await setupCard(page).getByRole('link', { name: 'Edit setup' }).click()
        await branch(page).fill('two words')
        await page.getByRole('button', { name: 'Save setup' }).click()

        await expect(branch(page)).toHaveAttribute('aria-invalid', 'true')
        await expect(main(page)).toContainText(
            'That is not a branch name Git accepts. Use something like main or release/2.0.'
        )
        await expect(branch(page)).toHaveValue('two words')
    })

    test('an app from GitHub shows its repository, which stays as it is', async ({ page }) => {
        await gotoApplication(page, 'bench-01', 'linked-app')
        await setupCard(page).getByRole('link', { name: 'Edit setup' }).click()

        const repository = page.getByTestId('setup-repository')

        await expect(repository).toContainText('monoventech/relay')
        await expect(repository).toContainText(
            'From GitHub on monoventech. To deploy a different repository, add it as a new app.'
        )
        await expect(page.getByRole('textbox', { name: 'Repository', exact: true })).toHaveCount(0)
        await expect(branch(page)).toHaveValue('trunk')
    })

    test('a repository it reads asks you to check the setup and save it, not to add the app', async ({
        page
    }, testInfo) => {
        await page.route(REPOSITORY_READS, (route) => route.fulfill({ json: READ }))
        await gotoApplication(page, 'bench-01', own(testInfo, 'setup'))
        await setupCard(page).getByRole('link', { name: 'Edit setup' }).click()

        const detection = page.getByTestId('stack-detection')

        await expect(detection).toContainText(
            'Filled in from the repository at 4b1d9e7. Check it, then save the setup.'
        )
        await expect(detection).not.toContainText('add the app')
    })

    test('a git@ app asks Coresmith to read its repository, naming the app', async ({ page }, testInfo) => {
        const app = own(testInfo, 'unchecked')
        const asked: URL[] = []

        await page.route(REPOSITORY_READS, (route) => {
            asked.push(new URL(route.request().url()))

            return route.fulfill({ json: READ })
        })
        await gotoApplication(page, 'bench-01', app)
        await setupCard(page).getByRole('link', { name: 'Edit setup' }).click()

        await expect(page.getByTestId('stack-detection')).toContainText(
            'Filled in from the repository at 4b1d9e7. Check it, then save the setup.'
        )
        expect(asked.at(-1)?.searchParams.get('repository_url')).toBe(`git@gitlab.com:acme/${app}.git`)
        expect(asked.at(-1)?.searchParams.get('application_id')).toMatch(/^[0-9a-hjkmnp-tv-z]{26}$/i)
    })

    test('a git@ app with no deploy key yet is told to save, then add the key from the app page', async ({
        page
    }, testInfo) => {
        await page.route(REPOSITORY_READS, (route) => route.fulfill({ json: { state: 'needs_key' } }))
        await gotoApplication(page, 'bench-01', own(testInfo, 'unchecked'))
        await setupCard(page).getByRole('link', { name: 'Edit setup' }).click()

        await expect(page.getByTestId('stack-detection')).toHaveText(
            "This app has no deploy key yet, so Coresmith can't read the repository here. Save, then add the key shown on the app page to the repository and check it there before the next deploy."
        )
    })

    test('a half-typed git@ address asks for no read until it is complete', async ({ page }, testInfo) => {
        await page.route(REPOSITORY_READS, (route) => route.fulfill({ json: READ }))
        await gotoApplication(page, 'bench-01', own(testInfo, 'unchecked'))
        await setupCard(page).getByRole('link', { name: 'Edit setup' }).click()

        const detection = page.getByTestId('stack-detection')
        const repository = page.getByRole('textbox', { name: 'Repository', exact: true })
        const asksFor = (url: string) =>
            page.waitForRequest(
                (request) =>
                    request.url().includes('/repository-stack?') &&
                    new URL(request.url()).searchParams.get('repository_url') === url,
                { timeout: 3_000 }
            )

        await expect(detection).toContainText('Filled in from the repository')

        const partial = asksFor('git@github.com')
        await repository.fill('git@github.com')
        await expect(partial).rejects.toThrow()
        await expect(detection).toHaveText('')

        const complete = asksFor('git@github.com:acme/other.git')
        await repository.fill('git@github.com:acme/other.git')
        await complete
        await expect(detection).toContainText('Filled in from the repository')
    })

    test('warns when config/database.yml leaves production databases without a file, so the app can switch to SQLite', async ({
        page
    }, testInfo) => {
        await page.route(REPOSITORY_READS, (route) =>
            route.fulfill({
                json: {
                    ...READ,
                    fields: {
                        type: 'ruby',
                        framework: 'rails',
                        js_runtime: null,
                        web_directory: null,
                        version: '3.4.7'
                    },
                    sources: { type: 'From Gemfile and Gemfile.lock', framework: 'rails 8.1.2 in Gemfile.lock' },
                    environment: {
                        example: null,
                        database: null,
                        database_setting: null,
                        sqlite: true,
                        unkept: ['primary', 'cache', 'queue'],
                        missing: ['primary', 'cache', 'queue'],
                        redis: false,
                        horizon: false
                    }
                }
            })
        )
        await gotoApplication(page, 'bench-01', own(testInfo, 'setup'))
        await setupCard(page).getByRole('link', { name: 'Edit setup' }).click()

        await expect(page.getByTestId('stack-detection')).toContainText('Filled in from the repository at 4b1d9e7.')
        await expect(page.getByLabel('Database', { exact: true })).toHaveValue('none')
        await expect(page.getByTestId('database-warning')).toHaveText(
            'config/database.yml leaves the primary, cache and queue databases without a file, so deploys stop at migrations. Pick SQLite, kept across deploys.'
        )
    })

    test('leaves out the database an .env.example asks for, since the app may use one set up by hand', async ({
        page
    }, testInfo) => {
        await page.route(REPOSITORY_READS, (route) =>
            route.fulfill({
                json: {
                    ...READ,
                    environment: {
                        example: '.env.example',
                        database: 'postgresql',
                        database_setting: 'DB_CONNECTION',
                        redis: false,
                        horizon: false
                    }
                }
            })
        )
        await gotoApplication(page, 'bench-01', own(testInfo, 'setup'))
        await setupCard(page).getByRole('link', { name: 'Edit setup' }).click()

        await expect(page.getByTestId('stack-detection')).toContainText('Filled in from the repository at 4b1d9e7.')
        await expect(page.getByLabel('Database', { exact: true })).toHaveValue('none')
        await expect(page.getByTestId('database-warning')).toHaveCount(0)
    })

    test('saves the setup of apps that run their own server and have no web root', async ({ page }) => {
        await page.route(REPOSITORY_READS, (route) => route.abort())

        for (const name of ['solid-jobs', 'celery-tasks']) {
            await gotoApplication(page, 'bench-01', name)
            await setupCard(page).getByRole('link', { name: 'Edit setup' }).click()
            await expect(page.getByRole('heading', { level: 1, name: 'Edit setup' })).toBeVisible()

            await page.getByRole('button', { name: 'Save setup' }).click()

            await expect(page.getByRole('heading', { level: 1, name, exact: true })).toBeVisible()
            await expect(page).toHaveURL(new RegExp(`/applications/${name}$`))
        }
    })

    test('shows the database the app uses, and warns that switching leaves its data behind', async ({ page }) => {
        await gotoApplication(page, 'forge-01', 'atlas')
        await setupCard(page).getByRole('link', { name: 'Edit setup' }).click()
        await expect(page.getByRole('heading', { level: 1, name: 'Edit setup' })).toBeVisible()

        const database = page.getByLabel('Database', { exact: true })

        await expect(database.locator('option:checked')).toHaveText('atlas_production, PostgreSQL')
        await expect(page.getByTestId('database-switch-note')).toHaveCount(0)

        await database.selectOption({ label: 'New MySQL database' })

        await expect(page.getByTestId('database-switch-note')).toHaveText(
            "atlas_production keeps its data. Coresmith doesn't copy it to the database you picked."
        )

        await database.selectOption({ label: "None, I'll set it up myself" })

        await expect(page.getByTestId('database-switch-note')).toHaveText(
            "The app's variables still point at atlas_production until you change them."
        )
    })

    test('a Horizon app without Redis is told its queue worker needs one', async ({ page }) => {
        await gotoApplication(page, 'bench-01', 'reverb-unset')
        await setupCard(page).getByRole('link', { name: 'Edit setup' }).click()
        await expect(page.getByRole('heading', { level: 1, name: 'Edit setup' })).toBeVisible()

        await expect(page.getByLabel('Redis', { exact: true })).toHaveValue('none')
        await expect(page.getByTestId('horizon-redis-note')).toHaveText(
            "Horizon needs Redis, so the queue worker can't start without one."
        )
    })

    test('a failed deploy links to the setup from the app and from its log', async ({ page }) => {
        await gotoApplication(page, 'forge-01', 'storefront')

        const banner = page.getByTestId('failed-banner')

        await expect(banner.getByRole('link', { name: 'Edit setup' })).toBeVisible()
        await banner.getByRole('link', { name: 'Read the log' }).click()
        await expect(page.getByRole('heading', { level: 1, name: 'Deploying storefront' })).toBeVisible()

        await main(page).getByRole('link', { name: 'Edit setup' }).click()

        await expect(main(page)).toContainText('storefront on forge-01. Changes apply on the next deploy.')
        await expect(page.getByTestId('stack-detection')).toContainText('Coresmith reads the repository once')
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the setup form is accessible in ${theme}`, async ({ page }, testInfo) => {
            await useTheme(page, theme)
            await gotoApplication(page, 'bench-01', own(testInfo, 'setup'))
            await setupCard(page).getByRole('link', { name: 'Edit setup' }).click()
            await expect(page.getByRole('button', { name: 'Save setup' })).toBeVisible()

            expect(await blockingViolations(page)).toEqual([])
        })
    }
})
