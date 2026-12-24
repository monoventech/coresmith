import type { Page } from '@playwright/test'
import {
    blockingViolations,
    dialog,
    expect,
    gotoDatabase,
    gotoServerTab,
    test,
    toast,
    useTheme
} from './support/fixtures'

test.use({ reducedMotion: 'reduce' })

async function openDeleted(page: Page) {
    await gotoServerTab(page, 'bench-01', 'Databases')
    await page.getByTestId('deleted-databases').getByRole('link').filter({ hasText: 'bench_orders' }).click()
    await page.waitForURL(/\/databases\/bench_orders$/)
    await expect(page.getByRole('heading', { level: 1, name: 'bench_orders', exact: true })).toBeVisible()
}

test.describe('deleted databases', () => {
    test('deleting a database that has backups says it can come back for 7 days', async ({ page }) => {
        await gotoDatabase(page, 'bench-01', 'bench_archive')

        await page.getByRole('button', { name: 'Delete this database' }).click()
        await expect(dialog(page)).toContainText(
            "For 7 days, you can bring it back from the server's Databases tab. Back it up first if you need its latest changes."
        )
        await dialog(page).getByRole('button', { name: 'Keep it' }).click()
        await expect(dialog(page)).toHaveCount(0)
    })

    test('the Databases tab lists a database deleted this week and not one past its week', async ({ page }) => {
        await gotoServerTab(page, 'bench-01', 'Databases')
        const deleted = page.getByTestId('deleted-databases')

        await expect(deleted.getByRole('heading', { level: 2, name: 'Deleted databases' })).toBeVisible()
        await expect(deleted).toContainText(
            "Coresmith keeps a deleted database's backups for 7 days. Open one to bring it back."
        )
        await expect(deleted.getByTestId('deleted-database')).toHaveCount(1)
        await expect(deleted.getByTestId('deleted-database')).toContainText('bench_orders')
        await expect(deleted).not.toContainText('bench_ledger_old')
        await expect(page.getByTestId('databases-table')).not.toContainText('bench_orders')
        expect(await blockingViolations(page)).toEqual([])
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`a deleted database's page says what stays and how to bring it back, in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await openDeleted(page)

            await expect(page.getByTestId('deleted-summary')).toContainText('PostgreSQL · on bench-01 · deleted')
            await expect(page.getByTestId('deleted-notice')).toContainText(
                'Coresmith keeps its backups on bench-01 until'
            )
            await expect(page.getByTestId('backups-schedule')).toHaveText(
                'Bring bench_orders back from one of these. Coresmith makes a new database and leaves the backups as they are.'
            )
            await expect(page.getByTestId('backup-row')).toHaveCount(2)
            await expect(page.getByTestId('deleted-danger-zone')).toBeVisible()
            expect(await blockingViolations(page)).toEqual([])
        })
    }

    test('a backup brings it back as a new database, and a server that does not answer says so', async ({ page }) => {
        await openDeleted(page)

        await page.getByRole('button', { name: 'Bring back bench_orders from the backup of Dec 21, 02:30' }).click()
        await expect(
            dialog(page).getByRole('heading', { name: 'Bring bench_orders back from Dec 21, 02:30?' })
        ).toBeVisible()
        await expect(dialog(page)).toContainText('Then you can switch the apps that used bench_orders to it.')

        const asked = page.waitForRequest((request) => request.method() === 'POST' && /\/copy$/.test(request.url()))
        await dialog(page).getByRole('button', { name: 'Bring it back' }).click()

        expect((await asked).postDataJSON()).toMatchObject({ stamp: '20261221023000' })
        await expect(toast(page)).toContainText("Coresmith couldn't reach bench-01 to list its backups.", {
            timeout: 20_000
        })
        await expect(dialog(page)).toHaveCount(0)
    })

    test('deleting its backups asks for the name, and a server that does not answer keeps them', async ({ page }) => {
        await openDeleted(page)

        await page.getByRole('button', { name: 'Delete its backups' }).click()
        await expect(dialog(page).getByRole('heading', { name: 'Delete the backups of bench_orders?' })).toBeVisible()
        const confirm = dialog(page).getByRole('button', { name: 'Delete them' })
        await expect(confirm).toBeDisabled()

        await dialog(page).getByLabel('Type bench_orders to confirm').fill('bench_orders')
        await confirm.click()

        await expect(toast(page)).toContainText(
            "Coresmith couldn't reach bench-01, so the backups of bench_orders are still there. Try again once it's online.",
            { timeout: 20_000 }
        )
        await expect(page.getByTestId('deleted-notice')).toBeVisible()
    })
})
