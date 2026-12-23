import type { Page } from '@playwright/test'
import {
    asGuest,
    backToMonoven,
    blockingViolations,
    dialog,
    expect,
    EXPIRED_INVITATION,
    gotoApplication,
    gotoDatabase,
    gotoServer,
    gotoServerTab,
    main,
    openSecurity,
    openSetupWith,
    own,
    refuseClipboard,
    test,
    useTheme,
    WAITING_INVITATION
} from './support/fixtures'

test.use({ reducedMotion: 'reduce' })

type Visit = (page: Page) => Promise<void>

const direct =
    (path: string): Visit =>
    async (page) => {
        await page.goto(path)
    }

const PAGES: [string, Visit][] = [
    ['Fleet', direct('/dashboard')],
    ['Projects', direct('/projects')],
    [
        'Project',
        async (page) => {
            await page.goto('/projects')
            await page.getByTestId('project-card').getByRole('link', { name: 'Storefront', exact: true }).click()
            await expect(page.getByRole('heading', { level: 1, name: 'Storefront' })).toBeVisible()
        }
    ],
    ['Deployments', direct('/deployments')],
    [
        "An app's deployments",
        async (page) => {
            await gotoApplication(page, 'forge-01', 'atlas')
            await page.getByTestId('recent-deploys').getByRole('link', { name: 'See all' }).click()
            await expect(page.getByRole('heading', { level: 1, name: 'Deployments · atlas' })).toBeVisible()
        }
    ],
    ['Page not found', direct('/no-such-page')],
    ['Releases', direct('/releases')],
    ['Server apps', (page) => gotoServer(page, 'forge-01')],
    ['Server with a disk warning', (page) => gotoServer(page, 'outpost-01')],
    ['Server with a changed host key', (page) => gotoServer(page, 'rekeyed-server')],
    ['Unreachable server', (page) => gotoServer(page, 'down-01')],
    ['Certificates', (page) => gotoApplication(page, 'bench-01', 'certs-app')],
    ['Application with a www redirect', (page) => gotoApplication(page, 'bench-01', 'apex-shop')],
    ['Realtime toggles', (page) => gotoApplication(page, 'bench-01', 'realtime-chr')],
    ['Application with cron jobs', (page) => gotoApplication(page, 'bench-01', 'cron-jobs')],
    [
        'Application whose cron jobs did not reach the server',
        (page) => gotoApplication(page, 'bench-01', 'cron-failed')
    ],
    ['Application whose cron jobs are paused', (page) => gotoApplication(page, 'bench-01', 'cron-paused')],
    [
        'Application whose cron jobs are being written',
        async (page) => {
            await page.route('**/applications/**', async (route) => {
                if (route.request().headers()['x-inertia'] === undefined) {
                    await route.continue()

                    return
                }

                const response = await route.fetch()
                const body = await response.json()

                if (body.props?.cron) {
                    body.props.cron = { ...body.props.cron, state: 'applying' }
                }

                await route.fulfill({ response, json: body })
            })
            await gotoApplication(page, 'bench-01', 'cron-jobs')

            if ((page.viewportSize()?.width ?? 0) >= 640) {
                await page.getByTestId('cron-status').getByText('Writing the cron file on bench-01').waitFor()
            }
        }
    ],
    ['Application whose cron jobs are still waiting', (page) => gotoApplication(page, 'bench-01', 'cron-waiting')],
    [
        'Application whose cron jobs start with the first deploy',
        (page) => gotoApplication(page, 'bench-01', 'cron-new')
    ],
    [
        'Adding a cron job',
        async (page) => {
            await gotoApplication(page, 'bench-01', 'cron-jobs')

            if ((page.viewportSize()?.width ?? 0) >= 640) {
                await page.getByTestId('cron-jobs').getByRole('button', { name: 'Add cron job' }).click()
                await page.getByRole('dialog').getByLabel('Runs', { exact: true }).selectOption('custom')
                await page.getByRole('dialog').getByLabel('Expression').waitFor()
            }
        }
    ],
    [
        'Removing a cron job',
        async (page) => {
            await gotoApplication(page, 'bench-01', 'cron-jobs')

            if ((page.viewportSize()?.width ?? 0) >= 640) {
                await page.getByTestId('cron-jobs').getByRole('button', { name: 'Remove Nightly backup' }).click()
                await page.getByRole('dialog').waitFor()
                await page.getByRole('dialog').locator('.bg-destructive').hover()
            }
        }
    ],
    [
        'Scheduler output',
        async (page) => {
            await gotoApplication(page, 'bench-01', 'cron-jobs')

            if ((page.viewportSize()?.width ?? 0) >= 640) {
                await page.getByTestId('cron-jobs').getByRole('button', { name: 'Show output' }).click()
                await page.getByTestId('scheduler-log').getByText('Running [prune] .... DONE').waitFor()
            }
        }
    ],
    ['Server not connected yet', (page) => gotoServer(page, 'empty-server')],
    ['Server whose connection failed', (page) => gotoServer(page, 'refused-01')],
    ['Server checked before provisioning', (page) => gotoServer(page, 'audit-server')],
    ['Server being checked', (page) => gotoServer(page, 'checking-server')],
    ['Server whose provisioning failed', (page) => gotoServer(page, 'halfway-server')],
    ['Server databases', (page) => gotoServerTab(page, 'forge-01', 'Databases')],
    ['Server hardening', (page) => gotoServerTab(page, 'forge-01', 'Hardening')],
    ['Server activity', (page) => gotoServerTab(page, 'forge-01', 'Activity')],
    ['Application', (page) => gotoApplication(page, 'forge-01', 'atlas')],
    ['Stopped application', (page) => gotoApplication(page, 'bench-01', 'retired-blog')],
    ['Failed application', (page) => gotoApplication(page, 'forge-01', 'storefront')],
    ['Application whose deploy crashed after going live', (page) => gotoApplication(page, 'bench-01', 'crashy')],
    ['Application whose new release did not start', (page) => gotoApplication(page, 'bench-01', 'dev-mode')],
    ['Application whose rollback did not start', (page) => gotoApplication(page, 'bench-01', 'failed-rollback')],
    ['Application whose worker did not start', (page) => gotoApplication(page, 'bench-01', 'stuck-worker')],
    ['Application left live after a worker did not start', (page) => gotoApplication(page, 'bench-01', 'no-sidekiq')],
    [
        'Application left live after a rollback stopped a worker',
        (page) => gotoApplication(page, 'bench-01', 'rollback-sidekiq')
    ],
    ['Rails application offered Solid Queue', (page) => gotoApplication(page, 'bench-01', 'solid-jobs')],
    ['Application killed for memory', (page) => gotoApplication(page, 'bench-01', 'hungry')],
    ['Application on an end-of-life runtime', (page) => gotoApplication(page, 'bench-01', 'legacy-api')],
    ['Application linked to GitHub', (page) => gotoApplication(page, 'bench-01', 'linked-app')],
    ['Application whose GitHub connection was removed', (page) => gotoApplication(page, 'bench-01', 'orphaned-app')],
    [
        'Add an app',
        async (page) => {
            await gotoServer(page, 'bench-01')
            await main(page).getByRole('link', { name: 'Add an app' }).click()
            await page.getByRole('radiogroup', { name: 'PHP version' }).waitFor()
        }
    ],
    [
        'Add an app from GitHub',
        async (page) => {
            await gotoServer(page, 'bench-01')
            await main(page).getByRole('link', { name: 'Add an app' }).click()
            await page.getByRole('listbox', { name: /repositories/i }).waitFor()
        }
    ],
    [
        'Add an app with a repository picked',
        async (page) => {
            await gotoServer(page, 'bench-01')
            await main(page).getByRole('link', { name: 'Add an app' }).click()
            await page.getByRole('option', { name: /monoventech\/relay/ }).click()
            await page.getByRole('option', { name: /monoventech\/relay/, selected: true }).waitFor()
        }
    ],
    [
        'Add an app whose repository list did not load',
        async (page) => {
            await page.route('**/settings/source-providers/*/repositories', (route) =>
                route.fulfill({
                    status: 502,
                    json: { message: 'GitHub did not send the repository list. GitHub did not answer.' }
                })
            )
            await gotoServer(page, 'bench-01')
            await main(page).getByRole('link', { name: 'Add an app' }).click()
            await page.getByRole('button', { name: 'Try again' }).waitFor()
        }
    ],
    [
        'Add an app on an installation with no repositories',
        async (page) => {
            await page.route('**/settings/source-providers/*/repositories', (route) =>
                route.fulfill({ status: 200, json: { repositories: [], total: 0, truncated: false } })
            )
            await gotoServer(page, 'bench-01')
            await main(page).getByRole('link', { name: 'Add an app' }).click()
            await page.getByRole('link', { name: 'Manage repositories' }).waitFor()
        }
    ],
    [
        'Running deploy',
        async (page) => {
            await page.goto('/dashboard')
            await page.getByTestId('live-deploy').click()
            await page.getByTestId('phase-rail').waitFor()
        }
    ],
    [
        'Cancelled deploy',
        async (page) => {
            await page.goto('/deployments')
            await page.getByTestId('deployment-row').filter({ hasText: 'cancelled-app' }).first().click()
            await page.getByTestId('phase-rail').waitFor()
        }
    ],
    [
        'Failed deploy',
        async (page) => {
            await gotoApplication(page, 'bench-01', 'crashy')
            await page.getByTestId('failed-banner').getByRole('link', { name: 'Read the log' }).click()
            await page.getByTestId('failure-banner').waitFor()
        }
    ],
    [
        'Deploy whose processes did not start',
        async (page) => {
            await gotoApplication(page, 'bench-01', 'dev-mode')
            await page.getByTestId('failed-banner').getByRole('link', { name: 'Read the log' }).click()
            await page.getByTestId('failure-banner').waitFor()
        }
    ],
    [
        'Deploy whose worker did not start',
        async (page) => {
            await gotoApplication(page, 'bench-01', 'no-sidekiq')
            await page.getByTestId('failed-banner').getByRole('link', { name: 'Read the log' }).click()
            await page.getByTestId('failure-banner').waitFor()
        }
    ],
    [
        'Releases with a live release whose deploy failed',
        async (page) => {
            await page.goto('/releases?q=dev-mode')
            await page
                .getByTestId('releases-app')
                .filter({ has: page.getByText('dev-mode', { exact: true }) })
                .click()
            await page.getByRole('heading', { level: 1, name: 'Releases · dev-mode' }).waitFor()
        }
    ],
    ['Database', (page) => gotoDatabase(page, 'forge-01', 'atlas_production')],
    ['Database on an existing server', (page) => gotoDatabase(page, 'forge-01', 'legacy_reports')],
    ['Redis database with its memory settings', (page) => gotoDatabase(page, 'forge-01', 'cache_production')],
    [
        'Provision a server',
        async (page) => {
            await page.goto('/servers/create')
            await page.getByLabel('Region').waitFor()
        }
    ],
    [
        'Provision with a provider to connect',
        async (page) => {
            await page.goto('/servers/create')
            await page.getByLabel('Provider').selectOption('connect:vultr')
            await page.getByLabel('API token').waitFor()
        }
    ],
    [
        'Provision on this machine',
        async (page) => {
            await page.goto('/servers/create')
            await page.getByLabel('Provider').selectOption('this-machine')
            await page.getByTestId('this-machine-taken').waitFor()
        }
    ],
    ['This machine waiting for access', (page) => gotoServer(page, 'coresmith-box')],
    ['Server being created', (page) => gotoServer(page, 'creating-server')],
    ['Server whose creation failed', (page) => gotoServer(page, 'failed-create')],
    [
        'Destroy dialog',
        async (page) => {
            await gotoServer(page, 'outpost-01')
            await page.getByRole('button', { name: 'Destroy', exact: true }).click()
            await dialog(page).waitFor()
        }
    ],
    [
        'Resize dialog',
        async (page) => {
            await gotoServer(page, 'outpost-01')
            await page.getByRole('button', { name: 'Resize', exact: true }).click()
            await dialog(page).getByLabel('New size').waitFor()
        }
    ],
    ['Server whose resize failed', (page) => gotoServer(page, 'resize-failed')],
    ['Server being destroyed', (page) => gotoServer(page, 'destroying-server')],
    ['Server whose destroy failed', (page) => gotoServer(page, 'destroy-failed')],
    [
        'Remove a creation the provider refused',
        async (page) => {
            await gotoServer(page, 'refused-create')
            await page.getByRole('button', { name: 'Remove', exact: true }).click()
            await dialog(page).getByRole('button', { name: 'Keep it' }).waitFor()
        }
    ],
    ['Setup', direct('/setup')],
    ['General settings', direct('/settings')],
    ['Team settings', direct('/settings/team')],
    ['Cloud providers settings', direct('/settings/cloud-providers')],
    [
        'Team settings right after an invitation is sent',
        async (page) => {
            const email = `${own(test.info(), 'a11y')}@coresmith.test`

            await page.goto('/settings/team')
            await page.getByRole('button', { name: 'Invite someone' }).click()
            await dialog(page).getByLabel('Email address').fill(email)
            await dialog(page).getByRole('button', { name: 'Add to the team' }).click()
            await page
                .getByTestId('invitation-row')
                .filter({ hasText: email })
                .getByRole('button', { name: `Copy link for ${email}` })
                .waitFor()
        }
    ],
    [
        'Invite someone dialog',
        async (page) => {
            await page.goto('/settings/team')
            await page.getByRole('button', { name: 'Invite someone' }).click()
            await dialog(page).getByLabel('Email address').waitFor()
        }
    ],
    [
        'Team settings after a link could not be copied',
        async (page) => {
            const email = `${own(test.info(), 'a11y-nocopy')}@coresmith.test`

            await refuseClipboard(page)
            await page.goto('/settings/team')
            await page.getByRole('button', { name: 'Invite someone' }).click()
            await dialog(page).getByLabel('Email address').fill(email)
            await dialog(page).getByRole('button', { name: 'Add to the team' }).click()

            const row = page.getByTestId('invitation-row').filter({ hasText: email })

            await row.getByRole('button', { name: `Copy link for ${email}` }).click()
            await row.getByRole('status').waitFor()
        }
    ],
    ['Invitation for another account', direct(`/invitations/${WAITING_INVITATION}`)],
    [
        'Access dialog',
        async (page) => {
            await page.goto('/settings/team')
            await page.getByRole('button', { name: 'Access for Noor Haddad' }).click()
            await dialog(page).getByRole('checkbox', { name: 'forge-01', exact: true }).waitFor()
        }
    ],
    [
        'Add a provider dialog',
        async (page) => {
            await page.goto('/settings/cloud-providers')
            await page.getByTestId('cloud-providers-card').getByRole('button', { name: 'Add a provider' }).click()
            await dialog(page).waitFor()
        }
    ],
    [
        'Replace token dialog',
        async (page) => {
            await page.goto('/settings/cloud-providers')
            await page
                .getByTestId('cloud-account-row')
                .filter({ hasText: 'Linode' })
                .getByRole('button', { name: 'Replace token' })
                .click()
            await dialog(page).getByLabel('API token').waitFor()
        }
    ],
    [
        'Rename account dialog',
        async (page) => {
            await page.goto('/settings/cloud-providers')
            await page
                .getByTestId('cloud-account-row')
                .filter({ hasText: 'Linode' })
                .getByRole('button', { name: 'Rename' })
                .click()
            await dialog(page).getByLabel('Name').waitFor()
        }
    ],
    [
        'Remove account dialog',
        async (page) => {
            await page.goto('/settings/cloud-providers')
            await page.getByTestId('cloud-providers-card').getByRole('button', { name: 'Remove DigitalOcean' }).click()
            await dialog(page).getByRole('button', { name: 'Remove account' }).waitFor()
        }
    ],
    [
        'Database backups to S3 dialog',
        async (page) => {
            await page.goto('/settings/team')
            await page.getByTestId('offsite-backups-card').getByRole('button', { name: 'Set up' }).click()
            await dialog(page).getByLabel('Bucket').waitFor()
        }
    ],
    ['Git settings', direct('/settings/git')],
    ['Notification settings', direct('/settings/notifications')],
    ['API tokens', direct('/settings/api-tokens')],
    ['Profile', direct('/settings/profile')],
    ['Security', openSecurity],
    [
        'Account dialog',
        async (page) => {
            await page.goto('/dashboard')
            await page.getByRole('button', { name: 'Account' }).click()
            await page.getByTestId('team-switcher').waitFor()
        }
    ],
    [
        'Explorer opened over the page',
        async (page) => {
            await page.setViewportSize({ width: 1024, height: 768 })
            await page.goto('/dashboard')
            await page.getByRole('button', { name: 'Show the explorer' }).click()
            await page.getByRole('navigation', { name: 'Explorer' }).waitFor()
        }
    ],
    [
        'Attention list',
        async (page) => {
            await page.setViewportSize({ width: 1280, height: 800 })
            await page.goto('/dashboard')
            await page.getByTestId('fleet-status').click()
            await page.getByRole('dialog', { name: 'Needs attention' }).waitFor()
        }
    ]
]

