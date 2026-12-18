import type { Locator, Page } from '@playwright/test'
import {
    asMember,
    backToMonoven,
    blockingViolations,
    captureClipboard,
    clipboardText,
    dialog,
    expect,
    gotoSettings,
    guestPage,
    nav,
    own,
    pageData,
    PASSWORD,
    refuseClipboard,
    test,
    toast,
    useTheme,
    withProps
} from './support/fixtures'

function member(page: Page, email: string) {
    return page.getByTestId('member-row').filter({ hasText: email })
}

const ONLY_TEAM =
    "The servers, projects and apps they made stay with Monoven Ltd. This is their only team here, so their account is deleted too. If you invite them again, they'll create a new account."

async function removeMember(page: Page, email: string, name: string) {
    await member(page, email)
        .getByRole('button', { name: `Remove ${name}` })
        .click()
    await expect(dialog(page)).toContainText(`Remove ${name}?`)
    await expect(dialog(page)).toContainText('Their account and anything they deployed stay as they are.')
    await dialog(page).getByRole('button', { name: 'Remove from the team' }).click()

    await expect(toast(page)).toContainText('Member removed.')
    await expect(member(page, email)).toHaveCount(0)
}

async function removeMemberAndAccount(page: Page, email: string, name: string) {
    let release = () => {}
    const held = new Promise<void>((resolve) => (release = resolve))
    const removal = /\/teams\/[^/]+\/members\/[^/]+$/

    await page.route(removal, async (route) => {
        if (route.request().method() === 'DELETE') {
            await held
        }

        await route.continue()
    })
    await member(page, email)
        .getByRole('button', { name: `Remove ${name}` })
        .click()
    await expect(dialog(page)).toContainText(ONLY_TEAM)

    const confirm = dialog(page).getByRole('button', { name: 'Remove and delete account' })

    await confirm.click()
    await expect(confirm).toBeDisabled()
    release()

    await expect(toast(page)).toContainText('Member removed and account deleted.')
    await expect(member(page, email)).toHaveCount(0)
    await page.unroute(removal)
}

async function inviteForLink(page: Page, email: string): Promise<string> {
    await page.getByRole('button', { name: 'Invite someone' }).click()
    await dialog(page).getByLabel('Email address').fill(email)
    await dialog(page).getByRole('button', { name: 'Add to the team' }).click()
    await expect(toast(page)).toContainText(
        `Invitation created. Coresmith cannot send email yet, so copy the link below and send it to ${email} yourself.`
    )

    const row = page.getByTestId('invitation-row').filter({ hasText: email })

    await row.getByRole('button', { name: `Copy link for ${email}` }).click()
    await expect(row.getByRole('button', { name: `Copied for ${email}` })).toBeVisible()

    return clipboardText(page)
}

async function offerOwner(select: Locator) {
    await select.evaluate((element: HTMLSelectElement) => element.add(new Option('Owner', 'owner')))
}

