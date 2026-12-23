import type { Page } from '@playwright/test'
import { backToMonoven, expect, nav, test } from './support/fixtures'

async function slowly(page: Page, pattern: string) {
    await page.route(pattern, async (route) => {
        if (route.request().headers()['x-inertia'] === undefined) {
            await route.fallback()

            return
        }

        await new Promise((resolve) => setTimeout(resolve, 1500))
        await route.continue().catch(() => undefined)
    })
}

test.describe('paging by keyboard leaves focus where the page moved to', () => {
    test('a list that moves to its heading lands on the heading and says the new range', async ({ page }) => {
        try {
            await page.goto('/quarry/projects')

            const unfiled = page.getByRole('navigation', { name: 'App pages' })

            await unfiled.getByTestId('pager-next').focus()
            await page.keyboard.press('Enter')

            await expect(unfiled.getByTestId('pager-range')).toHaveText('51 of 51 apps')
            await expect(page.getByRole('heading', { name: 'No project' })).toBeFocused()
            await expect(page.getByTestId('announcer')).toHaveText('51 of 51 apps')
        } finally {
            await backToMonoven(page)
        }
    })

    test('a list that moves to the top lands on the page', async ({ page }) => {
        try {
            await page.goto('/quarry/projects')

            const projects = page.getByRole('navigation', { name: 'Project pages' })

            await projects.getByTestId('pager-next').focus()
            await page.keyboard.press('Enter')

            await expect(projects.getByTestId('pager-range')).toHaveText('13 of 13 projects')
            await expect(page.locator('#main')).toBeFocused()
            await expect(page.getByTestId('announcer')).toHaveText('13 of 13 projects')
        } finally {
            await backToMonoven(page)
        }
    })

    test('a list that pages in place keeps focus in the pager and in view, on the range when the control is gone', async ({
        page
    }) => {
        try {
            await page.goto('/quarry/servers/quarry-01/databases')

            const pager = page.getByRole('navigation', { name: 'Deleted database pages' })

            await pager.getByTestId('pager-next').focus()
            await page.keyboard.press('Enter')

            await expect(pager.getByTestId('pager-range')).toHaveText('11 of 11 deleted databases')
            await expect(pager.getByTestId('pager-range')).toBeFocused()

            await pager.getByTestId('pager-previous').focus()
            await page.keyboard.press('Enter')

            await expect(pager.getByTestId('pager-range')).toHaveText('1–10 of 11 deleted databases')
            await expect(pager.getByTestId('pager-range')).toBeFocused()
            await expect(pager.getByTestId('pager-range')).toBeInViewport()
        } finally {
            await backToMonoven(page)
        }
    })

    test('a list that pages in place keeps focus on the page number pressed', async ({ page, isMobile }) => {
        test.skip(isMobile, 'Page numbers are hidden below 640px, so phones page with Newer and Older only')

        try {
            await page.goto('/quarry/servers/quarry-01/databases')

            const pager = page.getByRole('navigation', { name: 'Deleted database pages' })

            await pager.getByRole('link', { name: 'Page 2' }).focus()
            await page.keyboard.press('Enter')

            await expect(pager.getByTestId('pager-range')).toHaveText('11 of 11 deleted databases')
            await expect(pager.getByRole('link', { name: 'Page 2' })).toBeFocused()
        } finally {
            await backToMonoven(page)
        }
    })

    test('a page that arrives after focus moved on leaves focus where it is', async ({ page }) => {
        try {
            await slowly(page, '**/quarry/projects?page=2*')
            await page.goto('/quarry/projects')
            await page.getByRole('navigation', { name: 'App pages' }).getByTestId('pager-next').focus()
            await page.keyboard.press('Enter')
            await page.keyboard.press('ControlOrMeta+K')

            const search = page.getByRole('dialog', { name: 'Command palette' }).getByLabel('Search commands')

            await expect(search).toBeFocused()
            await expect(page.getByTestId('no-project').getByTestId('pager-range')).toHaveText('51 of 51 apps')
            await page.waitForTimeout(400)
            await expect(search).toBeFocused()
            await expect(page.getByTestId('announcer')).toHaveText('')
            await page.keyboard.press('Escape')
        } finally {
            await backToMonoven(page)
        }
    })

    test('a page change that was cut short leaves the next page alone', async ({ page }) => {
        try {
            await slowly(page, '**/quarry/projects?page=2*')
            await page.goto('/quarry/projects')
            await page.getByRole('navigation', { name: 'App pages' }).getByTestId('pager-next').focus()
            await page.keyboard.press('Enter')
            await nav(page).getByRole('link', { name: 'Releases' }).click()

            await expect(page.getByRole('navigation', { name: 'App pages' }).getByTestId('pager-range')).toHaveText(
                /^1–50 of \d+ apps$/
            )
            await page.waitForTimeout(400)
            await expect(page.locator('#main')).not.toBeFocused()
            await expect(page.getByTestId('announcer')).toHaveText('')
        } finally {
            await backToMonoven(page)
        }
    })
})
