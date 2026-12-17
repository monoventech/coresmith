// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { Locator } from '@playwright/test'
import { expect, gotoApplication, gotoServer, main, test } from './support/fixtures'

function outline(button: Locator): Promise<string> {
    return button.evaluate((node) => getComputedStyle(node).borderTopColor)
}

test('Rename has the same outline as the buttons beside it on a server, an app and a project', async ({ page }) => {
    const rename = main(page).getByRole('button', { name: 'Rename', exact: true })

    await gotoServer(page, 'forge-01')
    const outlined = await outline(page.getByTestId('server-logs'))
    expect(await outline(main(page).getByRole('button', { name: 'Detach', exact: true }))).not.toBe(outlined)
    expect(await outline(rename)).toBe(outlined)

    await gotoApplication(page, 'forge-01', 'atlas')
    expect(await outline(rename)).toBe(outlined)

    await page.goto('/projects')
    await main(page).getByRole('link', { name: 'Storefront', exact: true }).click()
    await expect(page.getByRole('heading', { level: 1, name: 'Storefront' })).toBeVisible()
    expect(await outline(rename)).toBe(outlined)
})
