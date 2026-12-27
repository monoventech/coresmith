import type { Page } from '@playwright/test'
import { blockingViolations, expect, gotoServer, main, REPOSITORY_READS, test, useTheme } from './support/fixtures'

const COMMIT = '9f3c2e1a4b5c6d7e8f9012345678901234567890'

const READY = {
    id: 'k7vq2mz9xw4hpbn6tq8rjf3ylc5ds0ga',
    state: 'read',
    commit: COMMIT,
    verdict: 'ready',
    fields: { type: 'php', framework: 'laravel', js_runtime: null, web_directory: '/public', version: '8.4.25' },
    sources: {
        type: 'From composer.json',
        framework: 'laravel/framework 12.38.1 in composer.lock',
        web_directory: 'Laravel serves public/index.php',
        runtime_version: 'PHP 8.4.25, the newest your composer.lock allows: nette/schema 1.3.2 stops at 8.4'
    },
    unsettled: {},
    blockers: []
}

const LARAVEL_RUST = {
    ...READY,
    id: 'r8vq2mz9xw4hpbn6tq8rjf3ylc5ds0gr',
    fields: {
        type: 'rust',
        framework: 'laravel-rust',
        js_runtime: null,
        web_directory: null,
        main_package: 'laravel-rust-skeleton',
        version: '1.99.0'
    },
    sources: { type: 'From Cargo.toml', framework: 'laravel-rust in Cargo.toml' },
    proxy: { file: 'src/app.rs', line: 'middleware.trust_proxies(["127.0.0.1"])' }
}

const EXPRESS = {
    id: 'e4vq2mz9xw4hpbn6tq8rjf3ylc5ds0gh',
    state: 'read',
    commit: COMMIT,
    verdict: 'ready',
    fields: { type: 'js', framework: '', js_runtime: 'node', web_directory: null, version: '22.12.0' },
    server: 'Express',
    sources: {
        type: 'From package.json',
        js_runtime: 'From package-lock.json',
        framework: 'The start script in package.json, with express'
    },
    unsettled: {},
    blockers: []
}

const UNSURE = {
    id: 'p2wq8mz9xw4hpbn6tq8rjf3ylc5ds0gb',
    state: 'read',
    commit: COMMIT,
    verdict: 'unsure',
    fields: { type: 'ruby', framework: null, js_runtime: null, web_directory: null, version: '3.4.7' },
    sources: { type: 'From Gemfile and Gemfile.lock', runtime_version: 'Ruby 3.4.7 from .ruby-version' },
    unsettled: {
        framework:
            "Gemfile names neither rails nor sinatra, and there is no config.ru, so Coresmith can't tell how to start the app. Add a config.ru that runs it."
    },
    blockers: []
}

const RAILS_SQLITE = {
    ...READY,
    id: 'r4wq8mz9xw4hpbn6tq8rjf3ylc5ds0gc',
    fields: { type: 'ruby', framework: 'rails', js_runtime: null, web_directory: null, version: '3.4.7' },
    sources: {
        type: 'From Gemfile and Gemfile.lock',
        framework: 'rails 8.1.2 in Gemfile.lock',
        runtime_version: 'Ruby 3.4.7 from .ruby-version'
    },
    environment: {
        example: '.env.example',
        database: null,
        database_setting: null,
        sqlite: true,
        unkept: ['primary', 'cache', 'queue'],
        missing: ['primary', 'cache', 'queue'],
        redis: false
    }
}

const RAILS_DB_FOLDER = {
    ...RAILS_SQLITE,
    id: 'r5wq8mz9xw4hpbn6tq8rjf3ylc5ds0gc',
    environment: { ...RAILS_SQLITE.environment, unkept: ['primary'], missing: [] }
}

const DJANGO_SQLITE = {
    ...READY,
    id: 'd4wq8mz9xw4hpbn6tq8rjf3ylc5ds0gd',
    fields: { type: 'python', framework: 'django', js_runtime: null, web_directory: null, version: '3.14.10' },
    sources: {
        type: 'From requirements.txt',
        framework: 'Django 6.1.1 in requirements.txt',
        runtime_version: 'Python 3.14.10 from .python-version'
    },
    environment: { example: null, database: null, database_setting: null, sqlite: true, unkept: [], redis: false }
}

const DJANGO_ELSEWHERE = {
    ...DJANGO_SQLITE,
    id: 'd5wq8mz9xw4hpbn6tq8rjf3ylc5ds0gd',
    environment: { ...DJANGO_SQLITE.environment, sqlite: false }
}

