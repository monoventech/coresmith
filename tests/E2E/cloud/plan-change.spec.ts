import { dialog, expect, own, test, toast } from '../support/fixtures'

test.describe('changing the plan on coresmith cloud', () => {
    test.afterEach(async ({ page }) => {
        await page.goto('/monoven/dashboard')
    })

    test('a trial goes to stripe to pay', async ({ page }, testInfo) => {
        await page.goto(`/${own(testInfo, 'pay')}/settings/billing`)
        await page.getByRole('button', { name: 'Choose a plan' }).click()

        await expect(dialog(page).getByRole('heading', { name: 'Choose a plan' })).toBeVisible()
        await expect(dialog(page).getByRole('button', { name: 'Continue to Stripe' })).toBeDisabled()

        await dialog(page).getByRole('radio', { name: 'Pro', exact: true }).click()
        await dialog(page).getByRole('button', { name: 'Continue to Stripe' }).click()

        await expect(page.getByRole('heading', { name: 'Stripe Checkout (test double)' })).toBeVisible()
    })

    test('a plan changes at once', async ({ page }, testInfo) => {
        await page.goto(`/${own(testInfo, 'swap')}/settings/billing`)
        await page.getByRole('button', { name: 'Change plan' }).click()

        await expect(dialog(page).getByRole('radio', { name: 'Pro', exact: true })).toBeChecked()
        await expect(dialog(page).getByRole('button', { name: 'Save' })).toBeDisabled()

        await dialog(page).getByRole('radio', { name: 'Business', exact: true }).click()
        await dialog(page).getByRole('button', { name: 'Save' }).click()

        await expect(toast(page)).toContainText('Saved.')
        await expect(dialog(page)).toBeHidden()
        await expect(page.getByTestId('plan-card').getByRole('heading')).toHaveText('Business')
    })

    test('a monthly plan moves to yearly billing', async ({ page }, testInfo) => {
        await page.goto(`/${own(testInfo, 'yearly')}/settings/billing`)
        await page.getByRole('button', { name: 'Change plan' }).click()

        const period = dialog(page).getByRole('group', { name: 'Billing period' })
        const yearly = period.getByRole('radio', { name: /^Yearly/ })

        await expect(period.getByRole('radio', { name: 'Monthly' })).toBeChecked()
        await expect(yearly).toHaveAccessibleName('Yearly · 2 months free')
        await expect(dialog(page)).toHaveAccessibleDescription('Billed monthly, per team, plus tax where it applies.')
        await expect(dialog(page).getByRole('button', { name: 'Save' })).toBeDisabled()

        await yearly.click()

        await expect(yearly).toBeChecked()
        await expect(dialog(page)).toHaveAccessibleDescription('Billed yearly, per team, plus tax where it applies.')
        await expect(dialog(page).getByRole('radio', { name: 'Pro', exact: true })).toHaveAccessibleDescription(
            /^\$190 per year/
        )
        await expect(dialog(page).getByTestId('period-note')).toHaveText(
            "Yearly billing starts today. Stripe charges for the year now, less the unused days you've already paid for."
        )

        await dialog(page).getByRole('button', { name: 'Save' }).click()

        await expect(toast(page)).toContainText("Saved. You're on Pro, billed yearly.")
        await expect(dialog(page)).toBeHidden()
        await expect(page.getByTestId('plan-card')).toContainText('$190 per year · renews')
        await expect(page.getByTestId('plan-card')).toContainText('/ year · 0 servers')

        await page.getByRole('button', { name: 'Change plan' }).click()

        await expect(yearly).toBeChecked()
        await expect(dialog(page).getByRole('radio', { name: 'Pro', exact: true })).toBeChecked()
        await expect(dialog(page).getByRole('button', { name: 'Save' })).toBeDisabled()

        await dialog(page).getByRole('radio', { name: 'Business', exact: true }).click()

        await expect(dialog(page).getByTestId('period-note')).toHaveText(
            'Stripe charges the difference for the rest of your year now.'
        )
    })

    test('choosing the billing period that is already chosen keeps it chosen', async ({ page }) => {
        await page.goto('/fleet/settings/billing')
        await page.getByRole('button', { name: 'Change plan' }).click()

        const monthly = dialog(page)
            .getByRole('group', { name: 'Billing period' })
            .getByRole('radio', { name: 'Monthly' })

        await monthly.click()
        await expect(monthly).toBeChecked()
        await monthly.press('Space')
        await expect(monthly).toBeChecked()
        await expect(dialog(page)).toHaveAccessibleDescription('Billed monthly, per team, plus tax where it applies.')
    })

    test('the billing period is chosen with the arrow keys', async ({ page }) => {
        await page.goto('/fleet/settings/billing')
        await page.getByRole('button', { name: 'Change plan' }).click()

        const period = dialog(page).getByRole('group', { name: 'Billing period' })

        await period.getByRole('radio', { name: 'Monthly' }).focus()
        await page.keyboard.press('ArrowRight')
        await expect(period.getByRole('radio', { name: /^Yearly/ })).toBeFocused()
        await page.keyboard.press('Space')

        await expect(period.getByRole('radio', { name: /^Yearly/ })).toBeChecked()
        await expect(dialog(page).locator('#plan-business-summary')).toHaveText(
            '$390 per year · everything in Pro · single sign-on · hourly backups to S3 · databases back to any minute · a replica that can take over'
        )
    })

    test('a downgrade lists what has to go first', async ({ page }) => {
        await page.goto('/fleet/settings/billing')
        await page.getByRole('button', { name: 'Change plan' }).click()
        await dialog(page).getByRole('radio', { name: 'Starter', exact: true }).click()

        const consequences = dialog(page).getByTestId('plan-consequences')

        await expect(consequences).toContainText('Starter includes 3 servers and this team has 5. Detach 2 first.')

        for (const name of ['fleet-01', 'fleet-02', 'fleet-03', 'fleet-04', 'fleet-05']) {
            await expect(consequences.getByRole('link', { name, exact: true })).toBeVisible()
        }

        await expect(consequences).toContainText('Remove the other 2 members first.')
        await expect(dialog(page).getByRole('button', { name: 'Save' })).toBeDisabled()

        await dialog(page).getByRole('radio', { name: 'Business', exact: true }).click()

        await expect(dialog(page).getByTestId('plan-blocker')).toHaveCount(0)
        await expect(dialog(page).getByRole('button', { name: 'Save' })).toBeEnabled()
    })

    test('on a narrow screen a plan line breaks between items, never inside one', async ({ page }) => {
        await page.setViewportSize({ width: 360, height: 780 })
        await page.goto('/fleet/settings/billing')
        await page.getByRole('button', { name: 'Change plan' }).click()

        await expect(dialog(page).locator('#plan-business-summary')).toHaveText(
            '$39 per month · everything in Pro · single sign-on · hourly backups to S3 · databases back to any minute · a replica that can take over'
        )

        const items = dialog(page).getByTestId('plan-summary-item')
        const split = await items.evaluateAll((elements) =>
            elements
                .filter((element) => {
                    const probe = element.cloneNode(true) as HTMLElement
                    probe.style.cssText = 'position: absolute; visibility: hidden; white-space: nowrap'
                    element.parentElement?.append(probe)
                    const fits = probe.getBoundingClientRect().width <= (element.parentElement?.clientWidth ?? 0)
                    probe.remove()

                    return (
                        fits &&
                        element.getBoundingClientRect().height >= 2 * parseFloat(getComputedStyle(element).fontSize)
                    )
                })
                .map((element) => element.textContent)
        )

        expect(split).toEqual([])

        for (const text of await items.allTextContents()) {
            expect(text.startsWith('·')).toBe(false)
        }
    })

    test('moving to self-host ends the plan at the period end', async ({ page }, testInfo) => {
        await page.goto(`/${own(testInfo, 'end')}/settings/billing`)
        await page.getByRole('button', { name: 'Move to self-host' }).click()

        await expect(dialog(page).getByRole('radio', { name: 'Self-hosted' })).toBeChecked()
        await expect(dialog(page).getByTestId('plan-consequences')).toContainText('Coresmith Cloud stops on')
        await expect(dialog(page).getByTestId('plan-consequences')).toContainText('Your servers and apps keep running.')
        await expect(dialog(page).getByRole('link', { name: 'Read how to self-host' })).toHaveAttribute(
            'href',
            'https://github.com/monoventech/coresmith#self-hosting'
        )

        await dialog(page).getByRole('button', { name: 'End Cloud plan' }).click()

        await expect(toast(page)).toContainText('Saved.')
        await expect(page.getByTestId('plan-card')).toContainText('Ending')
    })

    test('moving to self-host from a trial cancels nothing and offers to bring the team along', async ({ page }) => {
        await page.goto('/trial/settings/billing')
        await page.getByRole('button', { name: 'Move to self-host' }).click()

        const consequences = dialog(page).getByTestId('plan-consequences')

        await expect(consequences).toContainText('There is nothing to cancel.')
        await expect(consequences).toContainText(
            "To bring this team's servers and apps along, create a move code in Settings, General on your self-hosted Coresmith and paste it here."
        )
        await expect(dialog(page).getByLabel('Move code')).toBeVisible()
        await expect(dialog(page).getByRole('button', { name: 'Download move file' })).toHaveCount(0)
    })

    test('an ending plan can be kept', async ({ page }, testInfo) => {
        await page.goto(`/${own(testInfo, 'keep')}/settings/billing`)
        await expect(page.getByTestId('plan-card')).toContainText('Ending')

        await page.getByRole('button', { name: 'Keep my plan' }).click()

        await expect(toast(page)).toContainText('Saved.')
        await expect(page.getByTestId('plan-card')).toContainText('Active')
        await expect(page.getByTestId('plan-card')).not.toContainText('Ending')
    })

    test('the card is changed at stripe', async ({ page }) => {
        await page.goto('/monoven/settings/billing')
        await page.getByTestId('payment-card').getByRole('button', { name: 'Update' }).click()

        await expect(page.getByRole('heading', { name: 'Stripe billing portal (test double)' })).toBeVisible()
    })

    test('a failed payment with no card on file can still reach stripe', async ({ page }) => {
        await page.goto('/no-card/dashboard')
        await page.getByTestId('billing-banner').getByRole('link', { name: 'Update payment method' }).click()
        await page.waitForURL(/\/no-card\/settings\/billing$/)

        const card = page.getByTestId('payment-card')

        await expect(card).toContainText('No card shown here yet. Add or update it at Stripe.')

        await card.getByRole('button', { name: 'Update' }).click()

        await expect(page.getByRole('heading', { name: 'Stripe billing portal (test double)' })).toBeVisible()
    })

    test('coming back from checkout', async ({ page }) => {
        await page.goto('/monoven/settings/billing?checkout=cancelled')

        await expect(page.getByTestId('checkout-status')).toHaveText('Checkout was cancelled, so nothing was charged.')

        await page.goto('/monoven/settings/billing?checkout=success')

        await expect(page.getByTestId('checkout-status')).toHaveText("You're on Pro.")
    })

    test('a checkout waits for stripe, then says what to do', async ({ page }) => {
        await page.clock.install()
        await page.goto('/trial/settings/billing?checkout=success')

        await expect(page.getByTestId('checkout-status')).toHaveText(
            'Checkout finished. The plan appears here as soon as Stripe confirms it.'
        )

        await page.clock.runFor(61_000)

        await expect(page.getByTestId('checkout-status')).toHaveText(
            'Stripe has not confirmed the plan yet. Refresh in a minute.'
        )
    })

    test('a plan that arrives before its card keeps checking for the card', async ({ page }) => {
        await page.clock.install()
        await page.goto('/card-due/settings/billing?checkout=success')

        await expect(page.getByTestId('checkout-status')).toHaveText("You're on Pro.")
        await expect(page.getByTestId('payment-card')).toContainText(
            'No card shown here yet. Add or update it at Stripe.'
        )

        await page.clock.runFor(61_000)

        await expect(page.getByTestId('checkout-status')).toHaveText(
            "You're on Pro. Refresh in a minute to see the card."
        )
    })
})
