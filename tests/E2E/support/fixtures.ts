import AxeBuilder from '@axe-core/playwright'
import type { Browser, Locator, Page, TestInfo } from '@playwright/test'
import { test as base, expect } from '@playwright/test'
import { createHmac } from 'node:crypto'

export const REPOSITORY_READS = '**/repository-stack?**'

const suite = base.extend({
    page: async ({ page }, use) => {
        await page.route(REPOSITORY_READS, (route) =>
            route.fulfill({ json: { state: 'server_not_ready', server: 'this server' } })
        )
        await use(page)
        await page.unrouteAll({ behavior: 'ignoreErrors' })
    }
})

export const test = suite

export const asMember = suite.extend({
    storageState: 'tests/E2E/.auth/member.json'
})

export const asNarrowed = suite.extend({
    storageState: 'tests/E2E/.auth/narrowed.json'
})

export const asDeveloper = suite.extend({
    storageState: 'tests/E2E/.auth/developer.json'
})

export const asPartlyShared = suite.extend({
    storageState: 'tests/E2E/.auth/partial.json'
})

export const asGuest = suite.extend({
    storageState: { cookies: [], origins: [] }
})

export const asCloudMember = suite.extend({
    storageState: 'tests/E2E/.auth/cloud-member.json'
})

export const asCloudDeveloper = suite.extend({
    storageState: 'tests/E2E/.auth/cloud-developer.json'
})

export const asMover = suite.extend({
    // eslint-disable-next-line no-empty-pattern
    storageState: async ({}, use, testInfo) => {
        await use(`tests/E2E/.auth/${own(testInfo, 'mover')}.json`)
    }
})

export const asCloudLeaver = suite.extend({
    // eslint-disable-next-line no-empty-pattern
    storageState: async ({}, use, testInfo) => {
        await use(`tests/E2E/.auth/cloud-${own(testInfo, 'leaver')}.json`)
    }
})

export { expect }

export const PASSWORD = 'password-for-e2e'

export const ORIGINAL_HOST_KEY = 'SHA256:AAAAoriginalkeyfingerprintAAAAAAAAAAAAAAAAAA'

export const PRESENTED_HOST_KEY = 'SHA256:BBBBimpostorkeyfingerprintBBBBBBBBBBBBBBBBBB'

export const WAITING_INVITATION = 'e2eWaitingInvitation00000000000000000000'

export const EXPIRED_INVITATION = 'e2eExpiredInvitation00000000000000000000'

const CODES: Record<string, string> = {
    chromium: 'chr',
    firefox: 'ffx',
    webkit: 'wbk',
    'mobile-chrome': 'mch',
    'mobile-safari': 'msf'
}

export function own(testInfo: TestInfo, prefix: string, separator = '-'): string {
    const project = testInfo.project.name.replace(/^cloud-/, '')

    return `${prefix}${separator}${CODES[project] ?? project}`
}

export function twoFactorEmail(testInfo: TestInfo): string {
    return `${own(testInfo, 'two-factor')}@coresmith.test`
}

export function twoFactorSecret(testInfo: TestInfo): string {
    return `CORESMITHTWOFACTOR${own(testInfo, '', '').toUpperCase()}`.padEnd(32, 'A')
}

export function totp(secret: string, at = Date.now()): string {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'
    const bits = [...secret].map((char) => alphabet.indexOf(char).toString(2).padStart(5, '0')).join('')
    const key = Buffer.from((bits.match(/.{8}/g) ?? []).map((byte) => parseInt(byte, 2)))
    const counter = Buffer.alloc(8)
    counter.writeBigUInt64BE(BigInt(Math.floor(at / 30_000)))
    const hash = createHmac('sha1', key).update(counter).digest()
    const offset = hash.readUInt8(hash.length - 1) & 0xf

    return String((hash.readUInt32BE(offset) & 0x7fffffff) % 1_000_000).padStart(6, '0')
}