const RAILS_POSTGRES = {
    ...RAILS_SQLITE,
    id: 'r6wq8mz9xw4hpbn6tq8rjf3ylc5ds0gc',
    environment: {
        example: null,
        database: 'postgresql',
        database_setting: 'config/database.yml',
        sqlite: false,
        unkept: [],
        missing: [],
        redis: false
    }
}

const MONOREPO = {
    id: 'm4wq8mz9xw4hpbn6tq8rjf3ylc5ds0gf',
    state: 'read',
    commit: COMMIT,
    verdict: 'unsure',
    fields: { type: null, framework: null, js_runtime: null, web_directory: null, version: null },
    sources: {},
    unsettled: {
        type: "There is no composer.json, Gemfile, requirements.txt, pyproject.toml, go.mod, package.json, deno.json or index.html at the repository's root, so Coresmith can't tell what the app runs on. Pick the folder the app is in."
    },
    blockers: [],
    folders: ['apps/api', 'apps/dashboard']
}

const DASHBOARD = { ...READY, id: 'm5wq8mz9xw4hpbn6tq8rjf3ylc5ds0gh', folders: ['apps/api', 'apps/dashboard'] }

const UNREAD = {
    id: 't6wq8mz9xw4hpbn6tq8rjf3ylc5ds0ge',
    state: 'read',
    commit: COMMIT,
    verdict: 'unsure',
    fields: { type: null, framework: null, js_runtime: null, web_directory: null, version: null },
    sources: {},
    unsettled: {
        type: "There is no composer.json, Gemfile, requirements.txt, pyproject.toml, go.mod, package.json, deno.json or index.html at the repository's root, so Coresmith can't tell what the app runs on."
    },
    blockers: []
}

const BLOCKED = {
    id: 'b4wq8mz9xw4hpbn6tq8rjf3ylc5ds0gc',
    state: 'read',
    commit: COMMIT,
    verdict: 'blocked',
    fields: { type: 'js', framework: 'sveltekit', js_runtime: 'node', web_directory: null, version: '20.20.2' },
    sources: {
        type: 'From package.json',
        js_runtime: 'From pnpm-lock.yaml',
        framework: '@sveltejs/kit with @sveltejs/adapter-vercel',
        runtime_version: 'Node.js 20.20.2 from .nvmrc (20)'
    },
    unsettled: {},
    blockers: [
        {
            field: 'framework',
            reason: "svelte.config.js uses @sveltejs/adapter-vercel, which builds the app for that hosting platform's own servers.",
            fix: 'Install @sveltejs/adapter-node, use it in svelte.config.js, then commit both.'
        }
    ]
}

const GO_SERVERS = {
    id: 'g7wq8mz9xw4hpbn6tq8rjf3ylc5ds0gk',
    state: 'read',
    commit: COMMIT,
    verdict: 'unsure',
    fields: {
        type: 'go',
        framework: 'chi',
        js_runtime: null,
        web_directory: null,
        main_package: null,
        version: '1.27.4'
    },
    sources: {
        type: 'From go.mod',
        framework: 'github.com/go-chi/chi in go.mod',
        runtime_version: 'Go 1.27.4 from go.mod (go 1.26)'
    },
    unsettled: {
        main_package: 'Several packages start a server (cmd/admin, cmd/api). Pick the one that answers web requests.'
    },
    blockers: [],
    options: { main_package: ['cmd/admin', 'cmd/api', 'cmd/worker'] }
}

const JHIPSTER = {
    id: 'j8wq8mz9xw4hpbn6tq8rjf3ylc5ds0gm',
    state: 'read',
    commit: COMMIT,
    verdict: 'ready',
    fields: { type: 'java', framework: 'jhipster', js_runtime: null, web_directory: null, version: '21.0.13' },
    sources: {
        type: 'From pom.xml',
        framework: 'generator-jhipster in .yo-rc.json',
        runtime_version: 'Java 21.0.13 from pom.xml (<java.version>21</java.version>)'
    },
    unsettled: {},
    blockers: []
}

