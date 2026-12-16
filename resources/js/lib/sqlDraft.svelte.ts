// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

type Kept = { sql: string; query: string | null }

const MOST_KEPT = 20

export class SqlDraft {
    sql = $state('')
    query = $state<string | null>(null)
    private placed = $state<string | null>(null)
    private kept = $state<Kept[]>([])

    constructor(sql: string) {
        this.sql = sql
        this.placed = sql
    }

    get goesBack(): boolean {
        return this.kept.length > 0
    }

    put(next: string, query: string | null, keepsThis = false) {
        if (this.sql.trim() !== '' && (keepsThis || this.sql !== this.placed)) {
            this.kept = [...this.kept.slice(1 - MOST_KEPT), { sql: this.sql, query: this.query }]
        }

        this.sql = next
        this.query = query
        this.placed = next
    }

    back() {
        const last = this.kept.at(-1)

        if (last) {
            this.kept = this.kept.slice(0, -1)
            this.sql = last.sql
            this.query = last.query
            this.placed = null
        }
    }

    typed() {
        if (this.sql.trim() === '') {
            this.query = null
        } else if (this.sql !== this.placed && this.sql === this.kept.at(-1)?.sql) {
            this.back()
        }
    }

    stored(sql: string, query: string) {
        if (this.sql === sql) {
            this.query = query
            this.placed = sql
        }
    }

    unstored(query: string) {
        if (this.query === query) {
            this.query = null
            this.placed = null
        }
    }
}
