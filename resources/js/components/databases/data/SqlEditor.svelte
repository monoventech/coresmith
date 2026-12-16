<script lang="ts">
    // Copyright 2026 Monoven Ltd. All rights reserved.
    // Licensed under the Elastic License v2 (ELv2).
    // See LICENSE file in the project root.
    import type { ListedTable } from '@/lib/databaseData'
    import {
        autocompletion,
        closeBrackets,
        closeBracketsKeymap,
        closeCompletion,
        completionKeymap
    } from '@codemirror/autocomplete'
    import { defaultKeymap, history, historyKeymap } from '@codemirror/commands'
    import type { SQLNamespace } from '@codemirror/lang-sql'
    import { MySQL, PostgreSQL, sql, SQLDialect } from '@codemirror/lang-sql'
    import { bracketMatching, HighlightStyle, syntaxHighlighting } from '@codemirror/language'
    import type { Extension } from '@codemirror/state'
    import { Compartment, EditorState, Prec } from '@codemirror/state'
    import { drawSelection, EditorView, keymap, lineNumbers, placeholder } from '@codemirror/view'
    import { tags } from '@lezer/highlight'
    import { onMount, untrack } from 'svelte'

    let {
        value = $bindable(''),
        type,
        tables,
        label,
        hint,
        describedby,
        onselect,
        onrun
    }: {
        value?: string
        type: string
        tables: ListedTable[]
        label: string
        hint: string
        describedby: string
        onselect: (text: string) => void
        onrun: () => void
    } = $props()

    let holder: HTMLDivElement
    let editor = $state.raw<EditorView | null>(null)
    const language = new Compartment()
    const WORDS =
        'select from where and or not in is null like ilike between exists any all some distinct on as join inner left right full outer cross natural using lateral group by having order asc desc nulls first last limit offset fetch union intersect except with recursive window over partition range rows preceding following current row case when then else end cast filter insert into values default returning conflict do nothing update set delete truncate create table view materialized index unique primary key foreign references constraint check cascade restrict if alter add drop column rename to type enum schema database extension begin start transaction commit rollback savepoint release explain analyze verbose vacuum reindex concurrently grant revoke show describe replace ignore duplicate engine charset collate auto_increment true false unknown interval'
    const FUNCTIONS =
        'count sum avg min max coalesce nullif greatest least now current_date current_time current_timestamp date_trunc date_part extract to_char to_timestamp age generate_series array_agg string_agg json_agg jsonb_agg json_build_object jsonb_build_object row_number rank dense_rank lag lead length lower upper trim substring replace concat round floor ceil abs random md5 gen_random_uuid group_concat ifnull date_format date_add date_sub datediff unix_timestamp from_unixtime'
    const dialects = {
        mysql: SQLDialect.define({ ...MySQL.spec, keywords: WORDS, builtin: FUNCTIONS }),
        postgresql: SQLDialect.define({ ...PostgreSQL.spec, keywords: WORDS, builtin: FUNCTIONS })
    }

    const words = HighlightStyle.define([
        { tag: [tags.keyword, tags.operatorKeyword, tags.modifier], color: 'var(--primary-strong)', fontWeight: '500' },
        { tag: tags.string, color: 'var(--success-strong)' },
        { tag: tags.special(tags.string), color: 'var(--foreground)' },
        { tag: [tags.number, tags.bool, tags.null], color: 'var(--warning-strong)' },
        { tag: [tags.comment, tags.lineComment, tags.blockComment], color: 'var(--muted-foreground)' }
    ])

    const look = EditorView.theme({
        '&': { color: 'var(--foreground)', fontSize: '13px', maxHeight: '45vh' },
        '&.cm-focused': { outline: 'none' },
        '.cm-scroller': { fontFamily: 'var(--font-mono)', lineHeight: '1.65', minHeight: '9.5rem' },
        '.cm-content': { padding: '0.75rem 0', caretColor: 'var(--primary)' },
        '.cm-line': { padding: '0 0.875rem 0 0.5rem' },
        '.cm-cursor': { borderLeftColor: 'var(--primary)', borderLeftWidth: '2px' },
        '.cm-gutters': { backgroundColor: 'transparent', color: 'var(--muted-foreground)', border: 'none' },
        '.cm-lineNumbers .cm-gutterElement': { minWidth: '2.5rem', padding: '0 0.25rem 0 0.5rem' },
        '.cm-placeholder': { color: 'var(--muted-foreground)' },
        '.cm-selectionBackground, &.cm-focused > .cm-scroller > .cm-selectionLayer .cm-selectionBackground': {
            backgroundColor: 'color-mix(in oklab, var(--primary) 24%, transparent)'
        },
        '.cm-matchingBracket, &.cm-focused .cm-matchingBracket': {
            backgroundColor: 'var(--accent)',
            outline: '1px solid var(--border)'
        },
        '.cm-tooltip': {
            backgroundColor: 'var(--popover)',
            color: 'var(--popover-foreground)',
            border: '1px solid var(--border)',
            borderRadius: '0.5rem',
            boxShadow: 'var(--shadow-md)',
            overflow: 'hidden'
        },
        '.cm-tooltip.cm-tooltip-autocomplete > ul': {
            fontFamily: 'var(--font-mono)',
            fontSize: '12.5px',
            maxHeight: '15rem'
        },
        '.cm-tooltip.cm-tooltip-autocomplete > ul > li': { padding: '0.25rem 0.625rem' },
        '.cm-tooltip-autocomplete ul li[aria-selected]': {
            backgroundColor: 'var(--accent)',
            color: 'var(--accent-foreground)'
        },
        '.cm-completionMatchedText': { textDecoration: 'none', color: 'var(--primary-strong)' },
        '.cm-completionDetail': { color: 'var(--muted-foreground)', fontStyle: 'normal' }
    })

    function grammar(known: ListedTable[]): Extension {
        const names: Record<string, SQLNamespace> = {}

        for (const table of known) {
            const columns = table.columns.map(([name, kind]) => ({ label: name, type: 'property', detail: kind }))

            if (table.schema) {
                names[table.schema] = {
                    ...(names[table.schema] as Record<string, SQLNamespace>),
                    [table.name]: columns
                }
            } else {
                names[table.name] = columns
            }
        }

        return sql({
            dialect: type === 'mysql' ? dialects.mysql : dialects.postgresql,
            schema: names,
            upperCaseKeywords: true
        })
    }

    onMount(() => {
        const view = new EditorView({
            parent: holder,
            state: EditorState.create({
                doc: value,
                extensions: [
                    Prec.highest(
                        keymap.of([
                            {
                                key: 'Mod-Enter',
                                run: (view) => {
                                    closeCompletion(view)
                                    onrun()

                                    return true
                                }
                            }
                        ])
                    ),
                    lineNumbers(),
                    history(),
                    drawSelection(),
                    bracketMatching(),
                    closeBrackets(),
                    autocompletion({ icons: false }),
                    syntaxHighlighting(words),
                    language.of(grammar(tables)),
                    keymap.of([...closeBracketsKeymap, ...defaultKeymap, ...historyKeymap, ...completionKeymap]),
                    placeholder(hint),
                    EditorView.lineWrapping,
                    EditorView.contentAttributes.of({ 'aria-label': label, 'aria-describedby': describedby }),
                    EditorView.updateListener.of((update) => {
                        if (update.docChanged) {
                            value = update.state.doc.toString()
                        }

                        if (update.docChanged || update.selectionSet) {
                            const { from, to } = update.state.selection.main
                            onselect(update.state.sliceDoc(from, to).trim())
                        }
                    }),
                    EditorView.domEventHandlers({
                        blur: (_, view) => {
                            setTimeout(() => view.hasFocus || closeCompletion(view), 200)
                        }
                    }),
                    look
                ]
            })
        })

        editor = view

        return () => view.destroy()
    })

    $effect(() => {
        const wanted = value

        untrack(() => {
            if (editor && editor.state.doc.toString() !== wanted) {
                editor.dispatch({ changes: { from: 0, to: editor.state.doc.length, insert: wanted } })
            }
        })
    })

    $effect(() => {
        const known = tables

        editor?.dispatch({ effects: language.reconfigure(grammar(known)) })
    })
</script>

<div bind:this={holder} data-testid="sql-editor"></div>