test.describe('the team', () => {
    test('the team is renamed from its card, and the tab title names the installation', async ({ page }) => {
        await withProps(page, /\/settings\/team$/, (props) => {
            props.appName = 'Beelink'
        })
        await gotoSettings(page, 'Team')

        await expect(page).toHaveTitle('Team · Beelink')

        await page.getByTestId('team-card').getByRole('button', { name: 'Rename' }).click()

        const name = dialog(page).getByLabel('Team name')

        await expect(name).toHaveValue('Monoven Ltd')
        await name.fill('   ')
        await dialog(page).getByRole('button', { name: 'Save' }).click()
        await expect(dialog(page)).toContainText('Give the team a name.')

        await name.fill('Monoven Ltd')
        await dialog(page).getByRole('button', { name: 'Save' }).click()

        await expect(toast(page)).toContainText('Saved.')
        await expect(dialog(page)).toHaveCount(0)
    })

    test('everyone is listed with their role and whether they use two-factor', async ({ page }) => {
        await gotoSettings(page, 'Team')

        const card = page.getByTestId('team-card')

        await expect(card.getByRole('heading', { name: 'Monoven Ltd' })).toBeVisible()
        await expect(member(page, 'owner@coresmith.test')).toContainText('(you)')
        await expect(member(page, 'owner@coresmith.test')).toContainText('Owner')
        await expect(member(page, 'jonas@coresmith.test')).toContainText('2FA')
        await expect(member(page, 'member@coresmith.test')).toContainText('No 2FA')
        await expect(card).toContainText(
            'Developers create their own servers, projects and apps, including servers on your cloud accounts, and see only those and what you share with them.'
        )
        await expect(card).toContainText('Deployers can deploy and roll back.')
    })

    test('your own row cannot change your own role', async ({ page }) => {
        await gotoSettings(page, 'Team')

        await expect(member(page, 'owner@coresmith.test').getByRole('combobox')).toHaveCount(0)
        await expect(member(page, 'owner@coresmith.test').getByRole('button')).toHaveCount(0)
    })

    test('a role is changed and kept', async ({ page }) => {
        await gotoSettings(page, 'Team')

        const role = member(page, 'rowan@coresmith.test').getByRole('combobox', { name: 'Role for Rowan Hale' })

        await role.selectOption('admin')
        await expect(toast(page)).toContainText('Role updated.')

        await page.reload()
        await expect(member(page, 'rowan@coresmith.test').getByRole('combobox')).toHaveValue('admin')

        await member(page, 'rowan@coresmith.test').getByRole('combobox').selectOption('member')
        await expect(toast(page)).toContainText('Role updated.')
    })

    test('someone on another team here is invited, then removed, and keeps their account', async ({
        page
    }, testInfo) => {
        const email = `${own(testInfo, 'invitee')}@coresmith.test`
        const name = `Invitee ${own(testInfo, 'invitee').split('-')[1]}`

        await gotoSettings(page, 'Team')
        await expect(member(page, 'owner@coresmith.test')).toBeVisible()

        if ((await member(page, email).count()) > 0) {
            await removeMember(page, email, name)
        }

        await page.getByRole('button', { name: 'Invite someone' }).click()
        await dialog(page).getByLabel('Email address').fill(email)
        await dialog(page).getByRole('button', { name: 'Add to the team' }).click()

        await expect(toast(page)).toContainText('Member added.')
        await expect(member(page, email)).toBeVisible()

        await removeMember(page, email, name)
    })

    test('removing someone whose only team this is deletes their account, so a new invitation asks them to create one', async ({
        page,
        browser
    }, testInfo) => {
        const email = `${own(testInfo, 'leaver')}@coresmith.test`
        const name = `Leaver ${own(testInfo, 'leaver').split('-')[1]}`

        await captureClipboard(page)
        await gotoSettings(page, 'Team')
        await expect(member(page, 'owner@coresmith.test')).toBeVisible()

        if ((await member(page, email).count()) > 0) {
            await removeMemberAndAccount(page, email, name)
        }

        const guest = await guestPage(browser, testInfo)

        await guest.goto(await inviteForLink(page, email))
        await guest.getByLabel('Name').fill(name)
        await guest.getByLabel('Password', { exact: true }).fill(PASSWORD)
        await guest.getByLabel('Confirm password').fill(PASSWORD)
        await guest.getByRole('button', { name: 'Create account and join' }).click()
        await guest.waitForURL(/\/monoven\/dashboard$/)
        await guest.context().close()

        await page.reload()
        await removeMemberAndAccount(page, email, name)

        const returning = await guestPage(browser, testInfo)

        await returning.goto(await inviteForLink(page, email))
        await expect(returning.getByLabel('Email address')).toHaveValue(email)
        await expect(returning.getByRole('button', { name: 'Create account and join' })).toBeVisible()
        await expect(returning.getByText('You already have an account here')).toHaveCount(0)
        await returning.context().close()
    })

    test('an address without an account is sent an invitation', async ({ page }, testInfo) => {
        const email = `${own(testInfo, 'stranger')}@coresmith.test`

        await gotoSettings(page, 'Team')

        await page.getByRole('button', { name: 'Invite someone' }).click()
        await dialog(page).getByLabel('Email address').fill(email)
        await dialog(page).getByRole('button', { name: 'Add to the team' }).click()

        await expect(toast(page)).toContainText(
            `Invitation created. Coresmith cannot send email yet, so copy the link below and send it to ${email} yourself.`
        )
        await expect(dialog(page)).toHaveCount(0)
        await expect(member(page, email)).toHaveCount(0)
    })

    test('someone already on the team is refused in the dialog', async ({ page }) => {
        await gotoSettings(page, 'Team')

        await page.getByRole('button', { name: 'Invite someone' }).click()
        await dialog(page).getByLabel('Email address').fill('jonas@coresmith.test')
        await dialog(page).getByRole('button', { name: 'Add to the team' }).click()

        await expect(dialog(page).getByLabel('Email address')).toHaveAttribute('aria-invalid', 'true')
        await expect(dialog(page)).toContainText('That person is already on this team.')
        await expect(page.locator('iframe')).toHaveCount(0)
        await expect(member(page, 'jonas@coresmith.test')).toHaveCount(1)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the remove dialog says when the account goes too, with no serious or critical violations in ${theme}`, async ({
            page
        }) => {
            await useTheme(page, theme)
            await gotoSettings(page, 'Team')

            await member(page, 'rowan@coresmith.test').getByRole('button', { name: 'Remove Rowan Hale' }).click()
            await expect(dialog(page)).toContainText(ONLY_TEAM)
            await expect(dialog(page).getByRole('button', { name: 'Remove and delete account' })).toBeVisible()

            expect(await blockingViolations(page)).toEqual([])

            await dialog(page).getByRole('button', { name: 'Keep them' }).click()
            await expect(dialog(page)).toHaveCount(0)
            await expect(member(page, 'rowan@coresmith.test')).toHaveCount(1)
        })
    }

    test('the remove dialog says nothing more for someone who connected nothing and sent no invitations', async ({
        page
    }) => {
        await gotoSettings(page, 'Team')

        await member(page, 'rowan@coresmith.test').getByRole('button', { name: 'Remove Rowan Hale' }).click()
        await expect(dialog(page)).toContainText(ONLY_TEAM)
        await expect(dialog(page)).not.toContainText('which they connected')
        await expect(dialog(page)).not.toContainText('they sent')
        await dialog(page).getByRole('button', { name: 'Keep them' }).click()
        await expect(dialog(page)).toHaveCount(0)
    })

    test('the remove dialog keeps the name until it has closed', async ({ page }) => {
        await gotoSettings(page, 'Team')

        const titles = await page.evaluateHandle(() => {
            const seen = new Set<string>()
            const record = () =>
                document
                    .querySelectorAll('[data-slot="dialog-title"]')
                    .forEach((title) => seen.add(title.textContent ?? ''))

            new MutationObserver(record).observe(document.body, { childList: true, subtree: true, characterData: true })

            return seen
        })

        await member(page, 'rowan@coresmith.test').getByRole('button', { name: 'Remove Rowan Hale' }).click()
        await expect(dialog(page)).toContainText('Remove Rowan Hale?')
        await dialog(page).getByRole('button', { name: 'Keep them' }).click()
        await expect(dialog(page)).toHaveCount(0)

        expect(await titles.evaluate((seen) => [...seen])).toEqual(['Remove Rowan Hale?'])
        await expect(member(page, 'rowan@coresmith.test')).toHaveCount(1)
    })
})

test.describe('removing someone from another team', () => {
    test.afterEach(async ({ page }) => {
        await backToMonoven(page)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`the remove dialog says what goes with someone who connected GitLab and sent an invitation, with no serious or critical violations in ${theme}`, async ({
            page
        }) => {
            await useTheme(page, theme)
            await page.goto('/tidewater/settings/team')

            await member(page, 'ivo@coresmith.test').getByRole('button', { name: 'Remove Ivo Brandt' }).click()
            await expect(dialog(page)).toContainText(
                'GitLab, which they connected, is disconnected too. Apps keep deploying with their own deploy keys. The invitation they sent is cancelled.'
            )

            expect(await blockingViolations(page)).toEqual([])

            await dialog(page).getByRole('button', { name: 'Keep them' }).click()
            await expect(dialog(page)).toHaveCount(0)
            await expect(member(page, 'ivo@coresmith.test')).toHaveCount(1)
        })
    }
})

test.describe('resetting a password while Coresmith cannot send email', () => {
    test('an owner copies a link, and it lets the person choose a new password and sign in', async ({
        page,
        browser
    }, testInfo) => {
        const email = `${own(testInfo, 'narrow')}@coresmith.test`
        const name = `Narrow ${own(testInfo, 'narrow').split('-')[1]}`

        await captureClipboard(page)
        await gotoSettings(page, 'Team')
        await member(page, email)
            .getByRole('button', { name: `Reset ${name}'s password` })
            .click()

        await expect(dialog(page).getByRole('heading', { name: `Reset ${name}'s password?` })).toBeVisible()
        await expect(dialog(page)).toContainText(
            "Coresmith can't send email yet, so you get a link to pass on. They choose a new password with it, and their old one works until they do."
        )
        await dialog(page).getByRole('button', { name: 'Create the link' }).click()

        await expect(dialog(page).getByRole('heading', { name: `Reset link for ${name}` })).toBeVisible()
        await expect(dialog(page)).toContainText(
            'Send it to them privately, because whoever opens it can choose the password. It works once, for 60 minutes.'
        )
        await dialog(page).getByRole('button', { name: 'Copy link' }).click()
        await expect(dialog(page).getByRole('button', { name: 'Copied' })).toBeVisible()

        const link = await clipboardText(page)

        expect(link).toMatch(/^http:\/\/127\.0\.0\.1:\d+\/reset-password\/[a-f0-9]{64}\?email=/)
        await expect(page.getByTestId('password-link')).toHaveText(link)

        const guest = await guestPage(browser, testInfo)

        await guest.goto(link)
        await guest.getByLabel('New password').fill('chosen-with-the-link')
        await guest.getByLabel('Confirm password').fill('chosen-with-the-link')
        await guest.getByRole('button', { name: 'Save the new password' }).click()
        await guest.waitForURL(/\/login$/)
        await guest.getByLabel('Email address').fill(email)
        await guest.getByLabel('Password', { exact: true }).fill('chosen-with-the-link')
        await guest.getByRole('button', { name: 'Sign in' }).click()
        await guest.waitForURL(/\/dashboard$/)
        await guest.context().close()

        await dialog(page).getByRole('button', { name: 'Done' }).click()
        await expect(dialog(page)).toHaveCount(0)
        await member(page, email)
            .getByRole('button', { name: `Reset ${name}'s password` })
            .click()
        await expect(dialog(page).getByRole('button', { name: 'Create the link' })).toBeVisible()
        await expect(page.getByTestId('password-link')).toHaveCount(0)
    })

    test('a link that cannot be copied stays on screen to select', async ({ page }) => {
        await refuseClipboard(page)
        await gotoSettings(page, 'Team')
        await member(page, 'rowan@coresmith.test').getByRole('button', { name: "Reset Rowan Hale's password" }).click()
        await dialog(page).getByRole('button', { name: 'Create the link' }).click()
        await dialog(page).getByRole('button', { name: 'Copy link' }).click()

        await expect(dialog(page).getByRole('status')).toHaveText(
            'The link could not be copied here. Select it and copy it yourself.'
        )
        await expect(page.getByTestId('password-link')).toBeVisible()
    })

    test('someone who is also in a team the owner does not own gets their link from the server', async ({ page }) => {
        const command =
            'cd /opt/coresmith/app && sudo -u coresmith php artisan coresmith:password-link rowan@coresmith.test'

        await withProps(page, /\/settings\/team$/, (props) => {
            const people = props.members as { email: string; password_command: string | null }[]
            people.find((person) => person.email === 'rowan@coresmith.test')!.password_command = command
        })
        await gotoSettings(page, 'Team')
        await member(page, 'rowan@coresmith.test').getByRole('button', { name: "Reset Rowan Hale's password" }).click()

        await expect(dialog(page)).toContainText(
            "They're also in a team you don't own, so their link comes from Coresmith's server."
        )
        await expect(page.getByTestId('password-command')).toHaveText(command)
        await expect(dialog(page).getByRole('button', { name: 'Create the link' })).toHaveCount(0)
        await dialog(page).getByRole('button', { name: 'Done' }).click()
        await expect(dialog(page)).toHaveCount(0)
    })

    test('names and addresses stay readable beside the controls', async ({ page }) => {
        await gotoSettings(page, 'Team')

        for (const row of await page.getByTestId('member-row').all()) {
            const cut = await row
                .getByTestId('member-email')
                .evaluate((element) => element.scrollWidth > element.clientWidth)

            expect(cut, (await row.textContent()) ?? '').toBe(false)
        }
    })
})