export function wrongCode(secret: string): string {
    const near = [-30_000, 0, 30_000].map((shift) => totp(secret, Date.now() + shift))

    return ['000000', '111111', '222222', '333333'].find((code) => !near.includes(code)) ?? '444444'
}

export function isMobile(testInfo: TestInfo): boolean {
    return /(^|-)mobile-/.test(testInfo.project.name)
}

export async function signIn(page: Page, email: string, statePath: string) {
    await page.goto('/login')
    await page.getByLabel('Email address').fill(email)
    await page.getByLabel('Password', { exact: true }).fill(PASSWORD)
    await page.getByRole('button', { name: 'Sign in' }).click()

    await page.waitForURL('**/dashboard')
    await page.context().storageState({ path: statePath })
}

export function escape(value: string): string {
    return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
}

export async function pageData(page: Page): Promise<string> {
    await page.reload()

    const data = JSON.parse((await page.locator('script[data-page]').textContent()) ?? '{}')

    expect(Object.keys(data.props)).toContain('auth')

    return JSON.stringify(data)
}

export function main(page: Page): Locator {
    return page.getByTestId('panel-main')
}

export function toast(page: Page): Locator {
    return page.locator('[data-testid="toast"]:not([inert])')
}

export function dialog(page: Page): Locator {
    return page.getByRole('dialog')
}

export async function searchFor(page: Page, text: string): Promise<Locator> {
    const palette = page.getByRole('dialog', { name: 'Command palette' })

    await expect(page.getByRole('heading', { level: 1 })).toBeVisible()

    if (isMobile(test.info())) {
        await page.getByRole('button', { name: 'Search', exact: true }).click()
    } else {
        await page.keyboard.press('ControlOrMeta+K')
    }

    await palette.getByRole('combobox', { name: 'Search commands' }).fill(text)

    return palette
}

export async function runCommand(page: Page, label: string) {
    const palette = await searchFor(page, label)

    await palette.getByRole('option', { name: label }).click()
    await expect(palette).toHaveCount(0)
}

export function tabs(page: Page, label: string): Locator {
    return page.getByRole('navigation', { name: label })
}

export function nav(page: Page): Locator {
    return page.getByRole('navigation', { name: 'Main' }).filter({ visible: true })
}

const SECTIONS: Record<string, string> = { Fleet: 'Fleet', Deployments: 'Deploys', Releases: 'Releases' }

function wayBack(page: Page, label: string): Locator {
    if (isMobile(test.info())) {
        return page.getByTestId('back-link')
    }

    const section = SECTIONS[label]

    if (section !== undefined) {
        return nav(page).getByRole('link', { name: section, exact: true })
    }

    return page
        .getByRole('navigation', { name: 'Breadcrumb' })
        .getByRole('link', { name: label, exact: true })
        .or(main(page).getByRole('link', { name: label, exact: true }))
        .first()
}

export async function expectWayBack(page: Page, label: string): Promise<void> {
    if (isMobile(test.info())) {
        await expect(page.getByTestId('back-link')).toHaveText(`← ${label}`)

        return
    }

    await expect(page.getByTestId('back-link')).toBeHidden()
    await expect(wayBack(page, label)).toBeVisible()
}

export async function goWayBack(page: Page, label: string): Promise<void> {
    await wayBack(page, label).click()
}

export const NARROW_PHONE = { width: 280, height: 400 }

export function tabOverhang(tab: Locator): Promise<number> {
    return tab.evaluate((element) => {
        const box = element.getBoundingClientRect()
        const strip = (element.parentElement as HTMLElement).getBoundingClientRect()

        return Math.max(box.right - strip.right, strip.left - box.left)
    })
}

export async function expectTabInView(tab: Locator) {
    await expect.poll(() => tabOverhang(tab)).toBeLessThanOrEqual(1)
}

