import type { Page } from '@playwright/test'
import {
    backToMonoven,
    blockingViolations,
    dialog,
    expect,
    expectWayBack,
    goWayBack,
    nav,
    own,
    test,
    toast,
    useTheme
} from './support/fixtures'

function card(page: Page, name: string) {
    return page.getByTestId('project-card').filter({ has: page.getByRole('link', { name, exact: true }) })
}

function appRow(page: Page, name: string) {
    return page.getByTestId('project-app').filter({ has: page.getByRole('link', { name, exact: true }) })
}

function fleetViews(page: Page) {
    return page.getByRole('navigation', { name: 'Fleet views' })
}

test.describe('projects', () => {
    test('the fleet switches between its servers and its projects', async ({ page }) => {
        await page.goto('/dashboard')
        await fleetViews(page).getByRole('link', { name: 'Projects', exact: true }).click()
        await page.waitForURL(/\/projects$/)

        await expect(page.getByRole('heading', { level: 1 })).toHaveText('Your fleet')
        await expect(card(page, 'Atlas')).toContainText(/\d+ apps? · 1 database/)
        const storefront = card(page, 'Storefront').getByTestId('project-card-app')

        await expect(storefront.filter({ hasText: /^\s*storefront production\s*$/ })).toHaveCount(1)
        await expect(storefront.filter({ hasText: /^\s*storefront-staging staging\s*$/ })).toHaveCount(1)
        await expect(page.getByTestId('no-project')).toContainText('apex-shop')
        await expect(page.getByTestId('no-project').getByTestId('pager-range')).toHaveText(/^1–50 of \d+ apps$/)
        await expect(nav(page).getByRole('link', { name: 'Fleet', exact: true })).toHaveAttribute(
            'aria-current',
            'page'
        )

        await fleetViews(page).getByRole('link', { name: 'Servers', exact: true }).click()
        await page.waitForURL(/\/dashboard$/)
        await expect(page.getByTestId('server-card').first()).toBeVisible()
    })

    test('apps in no project come fifty a page, and the next page opens in place', async ({ page }) => {
        await page.goto('/projects')

        const unfiled = page.getByTestId('no-project')

        await expect(unfiled.getByTestId('pager-range')).toHaveText(/^1–50 of \d+ apps$/)
        await expect(unfiled.getByRole('link', { name: 'ledger', exact: true })).toHaveCount(0)

        await unfiled.getByTestId('pager-next').click()

        await expect(unfiled.getByTestId('pager-range')).toHaveText(/^51–100 of \d+ apps$/)
        await expect(unfiled.getByRole('link', { name: 'ledger', exact: true })).toBeVisible()
        await expect(page).toHaveURL(/[?&]page=2/)
    })

    test('projects come twelve a page, and a card names four apps and counts the rest', async ({ page }) => {
        try {
            await page.goto('/quarry/projects')

            const pager = page.getByRole('navigation', { name: 'Project pages' })

            await expect(pager.getByTestId('pager-range')).toHaveText('1–12 of 13 projects')
            await expect(page.getByTestId('project-card')).toHaveCount(12)
            await expect(card(page, 'Seam 01').getByTestId('project-card-app')).toHaveCount(4)
            await expect(card(page, 'Seam 01')).toContainText('and 2 more')

            await pager.getByTestId('pager-next').click()

            await expect(pager.getByTestId('pager-range')).toHaveText('13 of 13 projects')
            await expect(page.getByTestId('project-card')).toHaveCount(1)
            await expect(card(page, 'Seam 13')).toBeVisible()
            await expect(page).toHaveURL(/[?&]projects_page=2/)
        } finally {
            await backToMonoven(page)
        }
    })

    test('paging the projects, then the apps in no project, keeps each list on its page', async ({ page }) => {
        try {
            await page.goto('/quarry/projects')

            const projects = page.getByRole('navigation', { name: 'Project pages' })
            const unfiled = page.getByRole('navigation', { name: 'App pages' })

            await projects.getByTestId('pager-next').click()
            await expect(projects.getByTestId('pager-range')).toHaveText('13 of 13 projects')

            await unfiled.getByTestId('pager-next').click()
            await expect(unfiled.getByTestId('pager-range')).toHaveText('51 of 51 apps')
            await expect(projects.getByTestId('pager-range')).toHaveText('13 of 13 projects')
            await expect(page).toHaveURL(/[?&]projects_page=2/)
            await expect(page).toHaveURL(/[?&]page=2/)

            await projects.getByTestId('pager-previous').click()
            await expect(projects.getByTestId('pager-range')).toHaveText('1–12 of 13 projects')
            await expect(unfiled.getByTestId('pager-range')).toHaveText('51 of 51 apps')
            await expect(page).toHaveURL(/[?&]page=2/)
        } finally {
            await backToMonoven(page)
        }
    })

    test('a project page shows each app with its tags and last deploy, then deploys, servers and who can see it', async ({
        page
    }) => {
        await page.goto('/projects')
        await card(page, 'Storefront').getByRole('link', { name: 'Storefront', exact: true }).click()

        await expect(page.getByRole('heading', { level: 1, name: 'Storefront' })).toBeVisible()
        await expect(page.getByText(/^\d+ apps · on \d+ servers$/)).toBeVisible()
        await expect(appRow(page, 'storefront').getByTestId('app-tags')).toHaveText('production')
        await expect(appRow(page, 'storefront-staging').getByTestId('app-tags')).toHaveText('staging')
        await expect(appRow(page, 'storefront').getByTestId('last-deploy')).not.toHaveText('Not deployed yet')
        await expect(appRow(page, 'storefront').getByRole('button', { name: 'Deploy storefront' })).toBeVisible()
        await expect(page.getByTestId('project-deploys')).toContainText('Recent deploys')
        await expect(page.getByTestId('project-servers').getByRole('link', { name: 'forge-01' })).toBeVisible()
        await expect(page.getByTestId('project-servers').getByRole('link', { name: 'forge-02' })).toBeVisible()
        await expect(
            page.getByTestId('project-people').getByRole('listitem').filter({ hasText: 'Ines Duarte' })
        ).toContainText('Shared in part')
        await expect(nav(page).getByRole('link', { name: 'Fleet', exact: true })).toHaveAttribute(
            'aria-current',
            'page'
        )

        await expectWayBack(page, 'Projects')
        await goWayBack(page, 'Projects')
        await page.waitForURL(/\/projects$/)
    })

    test('a live app and a healthy server have still dots on the project page', async ({ page }) => {
        await page.goto('/projects')
        await card(page, 'Storefront').getByRole('link', { name: 'Storefront', exact: true }).click()

        const server = page.getByTestId('project-servers').getByRole('listitem').filter({ hasText: 'forge-01' })

        await expect(appRow(page, 'storefront').locator('.rounded-full').first()).toHaveCSS('animation-name', 'none')
        await expect(server.locator('.rounded-full').first()).toHaveCSS('animation-name', 'none')
    })

    test('an app page names the project it is in', async ({ page }) => {
        await page.goto('/projects')
        await card(page, 'Atlas').getByRole('link', { name: 'Atlas', exact: true }).click()
        await appRow(page, 'atlas').getByRole('link', { name: 'atlas', exact: true }).click()

        await expect(page.getByRole('heading', { level: 1, name: 'atlas' })).toBeVisible()
        await page.getByTestId('app-project').getByRole('link', { name: 'Atlas', exact: true }).click()
        await expect(page.getByRole('heading', { level: 1, name: 'Atlas' })).toBeVisible()
    })

    test('a project is created, filled, emptied, renamed and deleted', async ({ page }, testInfo) => {
        const name = own(testInfo, 'Launch', ' ')
        const app = own(testInfo, 'filed')

        await page.goto('/projects')
        await page.getByRole('button', { name: 'Create a project' }).click()
        await dialog(page).getByLabel('Project name').fill(name)
        await dialog(page).getByRole('button', { name: 'Create project' }).click()

        await expect(page.getByRole('heading', { level: 1, name })).toBeVisible()
        await expect(toast(page)).toContainText(`Created ${name}.`)
        await expect(page.getByText(`Nothing in ${name} yet.`)).toBeVisible()

        await page.getByRole('button', { name: 'Add existing' }).click()
        await expect(dialog(page)).toContainText(`Anyone ${name} is shared with will see what you add.`)
        await dialog(page).getByRole('checkbox', { name: app, exact: true }).click()
        await dialog(page)
            .getByRole('button', { name: `Add to ${name}` })
            .click()

        await expect(toast(page)).toContainText(`Added to ${name}.`)
        await expect(appRow(page, app)).toBeVisible()

        await appRow(page, app)
            .getByRole('button', { name: `Take out ${app} from ${name}` })
            .click()
        await expect(toast(page)).toContainText(`Took ${app} out of ${name}.`)
        await expect(page.getByText(`Nothing in ${name} yet.`)).toBeVisible()

        await page.getByRole('button', { name: 'Rename', exact: true }).click()
        await dialog(page).getByLabel('Project name').fill(`${name} app`)
        await dialog(page).getByRole('button', { name: 'Save' }).click()
        await expect(page.getByRole('heading', { level: 1, name: `${name} app` })).toBeVisible()

        await page.getByRole('button', { name: 'Delete', exact: true }).click()
        await dialog(page)
            .getByRole('button', { name: `Delete ${name} app` })
            .click()

        await page.waitForURL(/\/projects$/)
        await expect(toast(page)).toContainText(`Deleted ${name} app.`)
        await expect(card(page, `${name} app`)).toHaveCount(0)
    })

    test('a duplicate project name says what to do', async ({ page }) => {
        await page.goto('/projects')
        await page.getByRole('button', { name: 'Create a project' }).click()
        await dialog(page).getByLabel('Project name').fill('storefront')
        await dialog(page).getByRole('button', { name: 'Create project' }).click()

        await expect(dialog(page)).toContainText("There's already a project called Storefront.")
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the project page is accessible in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await page.goto('/projects')
            await card(page, 'Storefront').getByRole('link', { name: 'Storefront', exact: true }).click()
            await expect(page.getByRole('heading', { level: 1, name: 'Storefront' })).toBeVisible()

            expect(await blockingViolations(page)).toEqual([])
        })
    }
})

test.describe('a team without projects', () => {
    test.afterEach(async ({ page }) => {
        await page.goto('/monoven/dashboard')
    })

    test('still lists the apps outside every project', async ({ page }) => {
        await page.goto('/acme/projects')

        await expect(page.getByText('No projects yet.')).toBeVisible()
        await page.getByTestId('no-project').getByRole('link', { name: 'acme-portal', exact: true }).click()

        await expect(page.getByRole('heading', { level: 1, name: 'acme-portal' })).toBeVisible()
    })
})