test.describe('database backups to s3', () => {
    test.afterEach(async ({ page }) => {
        await page.goto('/monoven/dashboard')
    })

    test('a team sends its databases to s3 every hour', async ({ page }, testInfo) => {
        await page.goto(`/${own(testInfo, 'lab')}/settings/team`)

        const card = page.getByTestId('offsite-backups-card')

        await card.getByRole('button', { name: 'Set up' }).click()
        await dialog(page).getByLabel('Region').fill('eu-central-1')
        await dialog(page).getByLabel('Bucket').fill('lab-backups')
        await dialog(page).getByLabel('Access key ID').fill('AKIAEXAMPLE0000000000')
        await dialog(page).getByLabel('Secret access key').fill('an-e2e-secret-access-key')
        await expect(dialog(page).getByLabel('How often')).toHaveValue('daily')
        await dialog(page).getByLabel('How often').selectOption('hourly')
        await expect(dialog(page).getByLabel('Keep each backup for')).toHaveValue('30')
        await expect(dialog(page)).toContainText(
            'Coresmith deletes older ones after a new backup, so its key needs s3:DeleteObject. The newest three always stay.'
        )
        await dialog(page).getByRole('button', { name: 'Save' }).click()

        await expect(toast(page)).toContainText('Saved. Databases go to S3 every hour.')
        await expect(card).toContainText(
            'Every hour, each MySQL, PostgreSQL and SQLite database goes from its server straight to your bucket.'
        )
        await expect(card).toContainText('s3://lab-backups/')
        await expect(card.getByTestId('offsite-kept')).toHaveText(
            'Backups stay in the bucket for 30 days. The newest three always stay.'
        )
        await expect(card).toContainText('not run yet')

        const data = await pageData(page)

        expect(data).toContain('lab-backups')
        expect(data).not.toContain('an-e2e-secret-access-key')

        await card.getByRole('button', { name: 'Change' }).click()
        await dialog(page).getByLabel('Keep each backup for').selectOption({ label: 'Forever' })
        await expect(dialog(page)).toContainText('Coresmith deletes nothing from the bucket.')
        await dialog(page).getByRole('button', { name: 'Save' }).click()
        await expect(card.getByTestId('offsite-kept')).toHaveText('Every backup stays in the bucket.')

        await card.getByRole('button', { name: 'Remove' }).click()
        await dialog(page).getByRole('button', { name: 'Remove destination' }).click()

        await expect(card.getByRole('button', { name: 'Set up' })).toBeVisible()
    })
})