export async function tabStaysInViewAsTabsWiden(page: Page, url: string, label: string, name: string) {
    await page.setViewportSize(NARROW_PHONE)
    await page.goto(url)

    const strip = tabs(page, label)
    const tab = strip.getByRole('link', { name, exact: true })
    const width = () => strip.evaluate((element) => element.scrollWidth)

    await expect(tab).toHaveAttribute('aria-current', 'page')
    await expectTabInView(tab)
    await expect(main(page)).toHaveJSProperty('scrollTop', 0)
    await strip.evaluate((element) => element.scrollIntoView({ block: 'nearest' }))

    const before = await width()
    const top = await main(page).evaluate((element) => element.scrollTop)

    await strip.evaluate((element) => {
        element.style.height = `${element.offsetHeight}px`
        element.querySelectorAll<HTMLElement>('a').forEach((link) => {
            link.style.letterSpacing = '0.1em'
        })
    })

    await expect.poll(width).toBeGreaterThan(before)
    await expectTabInView(tab)
    await expect(main(page)).toHaveJSProperty('scrollTop', top)
}

export async function tabComesIntoViewAsStripNarrows(page: Page, url: string, label: string, name: string) {
    await page.setViewportSize({ ...NARROW_PHONE, width: 1000 })
    await page.goto(url)

    const strip = tabs(page, label)
    const tab = strip.getByRole('link', { name, exact: true })

    await expect(tab).toHaveAttribute('aria-current', 'page')
    await page.setViewportSize(NARROW_PHONE)

    await expect.poll(() => strip.evaluate((element) => element.scrollLeft)).toBeGreaterThan(0)
    await expectTabInView(tab)
    await expect(main(page)).toHaveJSProperty('scrollTop', 0)
}

export async function useTheme(page: Page, theme: 'light' | 'dark') {
    const origin = new URL(test.info().project.use.baseURL ?? 'http://127.0.0.1:8123')

    await page.context().addCookies([{ name: 'appearance', value: theme, domain: origin.hostname, path: '/' }])
    await page.addInitScript((value) => window.localStorage.setItem('appearance', value), theme)
}

export async function gotoServer(page: Page, name: string, team?: string) {
    await page.goto(team ? `/${team}/dashboard` : '/dashboard')
    await page.getByTestId('server-card').getByRole('link', { name, exact: true }).click()
    await page.waitForURL(/\/servers\/[\w.-]+$/)
    await expect(page.getByRole('heading', { level: 1, name })).toBeVisible()
}

export async function gotoServerTab(
    page: Page,
    server: string,
    tab: 'Apps' | 'Databases' | 'Services' | 'Network' | 'Hardening' | 'Activity'
) {
    await gotoServer(page, server)

    if (tab !== 'Apps') {
        await tabs(page, 'Server sections').getByRole('link', { name: tab, exact: true }).click()
        await page.waitForURL(new RegExp(`/${tab.toLowerCase()}$`))
    }
}

export function applicationRow(page: Page, name: string): Locator {
    return page
        .getByTestId('applications-table')
        .getByRole('link')
        .filter({ has: page.getByText(name, { exact: true }) })
}

export function databaseRow(page: Page, name: string): Locator {
    return page
        .getByTestId('databases-table')
        .getByRole('link')
        .filter({ has: page.getByText(name, { exact: true }) })
}

export async function gotoApplication(page: Page, server: string, name: string, team?: string) {
    await gotoServer(page, server, team)
    await applicationRow(page, name).click()
    await page.waitForURL(/\/applications\/[\w.-]+$/)
    await expect(page.getByRole('heading', { level: 1, name, exact: true })).toBeVisible()
}

export async function gotoDatabase(page: Page, server: string, name: string) {
    await gotoServerTab(page, server, 'Databases')
    await databaseRow(page, name).click()
    await page.waitForURL(/\/databases\/[\w.-]+$/)
    await expect(page.getByRole('heading', { level: 1, name, exact: true })).toBeVisible()
}

