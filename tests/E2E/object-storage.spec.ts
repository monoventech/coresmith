// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { Page } from '@playwright/test'
import { blockingViolations, dialog, expect, gotoApplication, own, test, toast, useTheme } from './support/fixtures'

function storageCard(page: Page) {
    return page.getByTestId('object-storage-card')
}

test.describe('object storage on an Encore service', () => {
    test.skip(
        ({ isMobile }) => isMobile,
        'The phone app page keeps only Deploy, the toggles and the current release, as the mobile prototype draws it'
    )

    test('a service connects a bucket, sees where each declared bucket lives, and disconnects it', async ({
        page
    }, testInfo) => {
        const app = own(testInfo, 'storage')

        await gotoApplication(page, 'bench-01', app)

        const card = storageCard(page)

        await expect(card).toContainText('The service declares the buckets avatars and exports.')
        await card.getByRole('button', { name: 'Connect a bucket' }).click()

        const form = dialog(page)

        await expect(form.getByRole('heading', { name: 'Connect a bucket' })).toBeVisible()
        await form.getByLabel('Endpoint', { exact: true }).fill('https://s3.example.com')
        await form.getByLabel('Region', { exact: true }).fill('eu-central-1')
        await form.getByLabel('Bucket', { exact: true }).fill('shop-files')
        await form.getByLabel('Access key ID', { exact: true }).fill('AKIAEXAMPLE')
        await form.getByLabel('Secret access key', { exact: true }).fill('secret-key')
        await form.getByRole('button', { name: 'Connect', exact: true }).click()

        await expect(toast(page)).toContainText(`Saved. ${app} restarts with the bucket in a few seconds.`)
        await expect(card.getByTestId('object-storage-connected')).toContainText('s3://shop-files')
        await expect(card.getByRole('list', { name: 'Folders' })).toContainText(
            new RegExp(`avatars\\s*in\\s*${app}-[a-z0-9]{6}/avatars/`)
        )
        await expect(card).not.toContainText('AKIAEXAMPLE')

        await card.getByRole('button', { name: 'Change' }).click()
        await expect(dialog(page).getByLabel('Bucket', { exact: true })).toHaveValue('shop-files')
        await expect(dialog(page).getByLabel('Secret access key', { exact: true })).toHaveValue('')
        await dialog(page).getByLabel('Region', { exact: true }).fill('eu-west-1')
        await dialog(page).getByRole('button', { name: 'Save', exact: true }).click()

        await expect(toast(page)).toContainText(`Saved. ${app} restarts with the bucket in a few seconds.`)
        await expect(card.getByTestId('object-storage-connected')).toContainText('eu-west-1')

        await card.getByRole('button', { name: 'Disconnect' }).click()
        await expect(dialog(page)).toContainText(`Its files stay where they are, and ${app} can't reach them`)
        await dialog(page).getByRole('button', { name: 'Disconnect' }).click()

        await expect(toast(page)).toContainText(`Disconnected. ${app} restarts without the bucket in a few seconds.`)
        await expect(card.getByRole('button', { name: 'Connect a bucket' })).toBeVisible()
    })

    test("a bucket name Coresmith can't use is refused, and the form stays open with what was typed", async ({
        page
    }, testInfo) => {
        await gotoApplication(page, 'bench-01', own(testInfo, 'storage'))
        await storageCard(page).getByRole('button', { name: 'Connect a bucket' }).click()

        const form = dialog(page)

        await form.getByLabel('Region', { exact: true }).fill('eu-central-1')
        await form.getByLabel('Bucket', { exact: true }).fill('Shop_Files')
        await form.getByLabel('Access key ID', { exact: true }).fill('AKIAEXAMPLE')
        await form.getByLabel('Secret access key', { exact: true }).fill('secret-key')
        await form.getByRole('button', { name: 'Connect', exact: true }).click()

        await expect(form).toContainText("That isn't a bucket name. Use lowercase letters, digits, dots and hyphens.")
        await expect(form.getByLabel('Bucket', { exact: true })).toHaveAttribute('aria-invalid', 'true')
        await form.getByRole('button', { name: 'Cancel' }).click()
        await expect(storageCard(page).getByRole('button', { name: 'Connect a bucket' })).toBeVisible()
    })

    test('the card and its form pass axe in light and dark', async ({ page }, testInfo) => {
        for (const theme of ['light', 'dark'] as const) {
            await useTheme(page, theme)
            await gotoApplication(page, 'bench-01', own(testInfo, 'storage'))
            await expect(storageCard(page)).toBeVisible()

            expect(await blockingViolations(page)).toEqual([])

            await storageCard(page).getByRole('button', { name: 'Connect a bucket' }).click()
            await expect(dialog(page).getByRole('heading', { name: 'Connect a bucket' })).toBeVisible()

            expect(await blockingViolations(page)).toEqual([])

            await dialog(page).getByRole('button', { name: 'Cancel' }).click()
        }
    })
})

test.describe('object storage on phones', () => {
    test.skip(({ isMobile }) => !isMobile, 'The phone layout applies only below 640px')

    test('the phone app page leaves the storage card out, as it does the other settings', async ({ page }) => {
        await gotoApplication(page, 'bench-01', 'storage-chr')

        await expect(page.getByRole('heading', { name: 'storage-chr' }).first()).toBeVisible()
        await expect(storageCard(page)).toBeHidden()
    })
})
