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
    'provisioning-failed',
    'app-not-answering',
    'server-unreachable',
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
    test(`emails read clearly in ${scheme} mode, under the logo`, async ({ page, baseURL }) => {
        test.setTimeout(90_000)
        await page.emulateMedia({ colorScheme: scheme })

        for (const name of EVERY_PART) {
            await openEmail(page, String(baseURL), name)

            const logo = page.getByRole('img', { name: 'Coresmith' })

            await expect(logo, name).toBeVisible()
            expect(await logo.evaluate((image: HTMLImageElement) => image.naturalWidth), name).toBeGreaterThan(0)
            await expect(page.getByRole('heading', { level: 1 }), name).toBeVisible()
            expect(await blockingViolations(page), name).toEqual([])
        }
    })
}

test('the steps sit side by side on a wide screen and become a list on a phone', async ({ page, baseURL }) => {
    const places = () =>
        page.locator('.step').evaluateAll((steps) =>
            steps.map((step) => {
                const box = step.getBoundingClientRect()
                const name = step.querySelector('.step-name')?.getBoundingClientRect()
                const status = step.querySelector('.step-status')?.getBoundingClientRect()

                return {
                    left: box.left,
                    top: box.top,
                    width: box.width,
                    name: name?.top ?? 0,
                    status: status?.top ?? 0
                }
            })
        )

    await page.setViewportSize({ width: 900, height: 900 })
    await openEmail(page, String(baseURL), 'deploy-failed')
    const wide = await places()

    expect(wide).toHaveLength(6)
    expect(new Set(wide.map((step) => Math.round(step.top))).size).toBe(1)
    expect(wide.every((step) => step.status > step.name)).toBe(true)

    await page.setViewportSize({ width: 375, height: 900 })
    await openEmail(page, String(baseURL), 'deploy-failed')
    const narrow = await places()

    expect(new Set(narrow.map((step) => Math.round(step.left))).size).toBe(1)
    expect(new Set(narrow.map((step) => Math.round(step.top))).size).toBe(6)
    expect(narrow.every((step) => Math.abs(step.status - step.name) < 4 && step.width > 300)).toBe(true)
})

test('a domain in a headline stays on one line, and splits only after a dot on a phone', async ({ page, baseURL }) => {
    const lines = () =>
        page.locator('h1 .domain').evaluate((domain) => {
            const found: { top: number; text: string }[] = []

            for (const part of domain.childNodes) {
                if (!(part instanceof Text)) {
                    continue
                }

                const range = document.createRange()
                range.selectNodeContents(part)

                const boxes = [...range.getClientRects()].map((box) => Math.round(box.top))
                const last = found.at(-1)

                if (new Set(boxes).size > 1) {
                    return ['split inside a name']
                }

                if (last === undefined || last.top !== boxes[0]) {
                    found.push({ top: boxes[0] ?? 0, text: part.data })
                } else {
                    last.text += part.data
                }
            }

            return found.map((line) => line.text)
        })

    await page.setViewportSize({ width: 900, height: 900 })
    await openEmail(page, String(baseURL), 'certificate-expiring')
    expect(await lines()).toEqual(['shop.northwind.example'])

    await page.setViewportSize({ width: 320, height: 900 })
    await openEmail(page, String(baseURL), 'certificate-expiring')
    const narrow = await lines()

    expect(narrow.length).toBeGreaterThan(1)
    expect(narrow.join('')).toBe('shop.northwind.example')
    expect(narrow.slice(0, -1).every((line) => line.endsWith('.'))).toBe(true)
})

test('no step name breaks in the middle of a word', async ({ page, baseURL }) => {
    await page.setViewportSize({ width: 900, height: 900 })

    for (const name of ['deploy-failed', 'deploy-failed-live', 'provisioning-failed', 'app-toggled']) {
        await openEmail(page, String(baseURL), name)

        const broken = await page.locator('.step-name').evaluateAll((names) =>
            names.flatMap((label) => {
                const text = label.firstChild

                if (!(text instanceof Text)) {
                    return []
                }

                return [...text.data.matchAll(/\S+/g)]
                    .filter((word) => {
                        const range = document.createRange()
                        range.setStart(text, word.index)
                        range.setEnd(text, word.index + word[0].length)

                        return new Set([...range.getClientRects()].map((box) => Math.round(box.top))).size > 1
                    })
                    .map((word) => word[0])
            })
        )

        expect(broken, name).toEqual([])
    }
})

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

test('a mail app that recolours the header still shows the logo, on a dark panel of its own', async ({
    page,
    baseURL
}) => {
    const { folder } = previews(String(baseURL))
    const reader = await page.context().newPage()

    await openAsGmailShowsIt(page, folder, 'team-invitation')
    await page.addStyleTag({ content: '.header-cell { background-color: #f5f2ed !important; }' })

    const logo = page.getByRole('img', { name: 'Coresmith' })
    const box = await logo.boundingBox()
    expect(box).not.toBeNull()

    const middle = (box?.height ?? 0) / 2
    const [panel, ring] = await coloursAt(reader, await logo.screenshot(), box?.width ?? 0, [
        [3, middle],
        [9, middle]
    ])

    expect(
        panel?.every((channel) => channel < 60),
        `panel ${String(panel)}`
    ).toBe(true)
    expect(
        ring?.every((channel) => channel > 180),
        `ring ${String(ring)}`
    ).toBe(true)
    await reader.close()
})

test('a mail app that darkens emails itself keeps the header, and every colour in the row, apart', async ({
    page,
    baseURL,
    browserName
}) => {
    test.skip(browserName !== 'chromium', DARKENS_ON_ITS_OWN)

    const { folder } = previews(String(baseURL))
    const reader = await page.context().newPage()
    const shade = async (selector: string): Promise<number[]> => {
        const block = page.locator(selector).first()
        const box = await block.boundingBox()
        const [colour] = await coloursAt(reader, await block.screenshot(), box?.width ?? 0, [
            [(box?.width ?? 0) / 2, (box?.height ?? 0) / 2]
        ])

        return colour ?? []
    }
    const apart = (one: number[], other: number[]): number =>
        Math.max(...one.map((channel, index) => Math.abs(channel - (other[index] ?? 0))))

    await darkenLikeGmail(page)
    await openAsGmailShowsIt(page, folder, 'deploy-failed')

    const done = await shade('.fill-success')
    const failed = await shade('.fill-danger')
    const skipped = await shade('.fill-empty')

    expect(apart(done, failed), `done ${String(done)}, failed ${String(failed)}`).toBeGreaterThan(60)
    expect(apart(done, skipped), `done ${String(done)}, skipped ${String(skipped)}`).toBeGreaterThan(60)
    expect(apart(failed, skipped), `failed ${String(failed)}, skipped ${String(skipped)}`).toBeGreaterThan(60)

    const heading = page.getByRole('heading', { level: 1 })
    const headingBox = await heading.boundingBox()
    const across = Array.from({ length: 80 }, (_, index): [number, number] => [
        4 + index * 3,
        (headingBox?.height ?? 0) / 2
    ])
    const ink = (await coloursAt(reader, await heading.screenshot(), headingBox?.width ?? 0, across)).map(
        ([red]) => red ?? 0
    )

    expect(Math.max(...ink) - Math.min(...ink), 'the headline against the header').toBeGreaterThan(120)

    await openAsGmailShowsIt(page, folder, 'disk-pressure')

    const used = await shade('.fill-used')
    const over = await shade('.fill-warning')

    expect(apart(used, over), `used ${String(used)}, over ${String(over)}`).toBeGreaterThan(60)
    await reader.close()
})
