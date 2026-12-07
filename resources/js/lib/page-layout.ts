// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import AccountLayout from '@/layouts/account/Layout.svelte'
import AppLayout from '@/layouts/AppLayout.svelte'
import AuthLayout from '@/layouts/AuthLayout.svelte'
import SettingsLayout from '@/layouts/settings/Layout.svelte'

export function pageLayout(name: string) {
    switch (true) {
        case name === 'Install':
        case name === 'auth/SetupRequired':
        case name === 'settings/Removing':
            return null
        case name === 'Error':
        case name.startsWith('auth/'):
            return AuthLayout
        case name.startsWith('settings/'):
            return [AppLayout, SettingsLayout]
        case name.startsWith('account/'):
            return [AppLayout, AccountLayout]
        default:
            return AppLayout
    }
}
