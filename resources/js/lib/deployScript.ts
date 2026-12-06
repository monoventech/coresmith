// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import { sendJson } from '@/lib/http'

export type DeployScriptFinding = {
    rule: string
    level: 'problem' | 'suggestion'
    line: number
    text: string
    message: string
}

const UNREACHABLE = "Coresmith didn't answer. Check your connection, then try again."

export async function checkDeployScript(
    url: string,
    script: string
): Promise<{ findings: DeployScriptFinding[] } | { error: string }> {
    try {
        const response = await sendJson(url, 'POST', { script })
        const data = (await response.json().catch(() => null)) as {
            findings?: DeployScriptFinding[]
            message?: string
        } | null

        if (response.ok && Array.isArray(data?.findings)) {
            return { findings: data.findings }
        }

        if (response.status === 429) {
            return { error: 'That was a lot of checks in one minute. Wait a moment, then try again.' }
        }

        return { error: response.status === 422 && data?.message ? data.message : UNREACHABLE }
    } catch {
        return { error: UNREACHABLE }
    }
}
