// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import type { Page } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { mkdtempSync, readFileSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { blockingViolations, escape, expect, test } from './support/fixtures'

const EVERY_PART = [
    'deploy-failed',
    'server-reachable',
    'disk-pressure',
    'app-toggled',
    'team-invitation',
    'verify-email',
    'weekly-digest',
    'update-failed'
]

let rendered: { folder: string; names: string[] } | null = null

function previews(baseURL: string): { folder: string; names: string[] } {
    if (rendered === null) {
        const folder = mkdtempSync(join(tmpdir(), 'coresmith-mail-'))

        execFileSync('php', ['artisan', 'coresmith:mail-previews', '--env=e2e', `--path=${folder}`], {
            env: { ...process.env, APP_URL: baseURL },
            stdio: 'pipe'
        })

        rendered = { folder, names: Object.keys(JSON.parse(readFileSync(join(folder, 'previews.json'), 'utf8'))) }
    }

    return rendered
}

async function openEmail(page: Page, baseURL: string, name: string) {
    await page.setContent(readFileSync(join(previews(baseURL).folder, `${name}.html`), 'utf8'), { waitUntil: 'load' })
}

test.afterAll(() => {
    if (rendered !== null) {
        rmSync(rendered.folder, { recursive: true, force: true })
        rendered = null
    }
})

for (const scheme of ['light', 'dark'] as const) {
    test(`emails read clearly in ${scheme} mode, under the logo made for it`, async ({ page, baseURL }) => {
        test.setTimeout(90_000)
        await page.emulateMedia({ colorScheme: scheme })

        for (const name of EVERY_PART) {
            await openEmail(page, String(baseURL), name)

            const shown = page.locator(scheme === 'light' ? 'img.logo-light' : 'img.logo-dark')

            await expect(shown, name).toBeVisible()
            await expect(page.locator(scheme === 'light' ? 'img.logo-dark' : 'img.logo-light'), name).toBeHidden()
            expect(await shown.evaluate((image: HTMLImageElement) => image.naturalWidth), name).toBeGreaterThan(0)
            await expect(page.getByRole('heading', { level: 1 }), name).toBeVisible()
            expect(await blockingViolations(page), name).toEqual([])
        }
    })
}

test('every email fits the screen without scrolling sideways, and every link leads to Coresmith', async ({
    page,
    baseURL
}) => {
    test.setTimeout(90_000)

    for (const name of previews(String(baseURL)).names) {
        await openEmail(page, String(baseURL), name)

        const overflow = await page.evaluate(
            () => document.documentElement.scrollWidth - document.documentElement.clientWidth
        )
        const links = await page
            .locator('a[href]')
            .evaluateAll((anchors) => anchors.map((anchor) => anchor.getAttribute('href')))

        expect(overflow, name).toBeLessThanOrEqual(1)
        expect(links.length, name).toBeGreaterThan(0)

        for (const href of links) {
            expect(href, name).toMatch(new RegExp(`^${escape(String(baseURL))}(/|$)`))
        }
    }
})