const OTHER_TEAM_PAGES: [string, Visit][] = [
    ['Team settings with a domain waiting for DNS', direct('/acme/settings/team')],
    ['Team settings with a verified domain', direct('/northwind/settings/team')],
    ['Git settings before GitHub is connected', direct('/acme/settings/git')],
    ['Git settings with a suspended GitHub installation', direct('/paused/settings/git')],
    ['Setup before GitHub is connected', direct('/acme/setup')],
    ['Setup with a provider to connect', direct('/foundry/setup?step=1')],
    ['Setup while a server is being created', direct('/kiln/setup?step=2')],
    ['Projects with more than a page', direct('/quarry/projects')],
    ['Deleted databases with more than a page', direct('/quarry/servers/quarry-01/databases')],
    [
        'Setup for a member before GitHub is connected',
        async (page) => {
            await openSetupWith(page, 'acme', {
                can_manage: false,
                connect_href: null,
                registration: null,
                elsewhere: null
            })
            await page.getByTestId('setup-step').getByText('An owner or admin connects GitHub.').waitFor()
        }
    ]
]

const GUEST_PAGES: [string, string][] = [
    ['Landing', '/'],
    ['Sign in', '/login'],
    ['Sign in to a team with single sign-on', '/northwind/login'],
    ['Single sign-on', '/sso'],
    ['Forgot password', '/forgot-password'],
    ['Invitation', `/invitations/${WAITING_INVITATION}`],
    ['Invitation that has expired', `/invitations/${EXPIRED_INVITATION}`],
    ['Page not found', '/no-such-page']
]

