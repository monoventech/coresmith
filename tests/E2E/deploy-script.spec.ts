import type { Page } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import {
    blockingViolations,
    dialog,
    expect,
    gotoApplication,
    isMobile,
    main,
    own,
    test,
    toast,
    useTheme
} from './support/fixtures'

function card(page: Page) {
    return page.getByTestId('deploy-script')
}

test.describe('the deploy script', () => {
    test.beforeEach(({ page: _page }, testInfo) => {
        test.skip(isMobile(testInfo), 'The deploy script card is hidden on phones, like Environment and Cron jobs')
    })

    test('migrations can be turned off and on, and the default script follows', async ({ page }, testInfo) => {
        await gotoApplication(page, 'bench-01', own(testInfo, 'migrate'))

        const toggle = card(page).getByTestId('toggle-run-migrations')
        const preview = card(page).getByTestId('deploy-script-preview')

        await expect(toggle).toContainText(
            'Each deploy runs php artisan migrate --force before the new release goes live.'
        )
        await expect(preview).toContainText('php artisan migrate --force')

        await toggle.getByRole('switch', { name: 'Run migrations' }).click()

        await expect(toast(page)).toContainText('Saved.')
        await expect(toggle).toContainText(
            'Deploys skip php artisan migrate --force. Run it yourself when the schema changes.'
        )
        await expect(preview).not.toContainText('migrate')

        await toggle.getByRole('switch', { name: 'Run migrations' }).click()

        await expect(toggle).toContainText(
            'Each deploy runs php artisan migrate --force before the new release goes live.'
        )
        await expect(preview).toContainText('php artisan migrate --force')
    })

    test("shows Coresmith's default, takes a script of your own, and goes back to the default", async ({
        page
    }, testInfo) => {
        const app = own(testInfo, 'filed')

        await gotoApplication(page, 'bench-01', app)
        await expect(card(page)).toContainText('The first command that fails stops the deploy')
        await expect(card(page).getByTestId('deploy-script-preview')).toContainText(
            'composer install --no-dev --optimize-autoloader --no-interaction'
        )
        await expect(card(page)).not.toContainText('Your own')

        await card(page).getByRole('button', { name: 'Edit script' }).click()
        await expect(dialog(page)).toContainText(`Deploy script for ${app}`)

        const script = dialog(page).getByRole('textbox', { name: 'Script' })

        await expect(script).toHaveValue(/^composer install/)
        await script.fill('cd apps/web\nbun install --frozen-lockfile\nbun run build')
        await dialog(page).getByRole('button', { name: 'Save script' }).click()

        await expect(toast(page)).toContainText('Saved. The next deploy runs it.')
        await expect(dialog(page)).toHaveCount(0)
        await expect(card(page)).toContainText('Your own')
        await expect(card(page).getByTestId('deploy-script-preview').getByRole('listitem')).toHaveText([
            /cd apps\/web$/,
            /bun install --frozen-lockfile$/,
            /bun run build$/
        ])
        await expect(card(page)).toContainText('Your script decides whether migrations run')

        await card(page).getByRole('button', { name: 'Use the default' }).click()
        await expect(toast(page)).toContainText("Back to Coresmith's default.")
        await expect(card(page)).not.toContainText('Your own')
        await expect(card(page).getByTestId('deploy-script-preview')).toContainText('composer install')
    })

    test('checks a draft before it is saved, and the saved script on the card', async ({ page }, testInfo) => {
        await gotoApplication(page, 'bench-01', own(testInfo, 'filed'))
        await card(page).getByRole('button', { name: 'Edit script' }).click()

        const script = dialog(page).getByRole('textbox', { name: 'Script' })
        const findings = dialog(page).getByTestId('deploy-script-dialog-findings')

        await script.fill('sudo npm ci\nnpm run build')
        await dialog(page).getByRole('button', { name: 'Check script' }).click()
        await expect(findings.getByRole('status')).toHaveText("Coresmith's checks found 1 problem.")
        await expect(findings.getByTestId('deploy-script-finding')).toHaveText([
            /^\s*Problem on line 1:\s+sudo npm ci\s+Deploy scripts run as the app's own user and can't use sudo\./
        ])

        await script.fill('npm ci\nnpm run build')
        await expect(findings).toHaveCount(0)
        await dialog(page).getByRole('button', { name: 'Check script' }).click()
        await expect(findings.getByRole('status')).toHaveText("Coresmith's checks found nothing to change.")

        await script.fill('sudo npm ci\nnpm run build')
        await dialog(page).getByRole('button', { name: 'Save script' }).click()
        await expect(toast(page)).toContainText('Saved. The next deploy runs it.')
        await expect(card(page).getByTestId('deploy-script-findings').getByRole('status')).toHaveText(
            "Coresmith's checks found 1 problem."
        )

        await card(page).getByRole('button', { name: 'Use the default' }).click()
        await expect(toast(page)).toContainText("Back to Coresmith's default.")
        await expect(card(page).getByTestId('deploy-script-findings')).toHaveCount(0)
    })

    test('AI improves a draft, shows each change, and puts its script in the editor', async ({ page }, testInfo) => {
        await gotoApplication(page, 'bench-01', own(testInfo, 'filed'))
        await card(page).getByRole('button', { name: 'Edit script' }).click()

        const script = dialog(page).getByRole('textbox', { name: 'Script' })
        const asked = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' && new URL(response.url()).pathname.endsWith('/deploy-script/ai')
        )

        await script.fill('sudo npm install\nnpm run build')
        await dialog(page).getByRole('button', { name: 'Ask AI to improve it' }).click()
        await asked
        execFileSync('php', ['artisan', 'queue:work', '--queue=ai', '--once', '--stop-when-empty', '--env=e2e'], {
            stdio: 'ignore',
            timeout: 60_000
        })

        const answer = dialog(page).getByTestId('deploy-script-ai-answer')

        await expect(answer).toContainText('Installs exactly what the lock file lists and runs without sudo.')
        await expect(answer).toContainText('Line 1: Use npm ci, which installs what package-lock.json holds.')
        await expect(answer.getByTestId('deploy-script-ai-diff').getByRole('listitem')).toHaveText([
            /Removed:\s*sudo npm install$/,
            /Added:\s*npm ci$/,
            /npm run build$/
        ])

        await answer.getByRole('button', { name: 'Use this script' }).click()

        await expect(script).toHaveValue('npm ci\nnpm run build\n')
        await expect(dialog(page).getByTestId('deploy-script-ai')).toContainText(
            "The AI's script is in the editor. Check it, then save it."
        )
        await dialog(page).getByRole('button', { name: 'Cancel' }).click()
        await expect(card(page)).not.toContainText('Your own')
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the card and its editor are accessible in ${theme}`, async ({ page }, testInfo) => {
            await useTheme(page, theme)
            await gotoApplication(page, 'bench-01', own(testInfo, 'filed'))
            await expect(card(page)).toBeVisible()

            expect(await blockingViolations(page)).toEqual([])

            await card(page).getByRole('button', { name: 'Edit script' }).click()
            await expect(dialog(page)).toBeVisible()

            expect(await blockingViolations(page)).toEqual([])
        })
    }
})

test.describe('a deploy whose own script failed', () => {
    test('shows the Deploy script step that failed and offers Edit script, which opens the script', async ({
        page
    }) => {
        await gotoApplication(page, 'bench-01', 'scripted')
        await page.getByTestId('failed-banner').getByRole('link', { name: 'Read the log' }).click()

        await expect(page.getByRole('heading', { level: 1, name: 'Deploying scripted' })).toBeVisible()
        await expect(page.getByTestId('failure-reason')).toContainText(
            'Your deploy script failed, so nothing changed. It stopped with exit code 2.'
        )
        await expect(main(page).getByRole('link', { name: 'Edit setup' })).toHaveCount(0)

        await main(page).getByRole('link', { name: 'Edit script' }).click()

        await expect(page.getByRole('heading', { level: 1, name: 'scripted', exact: true })).toBeVisible()
        await expect(dialog(page).getByRole('heading', { name: 'Deploy script for scripted' })).toBeVisible()
        await expect(dialog(page).getByLabel('Script')).toHaveValue('bun install --frozen-lockfile\nbun run check\n')
        await expect(page).not.toHaveURL(/script=edit/)
    })
})
