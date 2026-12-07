// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

/// <reference types="node" />

import { pageLayout } from '@/lib/page-layout'
import { createInertiaApp } from '@inertiajs/svelte'
import createServer from '@inertiajs/svelte/server'
import { AsyncLocalStorage } from 'node:async_hooks'
import { env } from 'node:process'
import { render } from 'svelte/server'
import type { Config } from 'ziggy-js'
import { route } from 'ziggy-js'

type RouteList = Omit<Config, 'location'> & { location: string }

type ServerPage = Parameters<Exclude<Awaited<typeof app>, void>>[0]

const routes = new AsyncLocalStorage<Config>()

Object.defineProperty(globalThis, 'Ziggy', { get: () => routes.getStore() })
Object.assign(globalThis, { route })

const app = createInertiaApp({ layout: pageLayout })

createServer(
    async (page) => {
        const renderPage = await app

        if (!renderPage) {
            throw new Error('Inertia gave no render function on the server.')
        }

        const shared = page as ServerPage
        const list = shared.props.ziggy as RouteList | undefined

        return list === undefined
            ? renderPage(shared, render)
            : routes.run({ ...list, location: new URL(list.location) }, () => renderPage(shared, render))
    },
    { port: Number(env.INERTIA_SSR_PORT) || undefined }
)
