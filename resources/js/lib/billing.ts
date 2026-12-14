// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

export type BillingNotes = {
    members: string | null
    single_sign_on: string | null
    offsite_backups: string | null
    hourly_backups: string | null
}

export type BillingBannerProps = {
    tone: 'warning' | 'destructive'
    title: string
    body: string
    action: string | null
}

export type BillingSummary = {
    plan: string | null
    label: string | null
    state: 'trialing' | 'active' | 'free' | 'past_due' | 'ending' | 'read_only'
    read_only: boolean
    can_manage: boolean
    href: string
    banner: BillingBannerProps | null
    notes: BillingNotes
}

export type PlanBlocker = {
    message: string
    links: { label: string; href: string }[]
}

export type BillingPeriod = 'month' | 'year'

export type PlanOption = {
    key: 'starter' | 'pro' | 'business'
    label: string
    summary: string
    yearly_summary: string
    current: boolean
    available: boolean
    yearly_available: boolean
    change_note: string | null
    blockers: PlanBlocker[]
    notes: string[]
}

export type PeriodSwitch = {
    to: BillingPeriod
    note: string
}

export type SelfHosting = {
    has_subscription: boolean
    ends_on: string | null
    trial_ends_on: string | null
    guide: string
}

export type CheckoutStatus = {
    status: 'success' | 'cancelled'
    awaiting: boolean
    message: string
    timeout_message: string
}

export type BillingPage = {
    can_manage: boolean
    plan: {
        key: string | null
        label: string
        badge: { label: string; tone: 'accent' | 'warning' | 'destructive' }
        line: string
        amount: string
        usage: string
        note: string | null
        ai: string | null
        upgrade: { title: string; body: string; plan: string } | null
        primary: 'change' | 'choose' | 'keep' | null
        self_host: boolean
    }
    payment: { label: string; expires: string | null } | null
    portal: boolean
    payment_note: string
    invoices: {
        id: string
        period: string
        number: string
        amount: string
        status: { label: string; tone: 'success' | 'warning' | 'destructive' | 'outline' }
        pdf: string | null
    }[]
    invoice_count: number
    invoices_note: string | null
    receipts_to: string | null
    plans: PlanOption[]
    interval: BillingPeriod | null
    yearly_note: string | null
    switch_note: PeriodSwitch | null
    self_hosting: SelfHosting
    move: TeamMove | null
    checkout: CheckoutStatus | null
    tax: boolean
    choose?: string | null
}

export type TeamMove = {
    to: string
    since: string
    file: string | null
    can_cancel: boolean
}
