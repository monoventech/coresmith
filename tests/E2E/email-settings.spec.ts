import type { Page } from '@playwright/test'
import {
    asMember,
    blockingViolations,
    dialog,
    expect,
    gotoSettings,
    guestPage,
    noSidewaysScroll,
    test,
    toast,
    useTheme,
    withInertia
} from './support/fixtures'
import type { MailFake } from './support/mail-fake'
import { startMailFake } from './support/mail-fake'

test.use({ reducedMotion: 'reduce' })

async function fill(page: Page, port: number) {
    const form = dialog(page)

    await form.getByLabel('Mail server').fill('127.0.0.1')
    await form.getByLabel('Port').fill(String(port))
    await form.getByLabel('Username').fill('coresmith')
    await form.getByLabel('Password', { exact: true }).fill('a-mail-password')
    await form.getByLabel('Send from').fill('coresmith@example.com')
}

test.describe('email settings', () => {
    let servers: MailFake[] = []

    async function mailServer(refuses: 'AUTH' | 'MAIL' | null = null): Promise<MailFake> {
        const server = await startMailFake(refuses)
        servers.push(server)

        return server
    }

    test.afterEach(async ({ page }) => {
        await gotoSettings(page, 'General')
        const turnOff = page.getByTestId('email-card').getByRole('button', { name: 'Turn off' })

        if (await turnOff.isVisible()) {
            await turnOff.click()
            await dialog(page).getByRole('button', { name: 'Turn off' }).click()
            await expect(page.getByTestId('email-card')).toContainText('Not set up')
        }

        await Promise.all(servers.map((server) => server.close().catch(() => undefined)))
        servers = []
    })

    test('an owner sets up email from the notifications page, and a test arrives before anything is saved', async ({
        page,
        browser
    }, testInfo) => {
        const server = await mailServer()

        await gotoSettings(page, 'Notifications')
        const missing = page.getByTestId('notifications-email-missing')
        await expect(missing).toContainText("Coresmith can't send email yet, so none of these arrive.")
        await missing.getByRole('link', { name: 'Set up email' }).click()
        await page.waitForURL(/\/settings#email$/)

        const card = page.getByTestId('email-card')
        await expect(card).toContainText('Not set up')
        await expect(card).toContainText('Alerts go nowhere, and you pass on invitations and password resets yourself.')
        await card.getByRole('button', { name: 'Set up email' }).click()
        await expect(dialog(page).getByRole('heading', { name: 'Set up email' })).toBeVisible()
        await expect(dialog(page).getByLabel('Port')).toHaveValue('587')
        await fill(page, server.port)
        await dialog(page).getByRole('button', { name: 'Save and send a test' }).click()

        await expect(toast(page)).toContainText('Saved. A test email is on its way to owner@coresmith.test.')
        await expect(dialog(page)).toHaveCount(0)
        await expect(card.getByTestId('email-server')).toContainText(`server, 127.0.0.1:${server.port}`)
        await expect(card.getByTestId('email-server')).toContainText('from, coresmith@example.com')
        expect(server.mails).toHaveLength(1)
        expect(server.mails[0]).toContain('Subject: Coresmith can send email')

        await gotoSettings(page, 'Notifications')
        await expect(page.getByTestId('notifications-email-missing')).toHaveCount(0)
        await expect(page.getByTestId('notifications-card')).toContainText('Sent to owner@coresmith.test.')

        await gotoSettings(page, 'Team')
        await expect(page.getByTestId('member-row').first()).toBeVisible()
        await expect(page.getByRole('button', { name: /^Reset .+ password$/ })).toHaveCount(0)

        const guest = await guestPage(browser, testInfo)

        await guest.goto('/forgot-password')
        await expect(guest.getByText('Enter the email you sign in with')).toBeVisible()
        await expect(guest.getByRole('button', { name: 'Send the reset link' })).toBeVisible()
        await expect(guest.getByTestId('cannot-email')).toHaveCount(0)
        await guest.context().close()
    })

    test('a mistake shows under its field, and what was typed stays', async ({ page }) => {
        const closed = await mailServer()
        await closed.close()
        const strict = await mailServer('AUTH')

        await gotoSettings(page, 'General')
        await page.getByTestId('email-card').getByRole('button', { name: 'Set up email' }).click()
        await fill(page, closed.port)
        await dialog(page).getByRole('button', { name: 'Save and send a test' }).click()

        await expect(dialog(page).getByRole('alert')).toContainText(
            `127.0.0.1 isn't taking connections on port ${closed.port}. Most providers use 587 or 465.`
        )
        await expect(dialog(page).getByLabel('Port')).toBeFocused()
        await expect(dialog(page).getByLabel('Port')).toHaveAccessibleDescription(/isn't taking connections/)
        await expect(dialog(page).getByLabel('Send from')).toHaveValue('coresmith@example.com')

        await dialog(page).getByLabel('Port').fill(String(strict.port))
        await dialog(page).getByRole('button', { name: 'Save and send a test' }).click()

        await expect(dialog(page).getByRole('alert')).toContainText('127.0.0.1 refused this username and password.')
        await expect(dialog(page).getByLabel('Password', { exact: true })).toBeFocused()
        expect(strict.mails).toHaveLength(0)

        await dialog(page).getByRole('button', { name: 'Cancel' }).click()
        await expect(page.getByTestId('email-card')).toContainText('Not set up')
    })

    test('a save refused for trying too often keeps the form and what was typed', async ({ page }) => {
        const refusal = 'Too many attempts. Try again in 9 seconds.'

        await gotoSettings(page, 'General')
        await page.getByTestId('email-card').getByRole('button', { name: 'Set up email' }).click()
        await fill(page, 587)
        await withInertia(page, /\/settings\/email$/, (body) => {
            body.props.errors = { refused: refusal }
            body.flash = { error: refusal }
        })
        await dialog(page).getByRole('button', { name: 'Save and send a test' }).click()

        await expect(toast(page)).toContainText('Too many attempts.')
        await expect(dialog(page).getByLabel('Mail server')).toHaveValue('127.0.0.1')
        await expect(dialog(page).getByLabel('Password', { exact: true })).toHaveValue('a-mail-password')
        await page.unrouteAll({ behavior: 'ignoreErrors' })
    })

    test('an email that stops going through shows on the card, and turning email off says what stops', async ({
        page
    }) => {
        const server = await mailServer()

        await gotoSettings(page, 'General')
        const card = page.getByTestId('email-card')
        await card.getByRole('button', { name: 'Set up email' }).click()
        await fill(page, server.port)
        await dialog(page).getByRole('button', { name: 'Save and send a test' }).click()
        await expect(card).toContainText('go out through this mail server')

        await card.getByRole('button', { name: 'Send a test' }).click()
        await expect.poll(() => server.mails.length).toBe(2)
        await expect(toast(page)).toContainText('A test email is on its way to owner@coresmith.test.')

        await server.close()
        await card.getByRole('button', { name: 'Send a test' }).click()
        await expect(card.getByTestId('email-failure')).toContainText(
            `The last email didn't go through. 127.0.0.1 isn't taking connections on port ${server.port}.`
        )

        await card.getByRole('button', { name: 'Change' }).click()
        await expect(dialog(page).getByLabel('Username')).toHaveValue('coresmith')
        await expect(dialog(page).getByLabel('Password', { exact: true })).toHaveAttribute(
            'placeholder',
            'Saved, never shown'
        )
        await dialog(page).getByRole('button', { name: 'Cancel' }).click()

        await card.getByRole('button', { name: 'Turn off' }).click()
        await expect(dialog(page)).toContainText(
            'Alerts stop, and you pass on invitations and password resets yourself.'
        )
        await dialog(page).getByRole('button', { name: 'Turn off' }).click()
        await expect(toast(page)).toContainText('Coresmith no longer sends email.')
        await expect(card).toContainText('Not set up')
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the card, its form and the notice have no accessibility violations in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await gotoSettings(page, 'Notifications')
            expect(await blockingViolations(page)).toEqual([])

            await gotoSettings(page, 'General')
            expect(await blockingViolations(page)).toEqual([])
            await noSidewaysScroll(page)

            await page.getByTestId('email-card').getByRole('button', { name: 'Set up email' }).click()
            await dialog(page).getByLabel('Mail server').fill('smtp.nobody.invalid')
            await dialog(page).getByLabel('Send from').fill('coresmith@example.com')
            await dialog(page).getByRole('button', { name: 'Save and send a test' }).click()
            await expect(dialog(page).getByRole('alert')).toContainText("Coresmith can't find smtp.nobody.invalid.")
            expect(await blockingViolations(page)).toEqual([])
            await dialog(page).getByRole('button', { name: 'Cancel' }).click()
        })
    }
})

asMember.describe('email settings, for someone who does not manage Coresmith', () => {
    asMember('say email is off and who can set it up, with nothing to press', async ({ page }) => {
        await gotoSettings(page, 'General')
        const card = page.getByTestId('email-card')

        await expect(card).toContainText("Coresmith can't send email yet.")
        await expect(card).toContainText('An owner can set it up.')
        await expect(card.getByRole('button')).toHaveCount(0)

        await gotoSettings(page, 'Notifications')
        await expect(page.getByTestId('notifications-email-missing')).toContainText('An owner can set it up.')
        await expect(page.getByTestId('notifications-email-missing').getByRole('link')).toHaveCount(0)
    })
})
