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

const DROPPED_BY_GMAIL =
    /<style>(?:(?!<\/style>)[\s\S])*?(?:@font-face|prefers-color-scheme)[\s\S]*?<\/style>|<meta name="(?:color-scheme|supported-color-schemes)"[^>]*>/gi

const DARKENS_ON_ITS_OWN = 'Only Chromium darkens a page on its own, like the Android WebView Gmail shows mail in'

async function darkenLikeGmail(page: Page): Promise<void> {
    const devtools = await page.context().newCDPSession(page)

    await page.emulateMedia({ colorScheme: 'light' })
    await devtools.send('Emulation.setAutoDarkModeOverride', { enabled: true })
}

async function openAsGmailShowsIt(page: Page, folder: string, name: string): Promise<void> {
    await page.setContent(readFileSync(join(folder, `${name}.html`), 'utf8').replace(DROPPED_BY_GMAIL, ''), {
        waitUntil: 'load'
    })
}

async function coloursAt(reader: Page, shot: Buffer, width: number, points: [number, number][]): Promise<number[][]> {
    return reader.evaluate(
        async ({ data, width, points }) => {
            const image = new Image()
            image.src = `data:image/png;base64,${data}`
            await image.decode()

            const canvas = document.createElement('canvas')
            canvas.width = image.width
            canvas.height = image.height
            const context = canvas.getContext('2d')

            if (context === null) {
                throw new Error('This browser gave no 2D canvas to read the screenshot with')
            }

            context.drawImage(image, 0, 0)
            const scale = image.width / width

            return points.map(([x, y]) =>
                Array.from(context.getImageData(Math.floor(x * scale), Math.floor(y * scale), 1, 1).data.slice(0, 3))
            )
        },
        { data: shot.toString('base64'), width, points }
    )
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

test('a mail app that darkens emails itself, as Gmail on Android does, darkens each button in one piece', async ({
    page,
    baseURL,
    browserName
}) => {
    test.skip(browserName !== 'chromium', DARKENS_ON_ITS_OWN)
    test.setTimeout(90_000)

    const { folder, names } = previews(String(baseURL))
    const reader = await page.context().newPage()
    let checked = 0

    await darkenLikeGmail(page)

    for (const name of names) {
        await openAsGmailShowsIt(page, folder, name)

        const button = page.locator('a.button').first()

        if ((await button.count()) === 0) {
            continue
        }

        const box = await button.boundingBox()
        expect(box, name).not.toBeNull()

        const width = box?.width ?? 0
        const height = box?.height ?? 0
        const padding: [number, number][] = [
            [6, height / 2],
            [width - 6, height / 2],
            [width / 2, 4],
            [width / 2, height - 4]
        ]
        const aboveTheLabel: [number, number][] = [
            [21, 13],
            [width - 21, 13]
        ]
        const colours = await coloursAt(reader, await button.screenshot(), width, [...padding, ...aboveTheLabel])
        const spread = [0, 1, 2].map((channel) => {
            const values = colours.map((colour) => colour[channel] ?? 0)

            return Math.max(...values) - Math.min(...values)
        })

        expect(Math.max(...spread), `${name}: ${JSON.stringify(colours)}`).toBeLessThanOrEqual(3)
        checked++
    }

    expect(checked).toBeGreaterThan(20)
    await reader.close()
})

test('a mail app that darkens emails itself still shows the logo, on a light panel of its own', async ({
    page,
    baseURL,
    browserName
}) => {
    test.skip(browserName !== 'chromium', DARKENS_ON_ITS_OWN)

    const { folder } = previews(String(baseURL))
    const reader = await page.context().newPage()

    await darkenLikeGmail(page)
    await openAsGmailShowsIt(page, folder, 'team-invitation')

    const logo = page.locator('img.logo-light')
    const box = await logo.boundingBox()
    expect(box).not.toBeNull()

    const middle = (box?.height ?? 0) / 2
    const [panel, ring] = await coloursAt(reader, await logo.screenshot(), box?.width ?? 0, [
        [4, middle],
        [12, middle]
    ])

    expect(
        panel?.every((channel) => channel > 200),
        `panel ${String(panel)}`
    ).toBe(true)
    expect(
        ring?.every((channel) => channel < 80),
        `ring ${String(ring)}`
    ).toBe(true)
    await reader.close()
})
