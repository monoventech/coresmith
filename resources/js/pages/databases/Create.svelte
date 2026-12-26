<script module lang="ts">
    export const layout = { detail: true }
</script>

<script lang="ts">
    import AppHead from '@/components/AppHead.svelte'
    import BackLink from '@/components/BackLink.svelte'
    import FieldError from '@/components/FieldError.svelte'
    import { Button } from '@/components/ui/button'
    import { Label } from '@/components/ui/label'
    import { NativeSelect } from '@/components/ui/native-select'
    import { Form, Link } from '@inertiajs/svelte'
    import { untrack } from 'svelte'

    type Engine = 'postgresql' | 'mysql' | 'redis'
    type App = {
        id: string
        name: string
        server: string | null
        uses: { sql: string | null; redis: string | null }
        names: Record<Engine, string> | null
    }

    let {
        server,
        apps = [],
        add_app_href = null,
        postgres = { versions: [], shipped: null, system: '' },
        holds = []
    }: {
        server: { id: string; name: string; href: string }
        apps: App[]
        add_app_href: string | null
        postgres?: { versions: number[]; shipped: number | null; system: string }
        holds?: { type: string; engine: string; server: string; create_href: string | null }[]
    } = $props()

    let engine = $state<Engine>('postgresql')
    let appId = $state('')
    let place = $state(untrack(() => apps[0]?.server ?? ''))
    let version = $state(untrack(() => String(postgres.versions[0] ?? '')))

    const redis = $derived(engine === 'redis')
    const held = $derived(holds.find((each) => each.type === engine))
    const taken = $derived(held !== undefined)
    const versions = $derived(
        postgres.versions.map((each, index) => ({
            value: String(each),
            label:
                each === postgres.shipped
                    ? `${each}, the one ${postgres.system} ships`
                    : index === postgres.versions.length - 1
                      ? `${each}, the newest`
                      : String(each)
        }))
    )
    const kind = $derived(redis ? 'redis' : 'sql')
    const chosen = $derived(apps.find((app) => app.id === appId) ?? null)
    const places = $derived([...new Set(apps.map((app) => app.server ?? ''))])
    const placeOptions = $derived(
        places.map((name) => ({ value: name, label: name === '' ? `${server.name}, this server` : name }))
    )
    const appOptions = $derived(
        apps
            .filter((app) => (app.server ?? '') === place)
            .map((app) => {
                const uses = app.uses[kind]

                return {
                    value: app.id,
                    label: uses ? `${app.name} (already uses ${uses})` : app.name,
                    disabled: uses !== null
                }
            })
    )
    const boundaries = $derived(
        redis
            ? [
                  ['Localhost only', 'never bound to a public interface'],
                  ['An instance of its own', 'its own port, process and data, apart from every other app'],
                  ['Its own password', 'anything without it is turned away'],
                  ['Encrypted at rest', 'the password is stored encrypted after it is shown once']
              ]
            : [
                  ['Localhost only', 'never bound to a public interface'],
                  ['Its own user', 'no shared credentials between apps'],
                  ['Least privilege', 'standard grants unless you choose more'],
                  ['Encrypted at rest', 'the password is stored encrypted after it is shown once']
              ]
    )
</script>

<AppHead title="Create a database" />

<BackLink href={server.href} label={server.name} />

<h1 class="type-h1 m-0 mb-1.5">Create a database</h1>
<p class="type-body-sm mb-7 text-muted-foreground">
    On <span class="font-mono text-[13px]">{server.name}</span>, listening on localhost only. Coresmith names it after
    the app it's for and adds the connection to that app's variables.
</p>

