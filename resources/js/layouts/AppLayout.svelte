<script lang="ts">
    import CoresmithLogo from '@/components/brand/CoresmithLogo.svelte'
    import AccountDialog from '@/components/panel/AccountDialog.svelte'
    import BillingBanner from '@/components/panel/BillingBanner.svelte'
    import CommandPalette from '@/components/panel/CommandPalette.svelte'
    import MobileNav from '@/components/panel/MobileNav.svelte'
    import Toast from '@/components/panel/Toast.svelte'
    import Explorer from '@/components/shell/Explorer.svelte'
    import Rail from '@/components/shell/Rail.svelte'
    import TeamSwitcher from '@/components/shell/TeamSwitcher.svelte'
    import TopBar from '@/components/shell/TopBar.svelte'
    import * as Sheet from '@/components/ui/sheet'
    import { announcement } from '@/lib/announce.svelte'
    import { closeExplorer, explorerInline, explorerState, initializeExplorer } from '@/lib/explorer.svelte'
    import { getInitials } from '@/lib/initials'
    import { follow, livePaused, SHARED, toggleLive } from '@/lib/live.svelte'
    import type { ExplorerProps, PanelProps } from '@/lib/panel'
    import { appPath } from '@/lib/panel'
    import { Link, page, router } from '@inertiajs/svelte'
    import { ChevronsUpDown, ListChecks, Pause, Search } from '@lucide/svelte'
    import type { Snippet } from 'svelte'
    import { onMount, untrack } from 'svelte'

    let {
        detail = false,
        children
    }: {
        detail?: boolean
        children?: Snippet
    } = $props()

    let palette = $state(false)
    let seed = $state('')
    let account = $state(false)

    function search(text = '') {
        seed = text
        palette = true
    }

    function focusMain() {
        document.getElementById('main')?.focus()
    }

    function resume() {
        toggleLive()
        focusMain()
    }

    const shell = explorerState()
    const user = $derived(page.props.auth.user)
    const billing = $derived(page.props.billing)
    const panel = $derived(page.props.panel as PanelProps | null)
    const explorer = $derived(page.props.explorer as ExplorerProps | null)
    const inline = $derived(explorerInline())
    const onBilling = $derived(appPath(page.url, panel?.base).startsWith('/settings/billing'))
    const onBannerPage = $derived(
        billing?.href
            ? page.url.split(/[?#]/)[0] === billing.href.replace(/^https?:\/\/[^/]+/, '').split(/[?#]/)[0]
            : false
    )
    const live = $derived(
        `${panel?.team?.id ?? ''}:${panel?.live.streaming ? 'on' : 'off'}:${panel?.live.socket?.key ?? ''}`
    )

    $effect(() => {
        if (live.startsWith(':')) {
            return
        }

        return untrack(() => follow({ only: [...SHARED], async: true, shell: true }))
    })

    onMount(() => {
        initializeExplorer()

        const onKey = (event: KeyboardEvent) => {
            if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
                event.preventDefault()
                seed = ''
                palette = !palette
            }
        }

        window.addEventListener('keydown', onKey)
        const stop = router.on('navigate', closeExplorer)

        return () => {
            window.removeEventListener('keydown', onKey)
            stop()
        }
    })
</script>

<div class="panel flex h-dvh overflow-hidden bg-background font-sans text-foreground">
    <a
        href="#main"
        class="focus-ring sr-only z-50 rounded-md border border-border bg-card px-3 py-2 text-[13px] font-medium text-foreground no-underline focus:not-sr-only focus:fixed focus:top-2 focus:left-2"
        onclick={(event) => {
            event.preventDefault()
            focusMain()
        }}
        data-testid="skip-link"
    >
        Skip to content
    </a>
    <p class="sr-only" role="status" data-testid="announcer">{announcement()}</p>
    <Rail onAccount={() => (account = true)} onResume={resume} />

    {#if explorer && inline}
        <div class="hidden sm:flex">
            <Explorer {explorer} onSearch={search} />
        </div>
    {/if}

    <div class="flex min-w-0 flex-1 flex-col">
        <TopBar />

        <div class="relative flex min-h-0 flex-1 flex-col">
            <main
                id="main"
                tabindex="-1"
                {...{ 'scroll-region': '' }}
                class="relative min-w-0 flex-1 overflow-y-auto outline-none max-sm:scroll-pb-24 sm:has-data-section-index:scroll-pt-16"
                data-testid="panel-main"
            >
                <div class="mx-auto flex min-h-full max-w-302 flex-col px-4.5 pt-3 pb-24 sm:px-10 sm:pt-8 sm:pb-8">
                    {#if !detail}
                        <div class="mt-2 mb-0.5 flex items-center gap-2 sm:hidden">
                            <CoresmithLogo variant="mark" label={null} class="size-6.5 shrink-0 text-foreground" />
                            {#if explorer}
                                <TeamSwitcher
                                    class="focus-ring flex min-h-11 min-w-0 cursor-pointer items-center gap-1.5 rounded-md bg-transparent px-1 text-base font-semibold"
                                >
                                    <span class="truncate">{explorer.team.name}</span>
                                    <ChevronsUpDown class="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
                                </TeamSwitcher>
                            {/if}
                            {#if panel?.setup && !panel.setup.complete}
                                <Link
                                    href={route('setup.show')}
                                    class="focus-ring inline-flex min-h-11 shrink-0 items-center rounded-md no-underline"
                                    data-testid="phone-setup"
                                >
                                    <span
                                        class="tint-primary inline-flex h-8 items-center gap-1.5 rounded-md border px-2 text-xs font-medium text-primary-strong"
                                    >
                                        <ListChecks class="size-3.5" aria-hidden="true" />
                                        <span>
                                            Setup<span class="sr-only">
                                                step {panel.setup.current + 1} of {panel.setup.total}
                                            </span>
                                        </span>
                                        <span class="font-mono" aria-hidden="true">
                                            {panel.setup.current + 1}/{panel.setup.total}
                                        </span>
                                    </span>
                                </Link>
                            {/if}
                            <button
                                type="button"
                                class="focus-ring ml-auto inline-flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-lg bg-transparent text-muted-foreground"
                                aria-label="Search"
                                onclick={() => search()}
                            >
                                <Search class="size-4.75" />
                            </button>
                            <button
                                type="button"
                                class="focus-ring inline-flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-full bg-transparent"
                                aria-label="Account, {getInitials(user.name)}"
                                onclick={() => (account = true)}
                            >
                                <span
                                    class="inline-flex size-8 items-center justify-center rounded-full border border-border bg-muted text-xs font-semibold text-muted-foreground"
                                >
                                    {getInitials(user.name)}
                                </span>
                            </button>
                        </div>
                    {/if}

                    {#if livePaused()}
                        <button
                            type="button"
                            class="focus-ring tint-warning mt-2 mb-3 flex min-h-11 w-full cursor-pointer items-center gap-2.5 rounded-lg border px-3.5 text-left text-[13px] font-medium sm:hidden"
                            onclick={resume}
                        >
                            <Pause class="size-4 shrink-0 text-warning-strong" aria-hidden="true" />
                            Live updates paused
                            <span class="ml-auto text-primary-strong">Resume</span>
                        </button>
                    {/if}

                    {#if billing?.banner && !onBilling && !onBannerPage}
                        <BillingBanner banner={billing.banner} href={billing.href} />
                    {/if}

                    {@render children?.()}
                </div>
            </main>
            <div class="grain pointer-events-none absolute inset-0" aria-hidden="true"></div>
        </div>
    </div>

    {#if explorer && !shell.wide}
        <Sheet.Root bind:open={shell.open}>
            <Sheet.Content
                side="left"
                showCloseButton={false}
                class="gap-0 p-0 data-[side=left]:w-72 data-[side=left]:border-r-0 data-[side=left]:sm:max-w-72"
            >
                <Sheet.Title class="sr-only">Explorer</Sheet.Title>
                <Explorer {explorer} onSearch={search} />
            </Sheet.Content>
        </Sheet.Root>
    {/if}

    <MobileNav />
    <CommandPalette bind:open={palette} {seed} />
    <AccountDialog bind:open={account} />
    <Toast />
</div>