test.describe('an admin on a team they do not own', () => {
    const owner = { name: 'Elin Larsen', email: 'elin@coresmith.test' }
    const deployer = { name: 'Tomas Novak', email: 'tomas@coresmith.test' }

    test.beforeEach(async ({ page }) => {
        await page.goto('/acme/settings/team')
        await expect(member(page, owner.email)).toBeVisible()
    })

    test.afterEach(async ({ page }) => {
        await backToMonoven(page)
    })

    test('an owner is listed as text, with no role select and no remove button', async ({ page }) => {
        const row = member(page, owner.email)

        await expect(row).toContainText('Owner')
        await expect(row.getByRole('combobox')).toHaveCount(0)
        await expect(row.getByRole('button')).toHaveCount(0)
    })

    test('a deployer keeps a role select and a remove button', async ({ page }) => {
        const row = member(page, deployer.email)

        await expect(row.getByRole('combobox', { name: `Role for ${deployer.name}` })).toHaveValue('member')
        await expect(row.getByRole('button', { name: `Remove ${deployer.name}` })).toBeVisible()
    })

    test('a page that still offers Owner cannot make someone an owner', async ({ page }) => {
        const role = member(page, deployer.email).getByRole('combobox', { name: `Role for ${deployer.name}` })

        await expect(role).toHaveValue('member')
        await offerOwner(role)
        await role.selectOption('owner')

        await expect(toast(page)).toContainText('Only an owner can grant the owner role.')
        await expect(toast(page)).toContainText('Ask an owner of this team to do it.')
        await expect(role).toHaveValue('member')
    })

    test('a page that still offers Owner cannot invite someone as an owner', async ({ page }) => {
        await page.getByRole('button', { name: 'Invite someone' }).click()
        await dialog(page).getByLabel('Email address').fill('rowan@coresmith.test')
        await offerOwner(dialog(page).getByLabel('Role', { exact: true }))
        await dialog(page).getByLabel('Role', { exact: true }).selectOption('owner')
        await dialog(page).getByRole('button', { name: 'Add to the team' }).click()

        await expect(dialog(page)).toContainText(
            'Only an owner can grant the owner role. Ask an owner of this team to do it.'
        )
        await expect(member(page, 'rowan@coresmith.test')).toHaveCount(0)
    })
})

asMember.describe('the team as a member', () => {
    asMember('a member sees the roster but no controls', async ({ page }) => {
        await gotoSettings(page, 'Team')

        await expect(member(page, 'owner@coresmith.test')).toBeVisible()
        await expect(page.getByRole('button', { name: 'Invite someone' })).toHaveCount(0)
        await expect(page.getByTestId('team-card').getByRole('combobox')).toHaveCount(0)
        await expect(page.getByTestId('team-card').getByRole('button', { name: /^Remove / })).toHaveCount(0)
        await expect(page.getByTestId('team-card').getByRole('button', { name: /^Reset / })).toHaveCount(0)
        await expect(page.getByTestId('audit-log-card')).toHaveCount(0)
        await expect(nav(page).getByRole('link', { name: 'Audit log' })).toHaveCount(0)
    })
})
