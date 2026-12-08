// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

export const DIGITS = '^\\d+$'

export function digits(text: string): string {
    return text.replace(/\D/g, '')
}

export function isWholeCode(value: string): boolean {
    return /^\d{6}$/.test(value)
}