<div class="grid grid-cols-2 items-start gap-4 max-[900px]:grid-cols-1">
    <div class="rounded-xl border border-border bg-card p-6">
        {#if apps.length === 0}
            <div class="flex flex-col items-start gap-4" data-testid="database-needs-app">
                <p class="m-0 text-[14px]">
                    Each database Coresmith creates is for an app, so <span class="font-mono text-[13px]">
                        {server.name}
                    </span> needs an app first.
                </p>
                {#if add_app_href}
                    <Button href={add_app_href} class="max-sm:w-full">Add an app</Button>
                {:else}
                    <p class="m-0 text-[12.5px] text-muted-foreground">
                        Someone who can add apps on this team can add one.
                    </p>
                {/if}
            </div>
        {:else}
            <Form method="post" action={route('servers.databases.store', server.id)}>
                {#snippet children({ errors, processing })}
                    <div class="flex flex-col gap-4">
                        <div>
                            <Label for="type" class="mb-1.5">Engine</Label>
                            <NativeSelect
                                id="type"
                                name="type"
                                bind:value={engine}
                                options={[
                                    { value: 'postgresql', label: 'PostgreSQL' },
                                    { value: 'mysql', label: 'MySQL' },
                                    { value: 'redis', label: 'Redis' }
                                ]}
                            />
                            <FieldError message={errors.type} />
                            {#if taken}
                                <p class="m-0 mt-1.5 text-[12.5px]" role="status" data-testid="replica-here">
                                    {server.name} holds the replica of {held?.engine} on {held?.server}.
                                    {#if held?.create_href}
                                        <Link
                                            href={held.create_href}
                                            class="focus-ring rounded-sm font-medium text-primary-strong underline-offset-4 hover:underline max-sm:py-3.5 sm:whitespace-nowrap"
                                        >
                                            Create it on {held.server}
                                        </Link>
                                    {:else}
                                        Create it on {held?.server}.
                                    {/if}
                                </p>
                            {/if}
                        </div>
                        {#if engine === 'postgresql' && versions.length > 1 && !taken}
                            <div>
                                <Label for="version" class="mb-1.5">Version</Label>
                                <NativeSelect
                                    id="version"
                                    name="version"
                                    bind:value={version}
                                    options={versions}
                                    aria-describedby="version-hint"
                                />
                                <FieldError message={errors.version} />
                                <p id="version-hint" class="m-0 mt-1.5 text-[12.5px] text-muted-foreground">
                                    It's the first PostgreSQL database on {server.name}, and later ones share its
                                    version. You can upgrade it from a database's page.
                                </p>
                            </div>
                        {/if}
                        {#if places.length > 1 || place !== ''}
                            <div>
                                <Label for="app-server" class="mb-1.5">The app runs on</Label>
                                <NativeSelect
                                    id="app-server"
                                    options={placeOptions}
                                    bind:value={() => place, (name: string) => ((place = name), (appId = ''))}
                                    aria-describedby={place === '' ? undefined : 'other-server-note'}
                                />
                                {#if place !== ''}
                                    <p
                                        id="other-server-note"
                                        class="m-0 mt-1.5 text-[12.5px] text-muted-foreground"
                                        data-testid="other-server-note"
                                    >
                                        Coresmith makes a private, encrypted link between {place} and {server.name}. The
                                        database stays closed to everyone else.
                                    </p>
                                {/if}
                            </div>
                        {/if}
                        <div>
                            <Label for="application_id" class="mb-1.5">App</Label>
                            <NativeSelect
                                id="application_id"
                                name="application_id"
                                required
                                placeholder="Pick an app"
                                bind:value={appId}
                                options={appOptions}
                                aria-invalid={errors.application_id ? true : undefined}
                                aria-describedby="database-name-preview"
                            />
                            <FieldError message={errors.application_id} />
                            <p
                                id="database-name-preview"
                                class="m-0 mt-1.5 text-[12.5px] text-muted-foreground"
                                data-testid="database-name-preview"
                            >
                                {#if chosen === null}
                                    Coresmith names the database after the app you pick.
                                {:else if chosen.uses[kind]}
                                    {chosen.name} already uses {chosen.uses[kind]}. Pick another app or engine.
                                {:else if chosen.names === null}
                                    Coresmith names it after {chosen.name}{redis
                                        ? '.'
                                        : ', with a user of the same name.'}
                                {:else}
                                    Called <span class="font-mono text-[12px] text-foreground">
                                        {chosen.names[engine]}
                                    </span>{redis ? '.' : ', with a user of the same name.'}
                                {/if}
                            </p>
                        </div>
                        {#if redis}
                            <p class="m-0 text-[12.5px] text-muted-foreground" data-testid="redis-instance-note">
                                It gets an instance of its own on a free port, with its own password. Coresmith adds the
                                host, port and password to the app's variables.
                            </p>
                        {:else}
                            <div>
                                <Label for="privilege_level" class="mb-1.5">Privileges</Label>
                                <NativeSelect
                                    id="privilege_level"
                                    name="privilege_level"
                                    value="standard"
                                    options={[
                                        { value: 'standard', label: 'Standard, suits almost every app' },
                                        { value: 'extended', label: 'Extended, adds views, routines and events' },
                                        { value: 'full', label: 'Full, for apps that manage their own schema' }
                                    ]}
                                />
                            </div>
                        {/if}
                        <Button type="submit" class="w-full" disabled={processing || taken}>Create the database</Button>
                    </div>
                {/snippet}
            </Form>
        {/if}
    </div>

    <div class="rounded-xl border border-border bg-card p-6">
        <h3 class="type-h3 m-0 mb-1">How it's isolated</h3>
        <p class="mb-4 text-[12.5px] text-muted-foreground">The same boundaries every app gets.</p>
        <ol class="m-0 flex list-none flex-col gap-0.5 p-0">
            {#each boundaries as [name, desc], index (name)}
                <li class="flex items-baseline gap-3 py-1.75">
                    <span class="w-4 flex-none font-mono text-[12px] text-primary-strong">{index + 1}</span>
                    <span class="text-[13.5px]">
                        <span class="font-medium">{name}</span><span class="text-muted-foreground">{`, ${desc}`}</span>
                    </span>
                </li>
            {/each}
        </ol>
    </div>
</div>
