<script lang="ts">
    import AppHead from '@/components/AppHead.svelte'
    import FieldError from '@/components/FieldError.svelte'
    import CustomDomainCard from '@/components/settings/CustomDomainCard.svelte'
    import type { Invitation } from '@/components/settings/InvitationsCard.svelte'
    import InvitationsCard from '@/components/settings/InvitationsCard.svelte'
    import type { MemberAccess, Shareable } from '@/components/settings/MemberAccessDialog.svelte'
    import MemberAccessDialog, { reach } from '@/components/settings/MemberAccessDialog.svelte'
    import type { OffsiteDestination } from '@/components/settings/OffsiteBackupsCard.svelte'
    import OffsiteBackupsCard from '@/components/settings/OffsiteBackupsCard.svelte'
    import PasswordLinkDialog from '@/components/settings/PasswordLinkDialog.svelte'
    import PlanNote from '@/components/settings/PlanNote.svelte'
    import type { SingleSignOn } from '@/components/settings/SingleSignOnCard.svelte'
    import SingleSignOnCard from '@/components/settings/SingleSignOnCard.svelte'
    import TeamAddressCard from '@/components/settings/TeamAddressCard.svelte'
    import TerminalsCard from '@/components/settings/TerminalsCard.svelte'
    import { Badge } from '@/components/ui/badge'
    import { Button } from '@/components/ui/button'
    import * as Dialog from '@/components/ui/dialog'
    import { Input } from '@/components/ui/input'
    import { Label } from '@/components/ui/label'
    import { NativeSelect } from '@/components/ui/native-select'
    import { getInitials } from '@/lib/initials'
    import { cn } from '@/lib/utils'
    import { Form, page, router } from '@inertiajs/svelte'
    import { KeyRound, X } from '@lucide/svelte'

    interface Member {
        id: string
        name: string
        email: string
        role: string
        role_label: string | null
        two_factor: boolean
        is_you: boolean
        access: MemberAccess | null
        password_command: string | null
        deletes_account: boolean
        goes_with: { git: string[]; invitations: number }
    }

    type Address = {
        path: string
        domain: {
            hostname: string
            url: string
            verified: boolean
            checked: string | null
            failure: string | null
            records: { type: string; name: string; value: string }[]
        } | null
        custom_domains: boolean
    }

    let {
        team,
        address,
        members = [],
        invitations = [],
        invite_links: inviteLinks = false,
        roles = [],
        can,
        shareable = null,
        sso,
        offsite = null,
        terminals,
        password_link_minutes: passwordLinkMinutes = 60
    }: {
        team: { id: string; name: string; slug: string }
        address: Address
        members: Member[]
        invitations?: Invitation[]
        invite_links?: boolean
        roles: { value: string; label: string }[]
        can: {
            update: boolean
            manageMembers: boolean
            grantOwner: boolean
            shareAccess: boolean
            createPasswordLinks: boolean
        }
        shareable?: Shareable | null
        sso: SingleSignOn
        offsite?: OffsiteDestination | null
        terminals: { root: boolean; can_change: boolean }
        password_link_minutes?: number
    } = $props()

    const billing = $derived(page.props.billing)
    const memberNote = $derived(billing?.notes.members ?? null)
    const inviteHelp = $derived(
        page.props.edition === 'cloud'
            ? 'They get an email with a link to join.'
            : inviteLinks
              ? 'Someone with a confirmed account here joins straight away. For anyone else you get a link to send them.'
              : 'Someone with a confirmed account here joins straight away. Anyone else gets an email with a link to join.'
    )

    let inviting = $state(false)
    let renaming = $state(false)
    let renamingWorking = $state(false)
    let teamName = $state('')
    let teamNameError = $state<string | null>(null)

    function openRename() {
        teamName = team.name
        teamNameError = null
        renaming = true
    }

    function saveTeamName(event: SubmitEvent) {
        event.preventDefault()
        renamingWorking = true
        router.put(
            route('settings.team-name.update'),
            { name: teamName },
            {
                preserveScroll: true,
                onSuccess: () => (renaming = false),
                onError: (errors) => (teamNameError = errors.name ?? Object.values(errors)[0] ?? null),
                onFinish: () => (renamingWorking = false)
            }
        )
    }
    let removing = $state<Member | null>(null)
    let removeOpen = $state(false)
    let removingWorking = $state(false)
    let sharing = $state<Member | null>(null)
    let shareOpen = $state(false)
    let resetting = $state<Member | null>(null)
    let resetOpen = $state(false)

    const ACCESS = [
        { value: 'everything', label: 'Everything' },
        { value: 'shared', label: 'Only what I share' }
    ]

    const rowAction =
        'focus-ring inline-flex size-8 cursor-pointer items-center justify-center rounded-md bg-transparent text-muted-foreground transition-colors duration-(--dur-fast) hover:bg-muted max-sm:size-11'

    const assignable = $derived(can.grantOwner ? roles : roles.filter((role) => role.value !== 'owner'))

    let picked = $state<Record<string, string>>({})

    function changeRole(member: Member, role: string) {
        picked[member.id] = role
        router.put(
            route('teams.members.update', [team.id, member.id]),
            { role },
            { preserveScroll: true, onFinish: () => delete picked[member.id] }
        )
    }

    function share(member: Member) {
        sharing = member
        shareOpen = true
    }

    function reset(member: Member) {
        resetting = member
        resetOpen = true
    }

    function ask(member: Member) {
        removing = member
        removeOpen = true
    }

    function goesWith(member: Member | null): string {
        if (!member) {
            return ''
        }

        const { git, invitations } = member.goes_with
        const parts: string[] = []

        if (git.length > 0) {
            const names = git.length === 1 ? git[0] : `${git.slice(0, -1).join(', ')} and ${git[git.length - 1]}`

            parts.push(
                `${names}, which they connected, ${git.length === 1 ? 'is' : 'are'} disconnected. Apps keep deploying with their own deploy keys.`
            )
        }

        if (invitations > 0) {
            parts.push(
                invitations === 1
                    ? 'The invitation they sent is cancelled.'
                    : `The ${invitations} invitations they sent are cancelled.`
            )
        }

        return parts.join(' ')
    }

    function remove() {
        if (!removing) {
            return
        }

        removingWorking = true
        router.delete(route('teams.members.destroy', [team.id, removing.id]), {
            preserveScroll: true,
            onFinish: () => {
                removingWorking = false
                removeOpen = false
            }
        })
    }
