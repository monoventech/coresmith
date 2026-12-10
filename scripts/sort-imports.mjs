// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import { execFileSync } from 'node:child_process'
import { existsSync, readFileSync, writeFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { dirname, extname, join, resolve } from 'node:path'
import { pathToFileURL } from 'node:url'

const SCRIPT_FILES = /\.(m|c)?(j|t)sx?$/
const SVELTE_FILES = /\.svelte$/
const SKIPPED = [
    /\/node_modules\//,
    /\/vendor\//,
    /\/public\/build\//,
    /\/components\/ui\//,
    /\/[Ff]ixtures\//,
    /\.d\.ts$/
]

function projectModule(file, name) {
    let directory = dirname(resolve(file))

    while (true) {
        if (existsSync(join(directory, 'node_modules', name, 'package.json'))) {
            return { root: directory, path: createRequire(join(directory, 'package.json')).resolve(name) }
        }

        const parent = dirname(directory)

        if (parent === directory) {
            return null
        }

        directory = parent
    }
}

function ignoredByGit(file) {
    try {
        execFileSync('git', ['check-ignore', '-q', file], { cwd: dirname(file), stdio: 'ignore' })

        return true
    } catch {
        return false
    }
}

function eligible(file, hook) {
    if (
        !(SCRIPT_FILES.test(file) || SVELTE_FILES.test(file)) ||
        SKIPPED.some((pattern) => pattern.test(file)) ||
        !existsSync(file)
    ) {
        return false
    }

    return !hook || !ignoredByGit(file)
}

function indented(code, edit) {
    const lineStart = code.lastIndexOf('\n', edit.span.start - 1) + 1
    const indent = code.slice(lineStart).match(/^[ \t]*/)[0]

    if (indent === '') {
        return edit.newText
    }

    const text = edit.newText.replace(/\n(?=[^\n])/g, `\n${indent}`)

    return lineStart === edit.span.start && /^\S/.test(text) ? indent + text : text
}

function sortScript(ts, code, fileName) {
    const host = {
        getScriptFileNames: () => [fileName],
        getScriptVersion: () => '1',
        getScriptSnapshot: (name) => (name === fileName ? ts.ScriptSnapshot.fromString(code) : undefined),
        getCurrentDirectory: () => '/',
        getCompilationSettings: () => ({ allowJs: true, noResolve: true, noLib: true, jsx: ts.JsxEmit.Preserve }),
        getDefaultLibFileName: () => 'lib.d.ts',
        fileExists: (name) => name === fileName,
        readFile: (name) => (name === fileName ? code : undefined)
    }
    const service = ts.createLanguageService(host, ts.createDocumentRegistry())
    const formatting = {
        ...ts.getDefaultFormatCodeSettings('\n'),
        indentSize: 4,
        tabSize: 4,
        convertTabsToSpaces: true
    }

    try {
        const changes = service.organizeImports(
            { type: 'file', fileName, mode: ts.OrganizeImportsMode.SortAndCombine },
            formatting,
            {}
        )
        const edits = changes.flatMap((change) => change.textChanges).sort((a, b) => b.span.start - a.span.start)

        return edits.reduce(
            (text, edit) =>
                text.slice(0, edit.span.start) + indented(code, edit) + text.slice(edit.span.start + edit.span.length),
            code
        )
    } finally {
        service.dispose()
    }
}

function sortSvelte(ts, code) {
    return code.replace(/(<script\b([^>]*)>)([\s\S]*?)(<\/script>)/g, (whole, open, attributes, body, close) => {
        const typed = /\blang\s*=\s*["']?ts\b/.test(attributes)

        return open + sortScript(ts, body, typed ? '/component.ts' : '/component.js') + close
    })
}

async function format(prettier, file, text) {
    process.chdir(prettier.root)

    const module = await import(pathToFileURL(prettier.path).href)
    const api = module.default ?? module
    const options = (await api.resolveConfig(file)) ?? {}

    return api.format(text, { ...options, filepath: file })
}

async function sortFile(file) {
    const typescript = projectModule(file, 'typescript')

    if (typescript === null) {
        return null
    }

    const ts = createRequire(import.meta.url)(typescript.path)
    const original = readFileSync(file, 'utf8')
    const sorted = SVELTE_FILES.test(file)
        ? sortSvelte(ts, original)
        : sortScript(ts, original, `/module${extname(file)}`)

    if (sorted === original) {
        return null
    }

    const prettier = projectModule(file, 'prettier')
    const clean = prettier !== null && (await format(prettier, file, original)) === original
    const result = clean ? await format(prettier, file, sorted) : sorted

    return result === original ? null : result
}

async function main() {
    const args = process.argv.slice(2)
    const hook = args.includes('--hook')
    const check = args.includes('--check')
    const files = args.filter((arg) => !arg.startsWith('--')).map((file) => resolve(file))

    if (hook) {
        const input = JSON.parse(readFileSync(0, 'utf8') || '{}')
        const path = input.tool_input?.file_path ?? input.tool_response?.filePath

        if (typeof path === 'string') {
            files.push(resolve(path))
        }
    }

    if (args.includes('--all')) {
        const root = execFileSync('git', ['rev-parse', '--show-toplevel'], { encoding: 'utf8' }).trim()
        const listed = execFileSync(
            'git',
            ['ls-files', '-z', '--', '*.ts', '*.tsx', '*.js', '*.mjs', '*.cjs', '*.jsx', '*.svelte'],
            { cwd: root, encoding: 'utf8' }
        )

        files.push(
            ...listed
                .split('\0')
                .filter(Boolean)
                .map((file) => join(root, file))
        )
    }

    const changed = []
    const failed = []

    for (const file of files) {
        if (!eligible(file, hook)) {
            continue
        }

        try {
            const result = await sortFile(file)

            if (result === null) {
                continue
            }

            changed.push(file)

            if (!check) {
                writeFileSync(file, result)
            }
        } catch (error) {
            failed.push(`  ${file}: ${String(error?.message ?? error).split('\n')[0]}`)
        }
    }

    if (hook) {
        return
    }

    if (failed.length > 0) {
        process.stderr.write(`Couldn't sort imports in:\n${failed.join('\n')}\n`)
        process.exitCode = 1
    }

    if (check && changed.length > 0) {
        process.stderr.write(
            `Imports aren't sorted in:\n${changed.map((file) => `  ${file}`).join('\n')}\nRun bun run lint:imports:fix to sort them.\n`
        )
        process.exitCode = 1
    }

    if (!check && changed.length > 0 && args.includes('--verbose')) {
        process.stdout.write(`Sorted imports in:\n${changed.map((file) => `  ${file}`).join('\n')}\n`)
    }
}

await main()
