import type { Page } from '@playwright/test'
import {
    backToMonoven,
    blockingViolations,
    expect,
    gotoApplication,
    gotoServer,
    main,
    own,
    REPOSITORY_READS,
    test,
    toast,
    useTheme
} from './support/fixtures'

const SHOP_PENDING = "Coresmith is adding this app's deploy key and a webhook for pushes to larkspur/shop on GitLab."

const SHOP_KEY_REFUSED =
    "GitLab refused this app's deploy key for larkspur/shop, so Coresmith couldn't read it. Copy the public key on the app page and add it to the repository's deploy keys."

async function openAddApp(page: Page) {
    await gotoServer(page, 'lark-01', 'larkspur')
    await main(page).getByRole('link', { name: 'Add an app' }).click()
    await expect(page.getByRole('heading', { level: 1, name: 'Add an app' })).toBeVisible()
}

function repositories(page: Page, account: string) {
    return page.getByRole('listbox', { name: `Repositories on ${account}` })
}

function branchSuggestions(page: Page) {
    return page
        .locator('#repository-branches option')
        .evaluateAll((options) => options.map((option) => (option as HTMLOptionElement).value))
}

async function openShopSetup(page: Page) {
    const asked: URL[] = []

    await page.route(REPOSITORY_READS, (route) => {
        asked.push(new URL(route.request().url()))

        return route.fulfill({ json: { state: 'failed', failure: SHOP_KEY_REFUSED, definitive: false } })
    })
    await gotoApplication(page, 'lark-01', 'shop', 'larkspur')
    await page.getByTestId('setup-card').getByRole('link', { name: 'Edit setup' }).click()
    await expect(page.getByTestId('stack-detection')).toContainText(SHOP_KEY_REFUSED)

    return asked
}

function isApplicationStore(url: string, method: string) {
    return method === 'POST' && /\/servers\/[^/]+\/applications$/.test(new URL(url).pathname)
}