const REACT = {
    id: 'r9wq8mz9xw4hpbn6tq8rjf3ylc5ds0gn',
    state: 'read',
    commit: COMMIT,
    verdict: 'ready',
    fields: { type: 'js', framework: 'react', js_runtime: 'node', web_directory: '/dist', version: '24.11.1' },
    sources: {
        type: 'From package.json',
        js_runtime: 'From package-lock.json',
        framework: 'react in package.json, built with vite',
        web_directory: 'The build writes to dist',
        runtime_version: 'Node.js 24.11.1, the newest Coresmith installs'
    },
    unsettled: {},
    blockers: []
}

const STATIC_BUN = {
    id: 's8wq8mz9xw4hpbn6tq8rjf3ylc5ds0gj',
    state: 'read',
    commit: COMMIT,
    verdict: 'ready',
    fields: { type: 'static', framework: '', js_runtime: null, web_directory: '/dist', version: null },
    sources: { type: 'From index.html', web_directory: 'The build writes to dist' },
    unsettled: {},
    blockers: [],
    builds_with: { tool: 'Bun', lockfile: 'bun.lock' }
}

const STATIC_UNLOCKED = {
    ...STATIC_BUN,
    id: 's9wq8mz9xw4hpbn6tq8rjf3ylc5ds0gk',
    builds_with: { tool: 'npm', lockfile: null }
}

async function answer(page: Page, answers: object[]): Promise<string[]> {
    const asked: string[] = []

    await page.route(REPOSITORY_READS, async (route) => {
        asked.push(route.request().url())
        await route.fulfill({ json: answers[Math.min(asked.length, answers.length) - 1] })
    })

    return asked
}

async function openAddApp(page: Page) {
    await gotoServer(page, 'bench-01')
    await main(page).getByRole('link', { name: 'Add an app' }).click()
    await expect(page.getByRole('heading', { level: 1, name: 'Add an app' })).toBeVisible()
    await page.getByLabel('Source', { exact: true }).selectOption({ label: 'A Git URL' })
}

function detection(page: Page) {
    return page.getByTestId('stack-detection')
}

