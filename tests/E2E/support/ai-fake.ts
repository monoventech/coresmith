// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

const PORT = Number(process.env.E2E_AI_PORT ?? 8128)

type Message = { role: string; content: string | Array<{ type: string; text?: string }> }

function json(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
}

function text(message: Message | undefined): string {
    if (!message) {
        return ''
    }

    return typeof message.content === 'string'
        ? message.content
        : message.content.map((part) => part.text ?? '').join('\n')
}

function answer(properties: string[], prompt: string): Record<string, unknown> {
    if (properties.includes('answer')) {
        return { answer: 'ok' }
    }

    if (properties.includes('expression')) {
        return { expression: '0 6 * * 1-5' }
    }

    if (properties.includes('issues')) {
        return {
            issues: [
                {
                    group: 1,
                    title: 'The cart is used before it is set',
                    explanation:
                        'CheckoutController reads $cart before the session holds one, so every new visitor hits it.',
                    steps: ['Start the cart in the session before `CheckoutController@show` reads it.'],
                    setting: 'none'
                }
            ]
        }
    }

    if (properties.includes('suggestions')) {
        const field = /^- ([a-z_]+):/m.exec(prompt)?.[1] ?? 'framework'

        return {
            suggestions: [{ field, value: 'nuxt', file: 'package.json', why: 'The build script runs nuxt build.' }]
        }
    }

    if (properties.includes('script')) {
        const listed = prompt.split('The script, with line numbers:\n')[1] ?? ''

        return {
            summary: 'Installs exactly what the lock file lists and runs without sudo.',
            changes: [{ line: 1, why: 'Use `npm ci`, which installs what package-lock.json holds.' }],
            script: listed
                .split('\n')
                .map((line) =>
                    line
                        .replace(/^\d+: /, '')
                        .replace(/^sudo /, '')
                        .replace(/\bnpm install\b/, 'npm ci')
                )
                .join('\n')
        }
    }

    const evidence = /^(\d+) \| (.*Could not resolve.*)$/m.exec(prompt)

    return {
        cause: "resources/js/app.js imports ./components/Chart.vue, but the file in the repository is chart.vue. Your Mac ignores the difference in case, and the server's Linux doesn't.",
        steps: [
            'Rename the file to `Chart.vue` with `git mv`, or change the import to match.',
            'Push, and Coresmith deploys again.'
        ],
        evidence: evidence ? [{ line: Number(evidence[1]), text: evidence[2] }] : [],
        confidence: 'high',
        setting: 'runtime'
    }
}

Bun.serve({
    port: PORT,
    hostname: '127.0.0.1',
    async fetch(request) {
        const url = new URL(request.url)

        if (url.pathname === '/health') {
            return new Response('ok')
        }

        if (url.pathname.includes('/refuse')) {
            return json({ error: { message: 'Incorrect API key provided.', type: 'invalid_request_error' } }, 401)
        }

        if (request.method === 'GET' && url.pathname.endsWith('/v1/models')) {
            return json({
                object: 'list',
                data: [
                    { id: 'fake-large', object: 'model' },
                    { id: 'fake-small', object: 'model' }
                ]
            })
        }

        if (request.method === 'POST' && url.pathname.endsWith('/v1/chat/completions')) {
            const body = (await request.json()) as {
                model: string
                messages: Message[]
                response_format?: { json_schema?: { schema?: { properties?: Record<string, unknown> } } }
            }

            if (body.model === 'fake-broken') {
                return json({ error: { message: 'The model crashed.', type: 'server_error' } }, 500)
            }

            const prompt = text(body.messages.filter((message) => message.role === 'user').at(-1))
            const content = answer(Object.keys(body.response_format?.json_schema?.schema?.properties ?? {}), prompt)

            return json({
                id: `chatcmpl-e2e-${crypto.randomUUID().slice(0, 8)}`,
                object: 'chat.completion',
                created: Math.floor(Date.now() / 1000),
                model: body.model,
                choices: [
                    {
                        index: 0,
                        message: { role: 'assistant', content: JSON.stringify(content) },
                        finish_reason: 'stop'
                    }
                ],
                usage: {
                    prompt_tokens: Math.ceil(prompt.length / 4),
                    completion_tokens: 60,
                    total_tokens: Math.ceil(prompt.length / 4) + 60
                }
            })
        }

        return json({ error: { message: `The e2e AI double does not answer ${request.method} ${url.pathname}.` } }, 404)
    }
})