test.describe('GitLab and Bitbucket in Add an app', () => {
    test.afterEach(async ({ page }) => {
        await backToMonoven(page)
    })

    test('the Source list offers GitLab, then Bitbucket, then a Git URL, with the GitLab repositories listed', async ({
        page
    }) => {
        await openAddApp(page)

        const source = page.getByLabel('Source', { exact: true })

        await expect(source.locator('option')).toHaveText(['GitLab · larkspur', 'Bitbucket · larkspur-bb', 'A Git URL'])
        await expect(source.locator('option:checked')).toHaveText('GitLab · larkspur')
        await expect(repositories(page, 'larkspur').getByRole('option')).toHaveCount(2)
        await expect(repositories(page, 'larkspur').getByRole('option', { name: /larkspur\/shop/ })).toContainText(
            'private'
        )
        await expect(repositories(page, 'larkspur').getByRole('option', { name: /larkspur\/docs/ })).not.toContainText(
            'private'
        )
    })

    test('picking a GitLab repository fills its default branch and suggests the others', async ({ page }) => {
        await openAddApp(page)

        const branch = page.getByLabel('Branch', { exact: true })

        await repositories(page, 'larkspur')
            .getByRole('option', { name: /larkspur\/docs/ })
            .click()
        await expect(branch).toHaveValue('trunk')

        await repositories(page, 'larkspur')
            .getByRole('option', { name: /larkspur\/shop/ })
            .click()
        await expect(branch).toHaveValue('main')
        await expect.poll(() => branchSuggestions(page)).toEqual(['main', 'develop'])
    })

    test('a Bitbucket repository brings its branches, though its id is not a number', async ({ page }) => {
        await openAddApp(page)
        await page.getByLabel('Source', { exact: true }).selectOption({ label: 'Bitbucket · larkspur-bb' })

        const ledger = repositories(page, 'larkspur-bb').getByRole('option', { name: /larkspur\/ledger/ })
        const branches = page.waitForResponse((response) =>
            /\/repositories\/[0-9a-f-]{36}\/branches$/.test(response.url())
        )

        await ledger.click()

        expect((await branches).status()).toBe(200)
        await expect(ledger).toHaveAttribute('aria-selected', 'true')
        await expect.poll(() => branchSuggestions(page)).toEqual(['main', 'release'])
    })

    test('an app picked from GitLab is added, and Coresmith starts adding its key and webhook', async ({
        page
    }, testInfo) => {
        const name = `${own(testInfo, 'lark')}-${Date.now().toString(36)}`

        await openAddApp(page)
        await page.getByLabel('Name', { exact: true }).fill(name)
        await repositories(page, 'larkspur')
            .getByRole('option', { name: /larkspur\/shop/ })
            .click()
        await expect(page.getByLabel('Branch', { exact: true })).toHaveValue('main')

        const posted = page.waitForRequest((request) => isApplicationStore(request.url(), request.method()))

        await page.getByRole('button', { name: 'Add the app' }).click()

        const sent = (await posted).postDataJSON()

        expect(sent.repository_id).toBe('51001')
        expect(sent.source_provider_id).toMatch(/^[0-9a-z]{26}$/i)
        expect(sent).not.toHaveProperty('repository_url')
        await expect(page.getByRole('heading', { level: 1, name, exact: true })).toBeVisible()
        await expect(toast(page)).toContainText('App added.')
        await expect(page.getByTestId('source-access')).toContainText(SHOP_PENDING)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`Add an app from GitLab has no serious or critical violations in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await openAddApp(page)
            await expect(repositories(page, 'larkspur').getByRole('option')).toHaveCount(2)

            expect(await blockingViolations(page)).toEqual([])
        })
    }
})

test.describe('a GitLab app page', () => {
    test.afterEach(async ({ page }) => {
        await backToMonoven(page)
    })

    test('a linked app says its key and webhook are on GitLab, and that pushes deploy', async ({ page }) => {
        await gotoApplication(page, 'lark-01', 'shop', 'larkspur')

        await expect(page.getByTestId('source-access')).toContainText(
            "Cloned with this app's read-only deploy key, which Coresmith added to larkspur/shop on GitLab with a webhook for pushes."
        )
        await expect(page.getByTestId('toggle-auto_deploy')).toContainText(
            /Deploys every push to main\. GitLab reached Coresmith .+ ago\./
        )
        await expect(page.getByTestId('source-access').getByRole('button', { name: 'Try again' })).toHaveCount(0)
    })

    test('an app still being linked says Coresmith is adding its key and webhook', async ({ page }) => {
        await gotoApplication(page, 'lark-01', 'docs', 'larkspur')

        await expect(page.getByTestId('source-access')).toContainText(
            "Coresmith is adding this app's deploy key and a webhook for pushes to larkspur/docs on GitLab."
        )
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`a refused link has no serious or critical violations in ${theme}`, async ({ page }, testInfo) => {
            await useTheme(page, theme)
            await gotoApplication(page, 'lark-01', own(testInfo, 'refused'), 'larkspur')
            await expect(page.getByTestId('source-access').getByRole('alert')).toBeVisible()

            expect(await blockingViolations(page)).toEqual([])
        })
    }

    test('a refused link says what GitLab said, and Try again starts it over', async ({ page }, testInfo) => {
        await gotoApplication(page, 'lark-01', own(testInfo, 'refused'), 'larkspur')

        const access = page.getByTestId('source-access')

        await expect(access.getByRole('alert')).toContainText(
            "GitLab didn't let Coresmith add the deploy key and webhook to larkspur/shop. It said: 403 Forbidden."
        )
        await expect(access.getByRole('button', { name: 'Copy public key' })).toBeVisible()

        await access.getByRole('button', { name: 'Try again' }).click()

        await expect(toast(page)).toContainText('Trying again.')
        await expect(access).toContainText(SHOP_PENDING)
        await expect(access.getByRole('alert')).toHaveCount(0)
        await expect(access.getByRole('button', { name: 'Try again' })).toHaveCount(0)
    })
})

test.describe('Edit setup on a GitLab app', () => {
    test.afterEach(async ({ page }) => {
        await backToMonoven(page)
    })

    test('asks to read the repository naming the app, and a refused key still lets the setup save', async ({
        page
    }) => {
        const asked = await openShopSetup(page)

        await expect(page.getByTestId('stack-detection')).toContainText(`${SHOP_KEY_REFUSED} You can still save.`)
        expect(asked.at(-1)?.searchParams.get('repository_id')).toBe('51001')
        expect(asked.at(-1)?.searchParams.get('application_id')).toMatch(/^[0-9a-hjkmnp-tv-z]{26}$/i)

        await page.getByRole('button', { name: 'Save setup' }).click()

        await expect(page.getByRole('heading', { level: 1, name: 'shop', exact: true })).toBeVisible()
        await expect(page).toHaveURL(/\/applications\/shop$/)
    })

    for (const theme of ['light', 'dark'] as const) {
        test(`a refused key on Edit setup has no serious or critical violations in ${theme}`, async ({ page }) => {
            await useTheme(page, theme)
            await openShopSetup(page)

            expect(await blockingViolations(page)).toEqual([])
        })
    }
})
