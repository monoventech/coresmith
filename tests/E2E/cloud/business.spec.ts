import { readFileSync } from 'node:fs'
import { dialog, expect, own, pageData, test, toast } from '../support/fixtures'

test.describe('the audit log on coresmith cloud', () => {
    test.afterEach(async ({ page }) => {
        await page.goto('/monoven/dashboard')
    })

    test('a business team downloads its audit log', async ({ page }) => {
        await page.goto('/atelier/audit-log')

        const [download] = await Promise.all([page.waitForEvent('download'), page.getByTestId('audit-export').click()])

        expect(download.suggestedFilename()).toMatch(/^coresmith-atelier-audit-\d{4}-\d{2}-\d{2}\.csv$/)

        const lines = readFileSync(await download.path(), 'utf8')
            .trim()
            .split('\n')

        expect(lines[0]).toBe('time,actor,actor_email,event,subject_type,subject,details')
        expect(lines.some((line) => line.includes('server_provisioned,server,atelier-01'))).toBe(true)
    })

    test('a pro team downloads its audit log too', async ({ page }) => {
        await page.goto('/monoven/audit-log')

        await expect(page.getByRole('heading', { level: 1, name: 'Audit log' })).toBeVisible()
        await expect(page.getByTestId('plan-note')).toHaveCount(0)

        const [download] = await Promise.all([page.waitForEvent('download'), page.getByTestId('audit-export').click()])

        expect(download.suggestedFilename()).toMatch(/^coresmith-monoven-audit-\d{4}-\d{2}-\d{2}\.csv$/)
    })
})

test.describe('database backups to s3 on coresmith cloud', () => {
    test.afterEach(async ({ page }) => {
        await page.goto('/monoven/dashboard')
    })

    test('a business team sends its databases to s3', async ({ page }, testInfo) => {
        await page.goto(`/${own(testInfo, 'vault')}/settings/team`)

        const card = page.getByTestId('offsite-backups-card')

        await card.getByRole('button', { name: 'Set up' }).click()
        await dialog(page).getByLabel('Region').fill('eu-central-1')
        await dialog(page).getByLabel('Bucket').fill('vault-backups')
        await dialog(page).getByLabel('Access key ID').fill('AKIAEXAMPLE0000000000')
        await dialog(page).getByLabel('Secret access key').fill('an-e2e-secret-access-key')
        await dialog(page).getByRole('button', { name: 'Save' }).click()

        await expect(toast(page)).toContainText('Saved.')
        await expect(card).toContainText('s3://vault-backups/')

        const data = await pageData(page)

        expect(data).toContain('vault-backups')
        expect(data).not.toContain('an-e2e-secret-access-key')

        await card.getByRole('button', { name: 'Remove' }).click()
        await dialog(page).getByRole('button', { name: 'Remove destination' }).click()

        await expect(card.getByRole('button', { name: 'Set up' })).toBeVisible()
    })

    test('a pro team sends backups to s3 every night, and every hour is part of business', async ({ page }) => {
        await page.goto('/monoven/settings/team')

        const card = page.getByTestId('offsite-backups-card')

        await expect(card).not.toContainText('Database backups to S3 are part of')
        await card.getByRole('button', { name: 'Set up' }).click()

        const nightly = dialog(page).getByTestId('offsite-nightly')

        await expect(nightly).toContainText('Every night at 02:30')
        await expect(nightly).toContainText('Hourly backups to S3 are part of Business.')
        await expect(dialog(page).getByLabel('How often')).toHaveCount(0)

        await dialog(page).getByRole('button', { name: 'Cancel' }).click()
        await expect(dialog(page)).toBeHidden()
    })

    test('a team below pro can still see and remove its destination', async ({ page }, testInfo) => {
        await page.goto(`/${own(testInfo, 'leftover')}/settings/team`)

        const card = page.getByTestId('offsite-backups-card')

        await expect(card).toContainText('Database backups to S3 are part of Pro and Business.')
        await expect(card).toContainText('s3://leftover-backups/')
        await expect(card.getByText('On', { exact: true })).toHaveCount(0)
        await expect(card.getByRole('button', { name: 'Change' })).toHaveCount(0)
        await expect(card.getByRole('button', { name: 'Set up' })).toHaveCount(0)

        await card.getByRole('button', { name: 'Remove' }).click()
        await dialog(page).getByRole('button', { name: 'Remove destination' }).click()

        await expect(toast(page)).toContainText('Removed. Databases are no longer sent to S3.')
        await expect(card).not.toContainText('s3://leftover-backups/')
        await expect(card).toContainText('Database backups to S3 are part of Pro and Business.')
        await expect(card.getByRole('button', { name: 'Remove' })).toHaveCount(0)
    })

    test('a redis database says nothing about s3', async ({ page }) => {
        await page.goto('/atelier/dashboard')
        await page.getByTestId('server-card').getByRole('link', { name: 'atelier-01', exact: true }).click()
        await page
            .getByRole('navigation', { name: 'Server sections' })
            .getByRole('link', { name: 'Databases', exact: true })
            .click()
        await page.getByTestId('databases-table').getByRole('link').filter({ hasText: 'atelier_cache' }).click()

        await expect(page.getByRole('heading', { level: 1, name: 'atelier_cache', exact: true })).toBeVisible()
        await expect(page.getByTestId('offsite-status')).toHaveCount(0)
    })

    test('a failing database shows on the team tab and on its own page', async ({ page }) => {
        await page.goto('/atelier/settings/team')

        await expect(page.getByTestId('offsite-backups-card')).toContainText('Failing')
        await expect(page.getByTestId('offsite-backups-card')).toContainText('s3://atelier-backups/nightly')

        await page.goto('/atelier/dashboard')
        await page.getByTestId('server-card').getByRole('link', { name: 'atelier-01', exact: true }).click()
        await page
            .getByRole('navigation', { name: 'Server sections' })
            .getByRole('link', { name: 'Databases', exact: true })
            .click()
        await page.getByTestId('databases-table').getByRole('link').filter({ hasText: 'atelier_main' }).click()

        await expect(page.getByTestId('offsite-status')).toContainText('Last sent to S3')

        await page.goBack()
        await page.getByTestId('databases-table').getByRole('link').filter({ hasText: 'atelier_legacy' }).click()

        await expect(page.getByTestId('offsite-status')).toContainText('The bucket refused the upload')
    })
})