for (const theme of ['light', 'dark'] as const) {
    test.describe(`accessibility in ${theme}`, () => {
        for (const [label, visit] of PAGES) {
            test(`${label} has no serious or critical violations`, async ({ page }) => {
                await useTheme(page, theme)
                await visit(page)

                expect(await blockingViolations(page), `${label} in ${theme}`).toEqual([])
            })
        }

        for (const [label, visit] of OTHER_TEAM_PAGES) {
            test(`${label} has no serious or critical violations`, async ({ page }) => {
                await useTheme(page, theme)
                await visit(page)

                const violations = await blockingViolations(page)

                await page.goto('/monoven/dashboard')

                expect(violations, `${label} in ${theme}`).toEqual([])
            })
        }
    })

    test.describe(`accessibility on a team's own domain in ${theme}`, () => {
        const origin = process.env.APP_URL ?? `http://127.0.0.1:${process.env.E2E_PORT ?? 8123}`

        test.use({ proxy: { server: origin } })

        test.afterEach(async ({ page }) => {
            await backToMonoven(page)
        })

        test("Setup on a team's own domain before GitHub is connected has no serious or critical violations", async ({
            page,
            context
        }) => {
            await useTheme(page, theme)

            const cookies = await context.cookies(origin)

            await context.addCookies(
                cookies.map(({ name, value }) => ({ name, value, domain: 'panel.northwind.test', path: '/' }))
            )
            await page.goto('http://panel.northwind.test/setup')
            await page.getByTestId('setup-step').getByText('GitHub sends you back there.').waitFor()

            expect(await blockingViolations(page), `Setup on a team's own domain in ${theme}`).toEqual([])
        })
    })

    asGuest.describe(`guest accessibility in ${theme}`, () => {
        for (const [label, path] of GUEST_PAGES) {
            asGuest(`${label} has no serious or critical violations`, async ({ page }) => {
                await useTheme(page, theme)
                await page.goto(path)

                expect(await blockingViolations(page), `${label} in ${theme}`).toEqual([])
            })
        }
    })
}

test('reduced motion stops looping animations instead of speeding them up', async ({ page }) => {
    await page.goto('/dashboard')

    const spinner = await page.evaluate(() => {
        const probe = document.createElement('div')
        probe.className = 'animate-spin'
        document.body.append(probe)
        const { animationName, animationIterationCount } = getComputedStyle(probe)
        probe.remove()

        return { animationName, animationIterationCount }
    })

    expect(spinner).toEqual({ animationName: 'spin', animationIterationCount: '1' })
})
