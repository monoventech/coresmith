// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

const PLACE = 'hidden-value-'

const PLAIN = /^[\p{L}\p{N} _.:%+/,-]{0,24}$/u

const SECRET_NAME = /pass(?:wd|word|phrase|code)|secret|token|credential|private_?key|api_?key|salt|hash/i

const PARTS = {
    mysql: /(--(?=\s|$)[^\n]*|#[^\n]*|\/\*[^]*?\*\/)|((?:[bBxXnN]|_[a-zA-Z0-9]+\s*)?'(?:[^'\\]|\\[^]|'')*'|"(?:[^"\\]|\\[^]|"")*")|`(?:[^`]|``)*`|[\p{L}_][\p{L}\p{N}_$]*/gu,
    postgresql:
        /(--[^\n]*|\/\*[^]*?\*\/)|([eE]'(?:[^'\\]|\\[^]|'')*'|(?:[bBxXnN]|[uU]&)?'(?:[^']|'')*'|\$(\w*)\$[^]*?\$\3\$)|"(?:[^"]|"")*"|[\p{L}_][\p{L}\p{N}_$]*/gu
}

export type Hidden = { sql: string; values: string[] }

export function hideValues(sql: string, engine: string): Hidden {
    const values: string[] = []
    const parts = engine === 'mysql' ? PARTS.mysql : PARTS.postgresql
    const bare = sql.replace(parts, (part, comment?: string, text?: string) => (comment || text ? ' ' : part))
    const guarded = SECRET_NAME.test(bare)

    const shown = sql.replace(parts, (part, comment?: string, text?: string) => {
        if (comment) {
            return ' '
        }

        if (!text || (!guarded && PLAIN.test(text.slice(1, -1)))) {
            return part
        }

        values.push(text)

        return `'${PLACE}${values.length}'`
    })

    return { sql: shown.trim(), values }
}

export function showInWords(words: string, values: string[]): string {
    return words.replace(
        new RegExp(`'?${PLACE}(\\d+)'?`, 'g'),
        (_, number: string) => values[Number(number) - 1] ?? 'a value'
    )
}

export function showValues(sql: string, values: string[]): string | null {
    const places = new RegExp(`'${PLACE}(\\d+)'`, 'g')
    const known = [...sql.matchAll(places)].every(([, number]) => values[Number(number) - 1] !== undefined)

    if (!known || sql.replace(places, '').includes(PLACE.slice(0, -1))) {
        return null
    }

    return sql.replace(places, (_, number: string) => values[Number(number) - 1])
}