export async function gotoSettings(
    page: Page,
    tab: 'General' | 'Team' | 'Git' | 'Cloud providers' | 'AI' | 'Notifications' | 'API tokens' | 'Billing'
) {
    await page.goto('/dashboard')
    await nav(page).getByRole('link', { name: 'Settings' }).click()
    await page.waitForURL(/\/settings$/)

    if (tab !== 'General') {
        await tabs(page, 'Settings').getByRole('link', { name: tab, exact: true }).click()
        await expect(tabs(page, 'Settings').getByRole('link', { name: tab, exact: true })).toHaveAttribute(
            'aria-current',
            'page'
        )
    }
}

export async function captureClipboard(page: Page) {
    await page.addInitScript(() => {
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText: async (text: string) => void Object.assign(window, { copied: text }) }
        })
    })
}

export async function refuseClipboard(page: Page) {
    await page.addInitScript(() => {
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText: () => Promise.reject(new DOMException('Clipboard refused', 'NotAllowedError')) }
        })
    })
}

export function cloudInvitation(testInfo: TestInfo): string {
    return own(testInfo, 'e2eCloudInvite', '').padEnd(20, '0')
}

export async function clipboardText(page: Page): Promise<string> {
    return page.evaluate(() => String(Reflect.get(window, 'copied') ?? ''))
}

export async function guestPage(browser: Browser, testInfo: TestInfo): Promise<Page> {
    const { baseURL, viewport, userAgent, deviceScaleFactor, isMobile, hasTouch } = testInfo.project.use
    const context = await browser.newContext({
        baseURL,
        viewport,
        userAgent,
        deviceScaleFactor,
        ...(isMobile ? { isMobile, hasTouch } : {}),
        storageState: { cookies: [], origins: [] }
    })

    return context.newPage()
}

export async function backToMonoven(page: Page) {
    await page.goto('/monoven/dashboard')
    await expect(page.getByRole('heading', { level: 1, name: 'Your fleet' })).toBeVisible()
}

export async function openSetupWith(page: Page, slug: string, github: Record<string, unknown>, delay = 0) {
    await page.route(`**/${slug}/setup**`, async (route) => {
        if (route.request().headers()['x-inertia'] === undefined) {
            await route.fallback()

            return
        }

        const response = await route.fetch()
        const body = await response.json()

        body.props.github = { ...body.props.github, ...github }
        await new Promise((resolve) => setTimeout(resolve, delay))
        await route.fulfill({ response, json: body })
    })
    await page.goto(`/${slug}/setup`)
    await page
        .getByRole('navigation', { name: 'Setup steps' })
        .getByRole('button', { name: /Connect GitHub/ })
        .click()
    await page.waitForURL(/[?&]step=0$/)
}

export async function openSecurity(page: Page) {
    await page.goto('/settings/security')

    if (new URL(page.url()).pathname === '/user/confirm-password') {
        await page.getByLabel('Password', { exact: true }).fill(PASSWORD)
        await page.getByRole('button', { name: 'Confirm' }).click()
        await page.waitForURL(/\/settings\/security$/)
    }

    await expect(page.getByTestId('password-card')).toBeVisible()
}

type InertiaBody = { props: Record<string, unknown>; flash?: Record<string, unknown> }

export async function withInertia(page: Page, url: RegExp, change: (body: InertiaBody) => void) {
    await page.route(url, async (route) => {
        if (route.request().headers()['x-inertia'] === undefined) {
            await route.fallback()

            return
        }

        const response = await route.fetch()
        const body = (await response.json()) as InertiaBody

        change(body)
        await route.fulfill({ response, json: body })
    })
}

export type FleetProps = {
    panel?: { live?: { streaming: boolean } }
    explorer?: { servers: unknown[] }
    crumbs?: { label: string }[]
}

