import { backToMonoven, expect, test } from './support/fixtures'

test.describe('paging by keyboard leaves focus where the page moved to', () => {
    test('a list that moves to its heading lands on the heading and says the new range', async ({ page }) => {
        try {
            await page.goto('/quarry/projects')

            const unfiled = page.getByRole('navigation', { name: 'App pages' })

            await unfiled.getByTestId('pager-next').focus()
            await page.keyboard.press('Enter')

            await expect(unfiled.getByTestId('pager-range')).toHaveText('51 of 51 apps')
            await expect(page.getByRole('heading', { name: 'No project' })).toBeFocused()
            await expect(unfiled.getByTestId('pager-said')).toHaveText('51 of 51 apps')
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
            await expect(projects.getByTestId('pager-said')).toHaveText('13 of 13 projects')
        } finally {
            await backToMonoven(page)
        }
    })

    test('a list that pages in place keeps focus in the pager, on the range when the control is gone', async ({
        page
    }) => {
        try {
            await page.goto('/quarry/servers/quarry-01/databases')

            const pager = page.getByRole('navigation', { name: 'Deleted database pages' })

            await pager.getByTestId('pager-next').focus()
            await page.keyboard.press('Enter')

            await expect(pager.getByTestId('pager-range')).toHaveText('11 of 11 deleted databases')
            await expect(pager.getByTestId('pager-range')).toBeFocused()
            await expect(pager.getByTestId('pager-said')).toHaveText('11 of 11 deleted databases')

            await pager.getByTestId('pager-previous').focus()
            await page.keyboard.press('Enter')

            await expect(pager.getByTestId('pager-range')).toHaveText('1–10 of 11 deleted databases')
            await expect(pager.getByTestId('pager-range')).toBeFocused()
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
})
