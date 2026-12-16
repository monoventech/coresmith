import type { BillingSummary } from '@/lib/billing'
import type { Auth } from '@/types/auth'
import type { route as routeFn } from 'ziggy-js'

declare global {
    const route: typeof routeFn
}

// Extend ImportMeta interface for Vite...
declare module 'vite/client' {
    interface ImportMetaEnv {
        readonly VITE_APP_NAME: string
        [key: string]: string | boolean | undefined
    }

    interface ImportMeta {
        readonly env: ImportMetaEnv
        readonly glob: <T>(pattern: string, options?: { eager?: boolean }) => Record<string, T>
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string
            appName?: string
            auth: Auth
            edition: 'self-hosted' | 'cloud'
            billing: BillingSummary | null
            [key: string]: unknown
        }
        flashDataType: {
            success?: string
            error?: string
            plainTextToken?: string
            databasePassword?: string
            databaseUser?: string
            databaseUserPassword?: string
            passwordLink?: string
        }
    }
}