export async function streamFleet(page: Page, change: (props: FleetProps) => void = () => undefined) {
    await withInertia(page, /.*/, (body) => {
        const props = body.props as FleetProps

        if (props.panel?.live) {
            props.panel.live.streaming = true
        }

        change(props)
    })

    const reverb = await fakeReverb(page)

    return {
        async subscribed() {
            await expect.poll(() => reverb.team()).not.toBeNull()
        },
        changed() {
            reverb.emit(reverb.team() as string, 'fleet.changed')
        }
    }
}

export async function fakeReverb(page: Page, options: { refuse?: RegExp } = {}) {
    const channels: string[] = []
    let send: ((message: string) => void) | null = null

    await page.route('**/broadcasting/auth', (route) =>
        options.refuse?.test(route.request().postData() ?? '')
            ? route.fulfill({ status: 403, contentType: 'text/html', body: 'Forbidden' })
            : route.fulfill({ json: { auth: 'coresmith-local:signature' } })
    )
    await page.routeWebSocket(/\/app\//, (socket) => {
        send = (message) => socket.send(message)
        socket.send(
            JSON.stringify({
                event: 'pusher:connection_established',
                data: JSON.stringify({ socket_id: '1234.5678', activity_timeout: 120 })
            })
        )
        socket.onMessage((message) => {
            const frame = JSON.parse(String(message))

            if (frame.event === 'pusher:subscribe') {
                channels.push(frame.data.channel)
                socket.send(
                    JSON.stringify({
                        event: 'pusher_internal:subscription_succeeded',
                        channel: frame.data.channel,
                        data: '{}'
                    })
                )
            }
        })
    })

    return {
        channels,
        team(): string | null {
            return channels.find((channel) => channel.startsWith('private-teams.')) ?? null
        },
        emit(channel: string, event: string, data: Record<string, unknown> = {}) {
            send?.(JSON.stringify({ event, channel, data: JSON.stringify(data) }))
        }
    }
}

export async function withProps(page: Page, url: RegExp, change: (props: Record<string, unknown>) => void) {
    await withInertia(page, url, (body) => change(body.props))
}

export async function refusing(page: Page, url: RegExp, act: () => Promise<void>) {
    const answered = page.waitForResponse(
        (response) => url.test(response.url()) && response.request().method() !== 'GET'
    )

    await page.route(url, async (route) => {
        if (route.request().method() === 'GET') {
            await route.fallback()

            return
        }

        const headers = Object.fromEntries(
            Object.entries(route.request().headers()).filter(
                ([name]) => name.startsWith('x-inertia') || name === 'x-requested-with' || name === 'accept'
            )
        )

        await route.fulfill({ response: await page.request.get(page.url(), { headers }) })
    })
    await act()
    await answered
    await page.unroute(url)
}

export async function blockingViolations(page: Page): Promise<string[]> {
    await page.waitForLoadState('load')
    await page.waitForLoadState('networkidle', { timeout: 5_000 }).catch(() => undefined)
    await page.evaluate(() =>
        Promise.race([
            Promise.all(
                document
                    .getAnimations()
                    .filter((animation) => animation.effect?.getTiming().iterations !== Infinity)
                    .map((animation) => animation.finished.catch(() => undefined))
            ),
            new Promise((resolve) => setTimeout(resolve, 3_000))
        ])
    )

    const grain = await page.addStyleTag({ content: '.grain::after { content: none !important; }' })
    const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
    await grain.evaluate((style) => style.remove())

    return results.violations
        .filter((violation) => ['serious', 'critical'].includes(violation.impact ?? ''))
        .flatMap((violation) =>
            violation.nodes.map((node) => `${violation.id}: ${node.target.join(' ')} ${node.failureSummary ?? ''}`)
        )
}

export async function noSidewaysScroll(page: Page) {
    const overflow = await page.evaluate(() => {
        const main = document.querySelector('main')
        const page = document.documentElement.scrollWidth - document.documentElement.clientWidth
        const inner = main ? main.scrollWidth - main.clientWidth : 0

        return Math.max(page, inner)
    })

    expect(overflow).toBeLessThanOrEqual(1)
}