</script>

<AppHead title="Team" />

<div class="overflow-hidden rounded-xl border border-border bg-card" data-testid="team-card">
    <div class="flex flex-wrap items-center gap-3 border-b border-border px-5.5 py-4">
        <div>
            <h3 class="type-h3 m-0">{team.name}</h3>
            <p class="mt-0.5 text-[12.5px] text-muted-foreground">Everyone with access to this team.</p>
        </div>
        <span class="ml-auto flex flex-wrap gap-2">
            {#if can.update}
                <Button variant="ghost" size="sm" onclick={openRename}>Rename</Button>
            {/if}
            {#if can.manageMembers}
                <Button size="sm" disabled={!!memberNote} onclick={() => (inviting = true)}>Invite someone</Button>
            {/if}
        </span>
        {#if memberNote}
            <div class="basis-full"><PlanNote note={memberNote} /></div>
        {/if}
    </div>
    <ul class="@container m-0 list-none p-0">
        {#each members as member (member.id)}
            {const manageable = $derived(
                can.manageMembers && !member.is_you && (can.grantOwner || member.role !== 'owner')
            )}
            <li
                class="flex min-h-13 flex-wrap items-center gap-3.5 border-b border-border px-5.5 py-1.5 text-[13.5px]"
                data-testid="member-row"
            >
                <span
                    class="inline-flex size-7.5 shrink-0 items-center justify-center rounded-full bg-muted text-[12px] font-semibold text-muted-foreground"
                >
                    {getInitials(member.name)}
                </span>
                <span
                    class="flex min-w-0 flex-1 items-center gap-3.5 @max-[920px]:flex-col @max-[920px]:items-start @max-[920px]:gap-0 @max-[830px]:basis-[calc(100%-2.75rem)]"
                >
                    <span class="w-36 truncate font-medium @max-[920px]:w-full">
                        {member.name}<span class="text-[12px] font-normal text-muted-foreground">
                            {member.is_you ? ' (you)' : ''}
                        </span>
                    </span>
                    <span
                        class="min-w-0 flex-1 truncate font-mono text-[12px] text-muted-foreground @max-[920px]:w-full"
                        data-testid="member-email"
                    >
                        {member.email}
                    </span>
                </span>
                {#if manageable}
                    <div class="w-32">
                        <NativeSelect
                            class="h-8 text-[12.5px]"
                            aria-label="Role for {member.name}"
                            bind:value={
                                () => picked[member.id] ?? member.role, (role: string) => changeRole(member, role)
                            }
                            options={assignable}
                        />
                    </div>
                {:else}
                    <span class="w-17.5 text-[12.5px] text-muted-foreground">{member.role_label}</span>
                {/if}
                <span class="w-15 shrink-0">
                    <Badge variant={member.two_factor ? 'success' : 'outline'}>
                        {member.two_factor ? '2FA' : 'No 2FA'}
                    </Badge>
                </span>
                {#if member.access}
                    <span class="flex items-center gap-2.5 max-sm:order-last max-sm:basis-full">
                        <span
                            class="w-30 truncate text-[12.5px] text-muted-foreground max-sm:w-auto"
                            title={reach(member.access)}
                            data-testid="member-access"
                        >
                            {reach(member.access)}
                        </span>
                        <Button
                            size="sm"
                            variant="outline"
                            class="h-8"
                            aria-label="Access for {member.name}"
                            onclick={() => share(member)}
                        >
                            Access
                        </Button>
                    </span>
                {/if}
                {#if manageable}
                    <span class="flex gap-3.5 max-sm:gap-0">
                        {#if can.createPasswordLinks}
                            <button
                                type="button"
                                class={rowAction}
                                aria-label="Reset {member.name}'s password"
                                title="Reset {member.name}'s password"
                                onclick={() => reset(member)}
                            >
                                <KeyRound class="size-4" />
                            </button>
                        {/if}
                        <button
                            type="button"
                            class={rowAction}
                            aria-label="Remove {member.name}"
                            title="Remove {member.name}"
                            onclick={() => ask(member)}
                        >
                            <X class="size-4" />
                        </button>
                    </span>
                {/if}
            </li>
        {/each}
    </ul>
    <p class="m-0 px-5.5 py-3 text-[12.5px] text-muted-foreground">
        Admins can provision and delete servers. Developers create their own servers, projects and apps, including
        servers on your cloud accounts, and see only those and what you share with them. Deployers can deploy and roll
        back.
    </p>
</div>

{#if invitations.length > 0}
    <div class="mt-4">
        <InvitationsCard teamId={team.id} {invitations} canManage={can.manageMembers} />
    </div>
{/if}

<div class={cn('mt-4 grid items-stretch gap-4', address.custom_domains && 'grid-cols-2 max-[900px]:grid-cols-1')}>
    <TeamAddressCard slug={team.slug} path={address.path} canUpdate={can.update} />
    {#if address.custom_domains}
        <CustomDomainCard domain={address.domain} canUpdate={can.update} />
    {/if}
</div>

<div class="mt-4">
    <SingleSignOnCard {sso} planNote={billing?.notes.single_sign_on} />
</div>

<div class="mt-4">
    <TerminalsCard root={terminals.root} canChange={terminals.can_change} />
</div>

{#if can.update}
    <div class="mt-4">
        <OffsiteBackupsCard
            {offsite}
            planNote={billing?.notes.offsite_backups}
            hourlyNote={billing?.notes.hourly_backups}
        />
    </div>
{/if}

<Dialog.Root bind:open={inviting}>
    <Dialog.Content>
        <Form
            method="post"
            action={route('teams.members.store', team.id)}
            options={{ preserveScroll: true }}
            onSuccess={() => (inviting = false)}
            resetOnSuccess
        >
            {#snippet children({ errors, processing })}
                <Dialog.Header>
                    <Dialog.Title>Invite someone</Dialog.Title>
                    <Dialog.Description>{inviteHelp} Their role decides what they can change.</Dialog.Description>
                </Dialog.Header>
                <div class="mt-4 flex flex-col gap-3">
                    <div>
                        <Label for="invite-email" class="mb-1.5">Email address</Label>
                        <Input
                            id="invite-email"
                            name="email"
                            type="email"
                            required
                            placeholder="colleague@example.com"
                            aria-invalid={errors.email ? true : undefined}
                        />
                        <FieldError message={errors.email} />
                    </div>
                    <div>
                        <Label for="invite-role" class="mb-1.5">Role</Label>
                        <NativeSelect id="invite-role" name="role" options={assignable} value="member" />
                        <FieldError message={errors.role} />
                    </div>
                    {#if can.shareAccess}
                        <div>
                            <Label for="invite-access" class="mb-1.5">Access</Label>
                            <NativeSelect
                                id="invite-access"
                                name="access"
                                options={ACCESS}
                                value="everything"
                                aria-describedby="invite-access-help"
                            />
                            <p id="invite-access-help" class="mt-1.5 mb-0 text-[12px] text-muted-foreground">
                                You can change this any time from their row.
                            </p>
                            <FieldError message={errors.access} />
                        </div>
                    {/if}
                </div>
                <Dialog.Footer>
                    <Button variant="ghost" type="button" onclick={() => (inviting = false)}>Cancel</Button>
                    <Button type="submit" disabled={processing}>Add to the team</Button>
                </Dialog.Footer>
            {/snippet}
        </Form>
    </Dialog.Content>
</Dialog.Root>

{#if shareable}
    <MemberAccessDialog bind:open={shareOpen} {team} member={sharing} {shareable} />
{/if}

{#if can.createPasswordLinks}
    <PasswordLinkDialog bind:open={resetOpen} teamId={team.id} member={resetting} minutes={passwordLinkMinutes} />
{/if}

<Dialog.Root bind:open={removeOpen}>
    <Dialog.Content>
        <Dialog.Header>
            <Dialog.Title>Remove {removing?.name}?</Dialog.Title>
            <Dialog.Description>
                {#if removing?.deletes_account}
                    The servers, projects and apps they made stay with {team.name}. This is their only team here, so
                    their account is deleted too. If you invite them again, they'll create a new account.
                {:else}
                    They lose access to {team.name} straight away. Their account and anything they deployed stay as they are.
                {/if}
                {#if goesWith(removing)}
                    <span class="mt-2 block">{goesWith(removing)}</span>
                {/if}
            </Dialog.Description>
        </Dialog.Header>
        <Dialog.Footer>
            <Button variant="ghost" onclick={() => (removeOpen = false)}>Keep them</Button>
            <Button variant="destructive" disabled={removingWorking} onclick={remove}>
                {removing?.deletes_account ? 'Remove and delete account' : 'Remove from the team'}
            </Button>
        </Dialog.Footer>
    </Dialog.Content>
</Dialog.Root>

<Dialog.Root bind:open={renaming}>
    <Dialog.Content>
        <form onsubmit={saveTeamName}>
            <Dialog.Header>
                <Dialog.Title>Rename team</Dialog.Title>
                <Dialog.Description>
                    Everyone in the team sees the new name. Its address stays the same.
                </Dialog.Description>
            </Dialog.Header>
            <div class="mt-4">
                <Label for="team-name" class="mb-1.5">Team name</Label>
                <Input
                    id="team-name"
                    bind:value={teamName}
                    oninput={() => (teamNameError = null)}
                    required
                    maxlength={255}
                    autocomplete="off"
                    aria-invalid={teamNameError ? true : undefined}
                />
                <FieldError message={teamNameError} />
            </div>
            <Dialog.Footer>
                <Button variant="ghost" type="button" onclick={() => (renaming = false)}>Cancel</Button>
                <Button type="submit" disabled={renamingWorking}>Save</Button>
            </Dialog.Footer>
        </form>
    </Dialog.Content>
</Dialog.Root>