test.describe('Stack detection on Add an app', () => {
    test('a repository Coresmith reads fills in its stack and says where each value came from', async ({ page }) => {
        const asked = await answer(page, [READY])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/shop.git')

        await expect(detection(page)).toContainText(
            'Filled in from the repository at 9f3c2e1. Check it, then add the app.'
        )
        await expect(page.getByLabel('Language')).toHaveValue('php')
        await expect(page.getByLabel('Framework')).toHaveValue('laravel')
        await expect(page.getByLabel('Web root')).toHaveValue('/public')
        await expect(page.getByText('laravel/framework 12.38.1 in composer.lock')).toBeVisible()
        await expect(page.getByText('Laravel serves public/index.php')).toBeVisible()
        await expect(
            page.getByRole('radiogroup', { name: 'PHP version' }).getByRole('radio', { name: /From the repository/ })
        ).toHaveAccessibleName(/PHP 8\.4\.25, the newest your composer\.lock allows/)
        await expect(page.locator('input[name="detection"]')).toHaveValue(READY.id)
        expect(asked).toHaveLength(1)
        expect(new URL(asked[0]).searchParams.get('repository_url')).toBe('https://github.com/acme/shop.git')
        expect(new URL(asked[0]).searchParams.get('repository_branch')).toBe('main')
    })

    test('a server that does not answer is named as one within seconds, so the form says why', async ({ page }) => {
        await page.unrouteAll({ behavior: 'ignoreErrors' })
        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/shop.git')

        await expect(detection(page)).toContainText(
            "Coresmith couldn't reach bench-01 over SSH, so it couldn't read the repository. Try again once the server is back.",
            { timeout: 20_000 }
        )
    })

    test('a start-script server is named after the server package Coresmith found, instead of Other server', async ({
        page
    }) => {
        await answer(page, [EXPRESS])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/api.git')

        const framework = page.getByLabel('Framework')

        await expect(detection(page)).toContainText('Filled in from the repository at 9f3c2e1.')
        await expect(page.getByLabel('Language')).toHaveValue('js')
        await expect(framework).toHaveValue('')
        await expect(framework.locator('option:checked')).toHaveText('Express')
        await expect(framework.getByRole('option', { name: 'Other server' })).toHaveCount(0)
        await expect(page.getByTestId('server-hint')).toBeHidden()
    })

    test("the repository's notes leave when the language changes, so a Bun version never shows a PHP source", async ({
        page
    }) => {
        await answer(page, [READY])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/shop.git')

        const language = page.getByLabel('Language')
        const laravel = page.getByText('laravel/framework 12.38.1 in composer.lock')

        await expect(detection(page)).toContainText('Filled in from the repository at 9f3c2e1.')
        await expect(laravel).toBeVisible()

        await language.selectOption('js')

        await expect(laravel).toHaveCount(0)
        await expect(page.getByRole('radiogroup', { name: 'Bun version' })).toBeVisible()
        await expect(page.getByRole('radiogroup', { name: 'Bun version' })).not.toContainText('PHP')

        await language.selectOption('php')

        await expect(laravel).toBeVisible()
        await expect(
            page.getByRole('radiogroup', { name: 'PHP version' }).getByRole('radio', { name: /From the repository/ })
        ).toHaveAccessibleName(/PHP 8\.4\.25/)
    })

    test('a repository whose .env.example names PostgreSQL and a Redis queue gets both picked, with where each came from', async ({
        page
    }) => {
        await answer(page, [
            {
                ...READY,
                environment: {
                    example: '.env.example',
                    database: 'postgresql',
                    database_setting: 'DB_CONNECTION',
                    redis: true
                }
            }
        ])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/shop.git')

        await expect(detection(page)).toContainText('Filled in from the repository at 9f3c2e1.')
        await expect(page.getByLabel('Database', { exact: true })).toHaveValue('new:postgresql')
        await expect(page.getByText('Picked from DB_CONNECTION in .env.example.')).toBeVisible()
        await expect(page.getByLabel('Redis', { exact: true })).toHaveValue('new')
        await expect(page.getByText('Picked because .env.example uses Redis.')).toBeVisible()

        await page.getByLabel('Database', { exact: true }).selectOption('none')

        await expect(page.getByText('Picked from DB_CONNECTION in .env.example.')).toHaveCount(0)
        await expect(page.getByTestId('database-warning')).toHaveText(
            'DB_CONNECTION in .env.example expects PostgreSQL, so pick a PostgreSQL database here or set one up yourself before deploying.'
        )
    })

    test('a Rails repository on SQLite gets SQLite kept across deploys picked, says which files Coresmith adds, and warns if None is picked', async ({
        page
    }) => {
        await answer(page, [RAILS_SQLITE])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/pinpoint.git')

        await expect(detection(page)).toContainText('Filled in from the repository at 9f3c2e1.')
        await expect(page.getByLabel('Database', { exact: true })).toHaveValue('sqlite')
        await expect(page.getByTestId('database-files')).toHaveText(
            'Coresmith puts the primary, cache and queue databases in storage/ so deploys keep them.'
        )

        await page.getByLabel('Database', { exact: true }).selectOption('none')

        await expect(page.getByTestId('database-files')).toHaveCount(0)
        await expect(page.getByTestId('database-warning')).toHaveText(
            'config/database.yml leaves the primary, cache and queue databases without a file, so deploys stop at migrations. Pick SQLite, kept across deploys.'
        )
    })

    test('a Rails repository that keeps its database outside storage/ is warned that None loses its data on every deploy', async ({
        page
    }) => {
        await answer(page, [RAILS_DB_FOLDER])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/pinpoint.git')

        await expect(detection(page)).toContainText('Filled in from the repository at 9f3c2e1.')
        await expect(page.getByLabel('Database', { exact: true })).toHaveValue('sqlite')
        await expect(page.getByTestId('database-files')).toHaveText(
            'Coresmith puts the primary database in storage/ so deploys keep it.'
        )

        await page.getByLabel('Database', { exact: true }).selectOption('none')

        await expect(page.getByTestId('database-warning')).toHaveText(
            "config/database.yml keeps the primary database outside storage/, so every deploy loses what's in it. Pick SQLite, kept across deploys."
        )
    })

    test('a Django repository on its default SQLite settings gets SQLite kept across deploys picked', async ({
        page
    }) => {
        await answer(page, [DJANGO_SQLITE])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/shop.git')

        await expect(detection(page)).toContainText('Filled in from the repository at 9f3c2e1.')
        await expect(page.getByLabel('Database', { exact: true })).toHaveValue('sqlite')
        await expect(page.getByTestId('database-files')).toHaveCount(0)
    })

    test('a Django repository whose settings keep SQLite somewhere Coresmith cannot follow is offered no SQLite', async ({
        page
    }) => {
        await answer(page, [DJANGO_ELSEWHERE])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/shop.git')

        await expect(detection(page)).toContainText('Filled in from the repository at 9f3c2e1.')
        await expect(page.getByLabel('Database', { exact: true })).toHaveValue('none')
        await expect(
            page.getByLabel('Database', { exact: true }).locator('option', { hasText: 'SQLite, kept across deploys' })
        ).toHaveCount(0)
    })

    test('a Rails repository whose config/database.yml uses PostgreSQL says so and is offered no SQLite', async ({
        page
    }) => {
        await answer(page, [RAILS_POSTGRES])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/pinpoint.git')

        await expect(detection(page)).toContainText('Filled in from the repository at 9f3c2e1.')
        await expect(page.getByText('Picked from config/database.yml.')).toBeVisible()
        await expect(
            page.getByLabel('Database', { exact: true }).locator('option', { hasText: 'SQLite, kept across deploys' })
        ).toHaveCount(0)
    })

    test('a repository whose .env.example names PostgreSQL only in DATABASE_URL gets it picked, and says so', async ({
        page
    }) => {
        await answer(page, [
            {
                ...READY,
                environment: {
                    example: '.env.example',
                    database: 'postgresql',
                    database_setting: 'DATABASE_URL',
                    redis: false
                }
            }
        ])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/shop.git')

        await expect(detection(page)).toContainText('Filled in from the repository at 9f3c2e1.')
        await expect(page.getByLabel('Database', { exact: true })).toHaveValue('new:postgresql')
        await expect(page.getByText('Picked from DATABASE_URL in .env.example.')).toBeVisible()
    })

    test('an Encore service gets a new PostgreSQL and Redis picked for the databases it declares, and says so', async ({
        page
    }) => {
        await answer(page, [
            {
                ...READY,
                environment: {
                    example: null,
                    database: 'postgresql',
                    database_setting: null,
                    redis: true,
                    encore: { postgres: 'urls', redis: 'sessions' }
                }
            }
        ])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/urls.git')

        await expect(detection(page)).toContainText('Filled in from the repository at 9f3c2e1.')
        await expect(page.getByLabel('Database', { exact: true })).toHaveValue('new:postgresql')
        await expect(page.getByText('Picked because the service declares the Postgres database urls.')).toBeVisible()
        await expect(page.getByLabel('Redis', { exact: true })).toHaveValue('new')
        await expect(page.getByText('Picked because the service declares the Redis database sessions.')).toBeVisible()
    })

    test('a Laravel repository with Horizon gets a new Redis picked, since its queue worker needs one', async ({
        page
    }) => {
        await answer(page, [
            {
                ...READY,
                environment: {
                    example: '.env.example',
                    database: null,
                    database_setting: null,
                    redis: false,
                    horizon: true
                }
            }
        ])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/shop.git')

        await expect(detection(page)).toContainText('Filled in from the repository at 9f3c2e1.')
        await expect(page.getByLabel('Redis', { exact: true })).toHaveValue('new')
        await expect(page.getByTestId('horizon-redis-note')).toHaveText(
            'Picked because Horizon needs Redis for the queue.'
        )
    })

    test('a repository without an example file is asked for one, and a Laravel app starts on SQLite', async ({
        page
    }) => {
        await answer(page, [
            { ...READY, environment: { example: null, database: null, database_setting: null, redis: false } }
        ])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/shop.git')

        await expect(detection(page)).toContainText('Filled in from the repository at 9f3c2e1.')
        await expect(page.getByLabel('Database', { exact: true })).toHaveValue('sqlite')
        await expect(page.getByTestId('env-example-hint')).toHaveText(
            "Add a .env.example to your repository and Coresmith starts the app's variables from it."
        )
        await expect(page.getByLabel('Redis', { exact: true })).toHaveValue('none')
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`a repository that installs from private registries names them and links to where credentials go, in ${theme}`, async ({
            page
        }) => {
            await useTheme(page, theme)
            await answer(page, [
                {
                    ...READY,
                    packages: [
                        { host: 'nova.laravel.com', source: 'Composer' },
                        { host: 'npm.pkg.github.com', source: 'npm' }
                    ],
                    packages_href: '/settings/git'
                }
            ])

            await openAddApp(page)
            await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/shop.git')

            const note = page.getByTestId('private-packages-note')

            await expect(note).toContainText(
                'This app installs packages from nova.laravel.com and npm.pkg.github.com, and Coresmith has no credentials for them. If those packages are private, add credentials to Private packages in Settings, Git before the first deploy.'
            )
            await expect(
                note.getByRole('link', { name: 'add credentials to Private packages in Settings, Git' })
            ).toHaveAttribute('href', '/settings/git')
            expect(await blockingViolations(page)).toEqual([])
        })

        test(`a repository with submodules lists them with where each comes from, and the one a deploy cannot fetch, in ${theme}`, async ({
            page
        }) => {
            await useTheme(page, theme)
            await answer(page, [
                {
                    ...READY,
                    submodules: [
                        { path: 'realworld', source: 'github.com/realworld-apps/realworld', refused: null },
                        { path: 'theme', source: 'github.com/acme/theme', refused: null },
                        {
                            path: 'evil',
                            source: 'file:///var/coresmith/apps/other/repo',
                            refused:
                                "The submodule at evil points at file:///var/coresmith/apps/other/repo, which Coresmith can't fetch. Change its url in .gitmodules to an https address."
                        }
                    ]
                }
            ])

            await openAddApp(page)
            await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/site.git')

            const note = page.getByTestId('submodules-note')

            await expect(note).toContainText(
                "Each deploy fetches this repository's submodules at the commits it pins: realworld from github.com/realworld-apps/realworld and theme from github.com/acme/theme. A private one is fetched only when Coresmith's GitHub app can read it."
            )
            await expect(note).toContainText(
                "The submodule at evil points at file:///var/coresmith/apps/other/repo, which Coresmith can't fetch. Change its url in .gitmodules to an https address."
            )
            expect(await blockingViolations(page)).toEqual([])
        })
    }

    for (const theme of ['light', 'dark'] as const) {
        test(`a Laravel Rust repository whose code trusts no proxy names the line to add without blocking the app, in ${theme}`, async ({
            page
        }) => {
            await useTheme(page, theme)
            await answer(page, [LARAVEL_RUST])

            await openAddApp(page)
            await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/ledger.git')

            const note = page.getByTestId('proxy-note')

            await expect(note).toContainText(
                "src/app.rs doesn't trust Coresmith as its proxy, so once it's live the app sees every visitor as 127.0.0.1 and builds http:// links. Add this line where the app sets up its middleware:"
            )
            await expect(note.getByTestId('proxy-line')).toHaveText('middleware.trust_proxies(["127.0.0.1"])')
            await expect(note).toContainText(
                "The app still deploys without the line, and each deploy's log says so until it's there."
            )
            await expect(detection(page)).toContainText('Filled in from the repository')
            await expect(detection(page)).not.toContainText("This repository can't deploy as is")
            expect(await blockingViolations(page)).toEqual([])
        })
    }

    test('a Laravel Go repository whose code trusts no proxy names its own file and line, while Laravel Go stays picked', async ({
        page
    }) => {
        await answer(page, [
            {
                ...LARAVEL_RUST,
                fields: {
                    ...LARAVEL_RUST.fields,
                    type: 'go',
                    framework: 'laravel-go',
                    main_package: '.',
                    version: '1.27.0'
                },
                sources: { type: 'From go.mod', framework: 'go.laravel.com in go.mod' },
                proxy: { file: 'bootstrap/app.go', line: 'm.Proxies = []string{"127.0.0.1"}' }
            }
        ])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/orders.git')

        const note = page.getByTestId('proxy-note')

        await expect(note).toContainText(
            "bootstrap/app.go doesn't trust Coresmith as its proxy, so once it's live the app sees every visitor as 127.0.0.1 and builds http:// links."
        )
        await expect(note.getByTestId('proxy-line')).toHaveText('m.Proxies = []string{"127.0.0.1"}')

        await page.getByLabel('Framework').selectOption('gin')
        await expect(note).toHaveCount(0)

        await page.getByLabel('Framework').selectOption('laravel-go')
        await expect(note).toBeVisible()
    })

    test('a repository that is neither Laravel Rust nor Laravel Go has no proxy note', async ({ page }) => {
        await answer(page, [READY])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/shop.git')

        await expect(detection(page)).toContainText('Filled in from the repository')
        await expect(page.getByTestId('proxy-note')).toHaveCount(0)
    })

    test('a Go module with several servers asks which package answers web requests, and lists every package main', async ({
        page
    }) => {
        await answer(page, [GO_SERVERS])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/platform.git')

        const main = page.getByLabel('Main package')

        await expect(page.getByLabel('Language')).toHaveValue('go')
        await expect(page.getByLabel('Framework')).toHaveValue('chi')
        await expect(main.locator('option')).toHaveText(['Pick one', 'cmd/admin', 'cmd/api', 'cmd/worker'])
        await expect(
            page.getByText('Several packages start a server (cmd/admin, cmd/api).', { exact: false })
        ).toBeVisible()
        await main.selectOption('cmd/api')
        await expect(main).toHaveValue('cmd/api')
        await expect(main.locator('option')).toHaveText(['cmd/admin', 'cmd/api', 'cmd/worker'])
    })

    test('a JHipster app is read as Java, with the Java line its pom.xml names and no web root', async ({ page }) => {
        await answer(page, [JHIPSTER])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/store.git')

        await expect(detection(page)).toContainText('Filled in from the repository at 9f3c2e1.')
        await expect(page.getByLabel('Language')).toHaveValue('java')
        await expect(page.getByLabel('Framework')).toHaveValue('jhipster')
        await expect(page.getByText('generator-jhipster in .yo-rc.json')).toBeVisible()
        await expect(page.getByLabel('Web root')).toHaveCount(0)
        await expect(page.getByLabel('Size', { exact: true })).toHaveValue('medium')
        await expect(
            page.getByRole('radiogroup', { name: 'Java version' }).getByRole('radio', { name: /From the repository/ })
        ).toHaveAccessibleName(/Java 21\.0\.13 from pom\.xml/)
    })

    test('a React app built with Vite is read as JavaScript and React, served from dist', async ({ page }) => {
        await answer(page, [REACT])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/storefront.git')

        await expect(detection(page)).toContainText('Filled in from the repository at 9f3c2e1.')
        await expect(page.getByLabel('Language')).toHaveValue('js')
        await expect(page.getByLabel('Framework')).toHaveValue('react')
        await expect(page.getByLabel('Runtime', { exact: true })).toHaveValue('node')
        await expect(page.getByLabel('Web root')).toHaveValue('/dist')
        await expect(page.getByText('react in package.json, built with vite')).toBeVisible()
        await expect(page.getByText('The build writes to dist')).toBeVisible()
    })

    test('a field the files do not settle is left for the person, with the reason', async ({ page }) => {
        await answer(page, [UNSURE])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/worker.git')

        await expect(detection(page)).toContainText('Filled in what the repository settles.')
        await expect(page.getByLabel('Language')).toHaveValue('ruby')
        await expect(
            page.getByText('Gemfile names neither rails nor sinatra, and there is no config.ru', { exact: false })
        ).toBeVisible()
        await expect(page.getByRole('button', { name: 'Add the app' })).toBeEnabled()
    })

    test('a framework the files leave open must be picked before the app can be added', async ({ page }) => {
        await answer(page, [UNSURE])

        await openAddApp(page)
        await page.getByLabel('Name', { exact: true }).fill('worker')
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/worker.git')
        await expect(detection(page)).toContainText('Filled in what the repository settles.')

        const framework = page.getByLabel('Framework')

        await expect(framework).toHaveValue('unset')
        await expect(framework.locator('option:checked')).toHaveText('Pick one')

        await page.getByRole('button', { name: 'Add the app' }).click()

        await expect(page.getByRole('heading', { level: 1, name: 'Add an app' })).toBeVisible()
        expect(await framework.evaluate((select: HTMLSelectElement) => select.validationMessage)).toBe(
            'Pick a framework.'
        )

        await framework.selectOption('sinatra')

        expect(await framework.evaluate((select: HTMLSelectElement) => select.validity.valid)).toBe(true)
    })

    test('a language the files leave open must be picked before the app can be added', async ({ page }) => {
        await answer(page, [UNREAD])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/notes.git')
        await expect(detection(page)).toContainText('Filled in what the repository settles.')

        const language = page.getByLabel('Language')

        await expect(language).toHaveValue('unset')
        await expect(language.locator('option:checked')).toHaveText('Pick one')
        expect(await language.evaluate((select: HTMLSelectElement) => select.validationMessage)).toBe(
            'Pick a language.'
        )

        await language.selectOption('ruby')

        expect(await language.evaluate((select: HTMLSelectElement) => select.validity.valid)).toBe(true)
        await expect(page.getByLabel('Framework')).toHaveValue('rails')
    })

    test('a repository that cannot deploy as is says why and how, and cannot be added until it changes', async ({
        page
    }) => {
        await answer(page, [BLOCKED])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/storefront.git')

        await expect(detection(page)).toContainText("This repository can't deploy as is")
        await expect(detection(page)).toContainText(
            'own servers. Install @sveltejs/adapter-node, use it in svelte.config.js, then commit both.'
        )
        await expect(page.getByRole('button', { name: 'Add the app' })).toBeDisabled()
    })

    test('a git@ repository is read once the app has its deploy key, so the form says so and asks nothing', async ({
        page
    }) => {
        const asked = await answer(page, [READY])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('git@github.com:acme/shop.git')

        await expect(detection(page)).toContainText(
            "Coresmith reads git@ repositories with this app's deploy key, which it makes when you add the app."
        )
        expect(asked).toHaveLength(0)
    })

    test('a server that is not ready says the check waits for it', async ({ page }) => {
        await answer(page, [{ state: 'server_not_ready', server: 'bench-01' }])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/shop.git')

        await expect(detection(page)).toContainText(
            'Coresmith reads the repository once bench-01 is ready. You can add the app now and check it before the first deploy.'
        )
    })

    test('a static site says which tool builds it, and how to build with Bun when it has no lockfile', async ({
        page
    }) => {
        const asked = await answer(page, [STATIC_BUN, STATIC_UNLOCKED])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/site.git')

        await expect(page.getByLabel('Language')).toHaveValue('static')
        await expect(page.getByTestId('build-tool')).toHaveText('Builds with Bun, from bun.lock.')

        await page.getByLabel('Branch', { exact: true }).fill('release')
        await expect.poll(() => asked.length).toBe(2)
        await expect(page.getByTestId('build-tool')).toHaveText(
            'Builds with npm, since the repository has no lockfile. To build with Bun, commit its bun.lock.'
        )

        await page.getByLabel('Language').selectOption('php')
        await expect(page.getByTestId('build-tool')).toHaveCount(0)
    })

    test('a field changed by hand stays when the repository is read again', async ({ page }) => {
        const asked = await answer(page, [READY, READY])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/shop.git')
        await expect(detection(page)).toContainText('Filled in from the repository')

        await page.getByLabel('Web root').fill('/web')
        await page.getByLabel('Branch', { exact: true }).fill('release')

        await expect.poll(() => asked.length).toBe(2)
        await expect(detection(page)).toContainText('Filled in from the repository')
        await expect(page.getByLabel('Web root')).toHaveValue('/web')
        await expect(page.getByLabel('Framework')).toHaveValue('laravel')
    })

    test('a repository with apps in folders offers them, and the folder picked is the one read and added', async ({
        page
    }) => {
        const asked = await answer(page, [MONOREPO, DASHBOARD])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/mono.git')

        const folder = page.getByLabel('Folder')

        await expect(page.getByText('Pick the folder the app is in.', { exact: false })).toBeVisible()
        await expect(folder).toHaveValue('/')
        await folder.selectOption('apps/dashboard')

        await expect.poll(() => asked.length).toBe(2)
        await expect(page.getByLabel('Language')).toHaveValue('php')
        await expect(page.getByLabel('Framework')).toHaveValue('laravel')
        await expect(page.locator('input[name="directory"]')).toHaveValue('apps/dashboard')
        expect(new URL(asked[1]).searchParams.get('directory')).toBe('apps/dashboard')
    })

    test('a repository whose app is at its root has no folder to pick', async ({ page }) => {
        await answer(page, [READY])

        await openAddApp(page)
        await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/shop.git')

        await expect(detection(page)).toContainText('Filled in')
        await expect(page.getByLabel('Folder')).toHaveCount(0)
        await expect(page.locator('input[name="directory"]')).toHaveValue('/')
    })

    for (const [label, state] of [
        ['fills in', READY],
        ['leaves a field open', UNSURE],
        ['refuses', BLOCKED],
        ['offers folders', MONOREPO]
    ] as const) {
        test(`the form passes axe in light and dark while it ${label}`, async ({ page }) => {
            for (const theme of ['light', 'dark'] as const) {
                await page.unrouteAll({ behavior: 'ignoreErrors' })
                await answer(page, [state])
                await useTheme(page, theme)
                await openAddApp(page)
                await page.getByLabel('Repository', { exact: true }).fill('https://github.com/acme/shop.git')
                await expect(detection(page)).toContainText(state === BLOCKED ? "can't deploy as is" : 'Filled in')

                expect(await blockingViolations(page)).toEqual([])
            }
        })
    }
})
