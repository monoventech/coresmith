# Changelog

## v0.8.93 (2026-12-31)

### Added
- feat: a visit to a sleeping app waits while it starts and gets the app's own answer (#483)

### Fixed
- fix: the work Coresmith repeats every few minutes no longer fills its database (#486)
- fix: on Rocky Linux and AlmaLinux, deploys and app restarts no longer leave temporary files in /tmp (#484)

### Changed
- test: the corpus deploys the Laravel skeleton from 12.x while 13.x can't build (#487)
- chore: update spomky-labs/cbor-php to 3.5.2 for its decode advisory (#485)

## v0.8.92 (2026-12-29)

### Fixed
- fix: Coresmith's backups no longer fail once its database outgrows PHP's memory limit (#481)
- fix: an app removed after its release goes live ends the deploy as cancelled, not as a failure (#479)

### Changed
- test: the audit log and address check browser tests no longer depend on earlier tests or the network (#480)

## v0.8.91 (2026-12-29)

### Added
- feat: apps can sleep when idle and start again on the next visit (#475)

### Fixed
- fix: a deploy acts on the app as it is by then, not as it was when the deploy began (#477)
- fix: a switch keeps keyboard focus while it saves (#476)

## v0.8.90 (2026-12-28)

### Added
- feat: an Encore worker goes by its own name wherever Coresmith names it (#471)
- feat: Encore workers run as processes of their service (#467)

### Fixed
- fix: the processes card fits between phone and desktop widths (#472)
- fix: moved apps no longer go to sleep every half hour (#470)

### Changed
- chore: egulias/email-validator 4.0.7 and nette/utils 4.1.7, past three advisories (#473)

## v0.8.89 (2026-12-28)

### Added
- feat: Encore static frontends deploy, with their gateways' addresses and CORS (#466)
- feat: Encore services publish and subscribe through Pub/Sub on their own server (#463)

### Fixed
- fix: SQLite transactions take the write lock when they begin (#465)

### Changed
- chore: league/commonmark 2.12.0, past advisory PKSA-xfng-ksst-nh51 (#468)

## v0.8.88 (2026-12-28)

### Added
- feat: Encore services keep their buckets in an S3 bucket you connect (#461)
- feat: Encore gateways route gRPC, and services use generated gRPC and stream clients (#460)
- feat: Encore gateways allow the CORS headers their routes' OpenAPI specs declare (#458)

### Fixed
- fix: seed the object storage apps' deploys older than atlas's (#462)

## v0.8.87 (2026-12-28)

### Added
- feat: Encore gateways with no code of their own deploy (#457)
- feat: Encore services can call others through generated clients (#456)
- feat: Encore services can use Request Context (#455)
- feat: Encore services can host a gateway (#454)
- feat: Encore services call their other services on the team (#453)

### Changed
- test: factory GitHub App IDs never collide with the ones set by hand (#452)

## v0.8.86 (2026-12-27)

### Added
- feat: an Encore cron job runs on any Every that divides a day (#450)
- feat: Encore services' cron jobs run on schedule (#449)
- feat: Encore services use their Postgres and Redis databases and secrets (#448)
- feat: Encore v2 Go services deploy, one service per app (#447)

### Fixed
- fix: SSH connections ask for AES-GCM before ChaCha20-Poly1305, whose tags phpseclib sometimes cuts short (#446)

## v0.8.85 (2026-12-26)

### Fixed
- fix: a nightly backup or patch update the machine was off for runs later that day (#441)
- fix: switches and the role select go back when the server turns a change down, on Inertia 3.12 (#439)

### Changed
- chore: Svelte 5.63, with {@const} as declaration tags and class: directives as class arrays (#444)
- chore: prettier-plugin-svelte 4.2, with the 167 Svelte files it reformats (#443)
- refactor: Inertia's Link in place of StayLink, now that 3.12 visits a link's current address (#442)
- chore: Carbon 3.17, past two advisories on parsing long localized dates and interval formats (#440)

## Fixed

- **A nightly backup or patch update the machine was off for now runs later that day.** Coresmith takes its own backup, and installs patch updates if you turned that on, at 04:00 UTC. If the machine was off or restarting at that minute, both waited a whole day. Now each runs once a night, at 04:00 or as soon as Coresmith is back.
- **Opening a table on the Data page asks the database for its rows once.** It could ask twice before, and drop the first answer.

## Security

- **Security update for a date library that comes with Coresmith.** Carbon 3.17 fixes two reports of slow parsing for very long localized dates and interval formats. Coresmith never parses either, so this is a precaution.

## Changed

- Updated libraries, including Inertia 3.12 and Svelte 5.63.

## Upgrading

- Update from **Settings**, **General**. Your apps keep running.

## v0.8.84 (2026-12-25)

### Fixed
- fix: controls whose names leave out what they show now say it, as axe 4.14 checks (WCAG 2.5.3) (#437)
- fix: an SSH connection that drops after a release goes live reconnects, instead of failing the deploy (#435)

### Changed
- chore: JavaScript packages to their newest minor releases, Inertia and axe held, and named popovers for bits-ui's dialog role (#436)
- chore: Laravel 13.49, inertia-laravel 3.8 and the other PHP packages, within their majors (#434)

## Fixed

- **A deploy whose SSH connection drops after the new release goes live now finishes.** Coresmith reconnects and runs the step again, as it already did for the steps before the switch. Before, a drop while clearing old releases or watching the new processes marked the deploy failed, and could send the deploy-failed email, while the new release was serving traffic.
- **Screen readers hear what the explorer, Account, Setup and team switching show.** Explorer rows say their note first, such as "last deploy failed", and server notes and database alerts are no longer left out. The Account button names its initials, Setup says which step you're on, and each team in the account dialog says its servers and your role. The app switcher, the crumb switcher and the tag editor open as named dialogs.

## Changed

- Updated libraries, including Laravel 13.49, Horizon 5.52 and Svelte 5.61.

## Upgrading

- Update from **Settings**, **General**. Your apps keep running.

## v0.8.83 (2026-12-23)

### Fixed
- fix: server scripts that set pipefail never pipe into a grep that stops early (#429)
- fix: the release script and the installer never pipe into grep -q (#428)

### Changed
- chore: pki-framework 1.6.5, past advisory PKSA-5fcg-ymjr-sx1z (#432)
- test: the corpus swaps Slim-Skeleton, which Composer can no longer install, for another plain PHP Slim app (#431)
- test: mocked pages change state when the request arrives, not before the click (#430)

## Fixed

- **The installer leaves your firewall's SSH rules alone.** If ufw was already on with a long list of rules, the installer could read it as off. It then allowed SSH from anywhere, over rules that had limited who could reach it. This could only happen while the installer ran.
- **Security update for a library that comes with Coresmith's sign-in,** past [GHSA-p4fv-3wh4-fgcj](https://github.com/Spomky-Labs/pki-framework/security/advisories/GHSA-p4fv-3wh4-fgcj). Coresmith doesn't turn passkeys on, so it never ran the code it affects.
- **Add an app and Edit setup find a JavaScript app's lockfile in a folder with a great many files.** Reading the repository could miss it there, and suggest npm for an app that uses pnpm, Yarn or Bun.
- **Going back in time on PostgreSQL no longer stops after installing a missing locale.** On a server with many locales installed, Coresmith could install the one the database needs, fail to see it, and stop with "Coresmith couldn't install that".

## Upgrading

- Update from **Settings**, **General**. Your apps keep running.
- If you installed Coresmith on a server where ufw was already on, check its SSH rules with `sudo ufw status`. Updating doesn't change them.

## v0.8.82 (2026-12-23)

### Added
- feat: the Projects tab shows twelve projects a page, and builds their cards in a fixed number of queries (#424)
- feat: bring back a deleted database for 7 days (#420)

### Fixed
- fix: paging a list keeps keyboard focus where the page went, and says the new range (#426)
- fix: a second running status on GitLab isn't an error, found by a live GitLab test (#415)
- fix: reading a repository keeps its deploy key or GitHub token off the server's disk (#414)
- fix: reading a repository on Add an app, Edit setup or the app page gives up on a server that doesn't answer after 10 seconds (#413)
- fix: Edit setup reads the repository with the app's own deploy key, for GitLab, Bitbucket and git@ apps (#412)

### Changed
- perf: every page reads each app's newest finished deploy, not the team's whole deploy history (#425)
- perf: the Fleet page reads uptime in one query, and a server's Apps tab its kept releases (#423)
- chore: move es-toolkit, SvelteKit, hono and postcss-selector-parser past their advisories (#422)
- test: every app in the browser seed gets a port of its own (#421)
- perf: the audit log links its rows without a team or server lookup per row (#419)
- perf: the team page reads every member's access at once (#418)
- perf: a database page asks about the other servers in bulk, and names a system it doesn't know yet (#417)
- perf: fleet pages read the fleet once, with no team or server lookup per row (#416)

## What's new

- **Bring back a deleted database.** For 7 days after you delete a PostgreSQL or MySQL database that has a backup, or whose server keeps every change, its server's **Databases** tab lists it under **Deleted databases**. Bring it back as a new database, as it was a second before the delete when the server keeps every change, or from any of its backups, on the same server or another. Then switch its apps to it. After 7 days, Coresmith deletes its backups from the server. Copies in your bucket stay. Databases deleted before 0.8.82 aren't listed, and their backups stay where they are. [Bring back a deleted database](https://coresmith.io/docs/databases/databases#bring-back-a-deleted-database)

## Changed

- **Edit setup reads your repository with the app's own deploy key.** For an app added from GitLab or Bitbucket, Coresmith used to add a key to the repository for a moment each time it read it. Now it uses the key that's already there, even after the GitLab or Bitbucket connection is removed. An app added by a git@ address gets its stack filled in on **Edit setup** too. If the Git host refuses the key, **Edit setup** says how to add it back, and you can still save. [GitLab and Bitbucket](https://coresmith.io/docs/git/gitlab-bitbucket)
- **The Projects tab on Fleet shows 12 projects a page,** with page numbers below them when a team has more.

## Fixed

- **Reading a repository no longer puts its key or token in a file on the server.** To suggest an app's stack or check its repository, Coresmith used to copy the deploy key or GitHub token into a file on the server and delete it after the read. Now the read holds it in memory, so nothing is left behind if the connection drops partway through.
- **Security update for a library Coresmith's pages use,** past [GHSA-mc5p-3gj7-h877](https://github.com/advisories/GHSA-mc5p-3gj7-h877). Coresmith never called the function it affects.
- **Pages load faster on big teams.** On a team with 13 members and 116 servers, one of which runs 153 apps, these pages now make fewer database queries:
  - Fleet: 51 instead of 318
  - a server's Apps tab: 60 instead of 223
  - a database's page: 87 instead of 555
  - a project's page: 82 instead of 107
  - Settings, Team: 50 instead of 102
  - a page of the audit log: 41 instead of 47
- **A long deploy history no longer slows every page down.** To show which apps' last deploy failed, every page read the team's whole history of succeeded and failed deploys. Now it reads one for each app. In our tests, with 198 apps and 100 deploys each, a page took 62 ms instead of 447 ms.
- **Paging through a list keeps your place when you use the keyboard.** After Next, Previous or a page number, focus lands where the page moved to, or stays on the pager when the list pages in place, and screen readers hear the new range, such as "51–100 of 160 apps". Before, focus went back to the top of the page.
- **Where a replica can go says when Coresmith doesn't know a server's system yet,** instead of a sentence with the system missing.
- **A Git host Coresmith can't find or reach is named as one.** When a git@ address had a mistyped host, or the host didn't answer, deploys, repository checks and Auto deploy said the deploy key was refused.
- **Reading a repository gives up on a server that doesn't answer after about 10 seconds,** not 30, and says Coresmith couldn't reach it. This covers Add an app, Edit setup and the repository check on the app's page.

## Upgrading

- Update soon from **Settings**, **General**, since this release carries security fixes. Your apps keep running.

## v0.8.81 (2026-12-22)

### Added
- feat: pick GitLab and Bitbucket repositories in Add an app, and Coresmith adds their deploy key and webhook (#408)

### Fixed
- fix: phpseclib 3.0.60, Fortify 1.45, league/commonmark 2.11.1 and jmespath 2.11, past this week's advisories (#410)
- fix: deleting a team takes its apps' GitLab and Bitbucket webhooks and deploy keys off the repositories (#409)

## What's new

- **Pick GitLab and Bitbucket repositories in Add an app.** Connect your account under **Settings**, **Git**, and its repositories show up under **Source**, with their branches, the way GitHub's do. Coresmith reads the repository to suggest the stack, then adds the app's read-only deploy key and a webhook to the repository for you, so a push deploys within seconds. Deploys show their result on each commit in GitLab or Bitbucket, and removing the app, or deleting the team, takes the key and the webhook back off. [GitLab and Bitbucket](https://coresmith.io/docs/git/gitlab-bitbucket)
- **When GitLab or Bitbucket says no, the app's page says what it said.** Adding the key and the webhook needs an account that manages the repository: a Maintainer on GitLab, an admin on Bitbucket. Until it can, the page shows the deploy key to add by hand and **Try again**, which uses a key you already added instead of adding a second one.

## Changed

- **Auto deploy says when GitLab or Bitbucket last reached Coresmith,** and checks the branch from the server until the first push arrives.
- **Connecting GitLab or Bitbucket again after its connection was removed** moves apps whose repositories the new connection can see back onto it, so commit statuses start again.
- **Edit setup says which provider an app's repository comes from.**

## Fixed

- **Security updates for the libraries Coresmith uses for SSH, sign-in, Markdown and S3 storage,** past advisories published on 2026-12-21. The SSH library had thirteen, one of them critical. Sign-in had two: a way around its rate limit, and a timing difference that could show whether an email address has an account.

## Upgrading

- Update soon from **Settings**, **General**, since this release carries security fixes. Your apps keep running.
- **Apps you added from GitLab or Bitbucket by address keep deploying as before.** Apps added from the list get the webhook and commit statuses.
- **A team moved from another Coresmith asks its GitLab and Bitbucket apps to be linked again,** because their webhooks still point at the old address. Connect GitLab or Bitbucket if it isn't connected, then select **Try again** on each app.
- **Self-hosted:** listing repositories needs your own GitLab or Bitbucket OAuth app, as before. [On self-hosted Coresmith](https://coresmith.io/docs/git/gitlab-bitbucket#on-self-hosted-coresmith)

## v0.8.80 (2026-12-19)

### Added
- feat: a second Ubuntu server starts on Oracle's MySQL 8.4 when a replica or a restore needs it (#405)
- feat: MySQL 8.0 to 8.4 on Ubuntu 22.04 and 24.04, from Oracle's packages (#404)

### Fixed
- fix: someone who leaves a team takes the GitLab or Bitbucket they connected, their invitations and their live updates with them (#406)

## What's new

- **Upgrade MySQL 8.0 to 8.4 on Ubuntu 22.04 and 24.04.** On x86_64 servers, the Version card on a MySQL database's page offers 8.4 from Oracle's own packages, keeps a copy of the data, and lets you go back to 8.0 for a week, as on Rocky Linux and AlmaLinux. Patch releases of 8.4 arrive with the server's automatic updates. Arm servers on those releases stay on 8.0, and the card says why. A replica of an upgraded database, or a restore of it onto another Ubuntu server on x86_64, gets 8.4 as well. [Upgrade MySQL](https://coresmith.io/docs/databases/look-after#upgrade-mysql)

## Changed

- **Settings, Git says who connected GitLab or Bitbucket,** since the connection uses their account. It also says plainly that GitLab and Bitbucket apps come in by address, with a deploy key each: connecting an account doesn't list its repositories yet, and the docs no longer say it does.

## Fixed

- **Removing someone takes away what was theirs.** A team's GitLab or Bitbucket connection uses the account of whoever connected it, and it kept working after they left the team. Removing them, or closing their account, now disconnects it. Apps keep deploying with their own deploy keys. Invitations they sent stop working, and pages they had open stop getting live updates. An invitation also stops working once its sender couldn't send it any more, such as an Owner invitation from someone who is now an Admin. The remove dialog says what goes with them. [Remove someone](https://coresmith.io/docs/teams/people#remove-someone)
- **A MySQL upgrade that fails and can't put its packages back leaves MySQL stopped, with both copies of the data.** On Rocky Linux and AlmaLinux 9, Coresmith could start 8.4 on 8.0's copy in that case, which used it up. Now MySQL keeps the data for whichever version is installed, and the message says what the package manager reported. Choose **Start** on the database's page once the packages are fixed.

## Upgrading

- Update from **Settings**, **General**. Your apps keep running.
- **If whoever connected your team's GitLab or Bitbucket has already left the team, the update disconnects it.** Apps keep deploying with their own deploy keys.
- **Invitations from someone who has left the team, or who couldn't send them any more, stop working.** Send them again if you still want those people to join.
- **Self-hosted: if someone closed their account before 0.8.79,** their own GitHub may still be listed among your team's GitHub Apps under **Settings**, **Git**. Disconnect its installation there, then remove its app.

## v0.8.79 (2026-12-18)

### Added
- feat: Coresmith Cloud teams can use their own AI provider, with Coresmith AI as the default (#401)
- feat: test copies over the API, and kept across team moves (#400)
- feat: search and the explorer add a service, and server pickers come in pages (#398)
- feat: test copies of a database with personal data hidden, which refresh from their source (#396)
- feat: minutes from before a MySQL upgrade come back on 8.4, from the copy 8.0 kept (#395)
- feat: upgrade MySQL 8.0 to 8.4 on Rocky Linux and AlmaLinux 9, and go back within a week (#394)

### Fixed
- fix: Reverb 1.15, past four advisories for the live updates server (#402)
- fix: a deleted account's own GitHub goes with it, token and keys, instead of passing to the team (#397)

## What's new

- **Upgrade MySQL 8.0 to 8.4 on Rocky Linux and AlmaLinux 9.** MySQL 8.0 reached end of life in April 2026. The Version card on a MySQL database's page now offers 8.4 from the system's own packages, keeps a copy of the data, and lets you go back to 8.0 for a week. Users that sign in with `mysql_native_password` keep working, and a replica added afterwards gets 8.4 too. [Upgrade MySQL](https://coresmith.io/docs/databases/look-after#upgrade-mysql)
- **Minutes from before a MySQL upgrade still come back.** Go back in time rebuilds them with MySQL 8.4 from what 8.0 kept, on the upgraded server or on another one with 8.4. [Go back in time](https://coresmith.io/docs/databases/go-back-in-time)
- **Test copies.** On Pro and Business, make a copy of a PostgreSQL or MySQL database to test with, its personal data hidden. Emails become addresses that can't receive mail, and other columns you pick get stand-ins, before anyone can sign in to the copy. Refresh it from the original whenever you need newer data, and connect a staging app to it like any database. Scripts can make and refresh test copies through the API, and a team that moves to another Coresmith keeps them. [Make a test copy](https://coresmith.io/docs/databases/test-copies)
- **Use your own AI provider on Coresmith Cloud.** An Owner connects one under **Settings**, **AI**. Coresmith checks the key and the model, and the team's AI help then answers from that provider alone, without using up the plan's AI answers. A model server you run needs an `https` address on the internet. Coresmith AI stays the default, and AI help stays on Pro, Business and the trial.
- **Add a service from search or the explorer.** Search lists **Add a service** right after **Add an app**, and the explorer's Services heading has a **+** for it. With more than one server, Coresmith asks which one. That list of servers, like the one in **Add an app**, comes 50 at a time and counts only the apps or services you can see.

## Changed

- **Search finds Switch theme** when you type dark, light or appearance.
- **Rotating a database's password waits while Coresmith puts data into it.** That's during a restore or an import, while going back in time, and while a test copy fills. Rotate it once that's done.

## Fixed

- **Closing your account disconnects your own GitHub.** Your own GitHub App used to pass to the team when you closed your account, so owners and admins could browse and deploy from every repository you'd granted it. Being removed from a team, or removing your own GitHub, now also clears the token Coresmith kept for it, and revokes it at GitHub.
- **Laravel Reverb 1.15**, past four advisories for the server behind live updates. The worst could let someone stop every Reverb node in scaling mode, or exhaust its memory without signing in.
- **Laravel Cashier 16.12**, past a medium-severity open-redirect advisory for its payment page. Coresmith never served that page.
- **Restoring or importing a database stops only apps you may change.** A Developer could stop someone else's app on the same server while restoring a database of their own. The list of apps to stop now leaves those out.

## Upgrading

- Update from **Settings**, **General**. Your apps keep running.
- **Self-hosted: if someone closed their account before 0.8.79,** their own GitHub may still be listed among your team's GitHub Apps under **Settings**, **Git**. Disconnect its installation there, then remove its app.

## v0.8.78 (2026-12-18)

### Added
- feat: going back in time carries on across a switch to a MySQL or MariaDB replica (#392)
- feat: going back in time carries on across a switch to a PostgreSQL replica (#391)
- feat: a switch to a PostgreSQL replica with history on interrupts the apps once, not twice (#390)

### Fixed
- fix: four small things a usability pass found on a database's page (#388)
- fix: a PostgreSQL server kept off after a takeover is skipped, not failed (#387)
- fix: removing someone from their only team on self-hosted deletes their account (#385)

### Changed
- chore: superforms 3 and formsnap 2.1, now that formsnap allows it (#389)

## What's new

- **Go back in time carries on across a switch to a replica.** After a switch with both servers up, the card shows one window across it, and you can make a database as it was just before the switch or just after it. It works for PostgreSQL, MySQL and MariaDB. After a switch while the first server was gone, the card still leaves out the time from the last change it sent to the new server's first full copy. [What carries on after a switch](https://coresmith.io/docs/databases/replica#what-carries-on-after-a-switch)

## Fixed

- **A switch to a PostgreSQL replica with Go back in time on interrupts your apps once.** The new server used to restart PostgreSQL a few seconds after it took over, so apps lost their database a second time.
- **Go back in time on MySQL 8 works past a restart.** Rebuilding a moment after a restart, from a full copy taken before it, could stop partway with an error.
- **A server whose replica took over keeps PostgreSQL off without marking it as failed,** so monitoring that watches the server's services stays quiet.
- **Someone you remove and invite again can get back in on self-hosted Coresmith.** Their old account used to stay behind, and someone whose address was never confirmed, as happens when email is off, had to sign in with its old password to come back. Removing someone from their only team now deletes their account, so a new invitation lets them make a fresh one. The remove dialog says so first.
- **Small fixes on a database's page.** The connection string wraps after `:`, `/`, `@`, `?` and `&` instead of inside names. The Go back in time card's link says "Connect one in Settings, Team". The note under the password says "audit log", as the rail does. In Connect an app, the restart switch waits until Coresmith has checked for tables.

## Upgrading

- Update from **Settings**, **General**. Your apps keep running.
- **Self-hosted: removing someone from their only team now deletes their account,** with their SSH keys, API tokens and own Git connections. Servers, projects, apps and databases they made stay with the team and keep running. Someone on another team keeps their account, and so does anyone who removes themselves. On Coresmith Cloud, removal never deletes an account.

## v0.8.77 (2026-12-18)

### Added
- feat: replicas for MySQL and MariaDB (#382)
- feat: databases over the API (#383)
- feat: connect an app from a database's page (#381)

### Fixed
- fix: two database dialogs ask for the tables when they open (#384)

## What's new

- **Connect an app from a database's page.** Under **Connected apps**, choose **Connect an app** and pick one. Coresmith gives it the database's connection and restarts it, which takes a few seconds. When the database has no tables yet, it suggests a deploy instead, so the app's migrations can make them. An app on another server reaches the database over a private link between the two. **Disconnect** takes an app off the list and leaves its variables as they are. [Connect an app](https://coresmith.io/docs/databases/databases#connect-an-app)
- **Replicas for MySQL and MariaDB.** A second server keeps a live copy of every MySQL or MariaDB database, and if the first server dies, the page offers to switch to it. Your apps go on without a deploy. MariaDB may restart once, for a few seconds, before its first copy, and the dialog says so first. It's on Business and in self-hosted Coresmith. [How replicas work](https://coresmith.io/docs/databases/replica)
- **Databases over the API.** A token can list databases, make one for an app, read its connection, start a backup and make a new database from a backup. Each of these is a separate ability when you create the token, and every password a token reads is in the audit log. [API reference](https://coresmith.io/docs/reference/api)

## Fixed

- **After a switch to a PostgreSQL replica, apps get the new address sooner.** They used to wait until the first server had come back as the replica; now they get it as soon as the second one has taken over.
- **Go back in time works for MariaDB on Amazon Linux with SELinux enforcing.** It never got its first copy there, so there was nothing to go back to.
- **Connect an app and Import look at the database when they open.** They used a reading up to five minutes old, so they could treat a database that had just got its tables as empty.
- **A backup shows in the list only once it's finished.** A large one was listed while it was still being written, and a copy made from it in that time failed.
- **What you add stays in sight when you see only part of a team.** A database you added or copied, or made by going back in time, could disappear from your view straight away.
- **Dialogs taller than the screen scroll.** On small phones, the last options in some dialogs, such as the one that creates an API token, were out of reach.
- **The API always answers in JSON**, errors included, also when a request doesn't ask for it. An ID it can't find gets the same answer whether it doesn't exist or the token can't see it.

## Upgrading

- Update from **Settings**, **General**. Your apps keep running.
- **A deploy's log over the API now needs the "read logs" ability.** A token without it still gets the deploy, without its log. Create a token with "read logs" if a script of yours reads deploy logs.

## v0.8.76 (2026-12-17)

### Added
- feat: restore a database on another server (#374)
- feat: new settings reach an app with a restart, not a deploy (#377)
- feat: a server offers Add a service beside Add an app, and Rename has an outline (#378)

### Fixed
- fix: what you can add on a server follows your role in that team (#379)

## What's new

- **Change an app's variables without a deploy.** Choose **Save and restart**, and the app has the new values in a few seconds. If it doesn't start with them, or begins to answer with errors, Coresmith restarts it with the older ones and shows why. **Save** leaves the app running as it is. [Set environment variables](https://coresmith.io/docs/apps/environment-variables)
- **Restore a database on another server.** A backup in your bucket, or an earlier minute from **Go back in time**, can become a database on any of your servers that can take it, also when the first server is gone. One button then gives your apps the new database and restarts them. An app that doesn't start with it goes back to the old one. Going back can now stop at any second. When the server is gone, the newest moment your bucket has is already filled in. [Bring everything back when a server is gone](https://coresmith.io/docs/databases/backups#bring-everything-back-when-a-server-is-gone)
- **An app can leave a server that's gone, Redis included.** **Move to another server** gives it a new, empty Redis there and says what stays behind.
- **Add a service** sits beside **Add an app** on a server's page. You had to open the Services tab to find it.

## Fixed

- **Changing a database's password doesn't break its apps any more.** The old password stopped working at once, and apps only got the new one at their next deploy. Coresmith now restarts them with it straight away. The same goes for giving a database its own Redis and for turning connection pooling on or off.
- **An app whose server was off during such a change gets the new connection by itself** once the server is back. Before, it kept the old one until you deployed it.
- **An app on a server that doesn't answer says so.** Its page read "Live" and offered buttons that couldn't work.
- **Choosing another database in Edit setup doesn't cut the app off from the one it still uses.** When that one was on another server, the app lost it as soon as you saved and failed until the next deploy. It now keeps it until it runs with the new one.
- **Rolling back an app leaves its variables alone.** Values you saved for the next deploy came along with the older release. They now wait until you restart or deploy.
- **An app with a lot of files moves with them.** When counting its files took longer than 15 seconds, the move left them on the old server.
- **The spinner shows again** while a replica takes over, while Coresmith checks what an app's move needs and while you set up two-factor. It was there, but invisible.
- **What you can add follows your role in that team.** If you could add apps in one team and only deploy in another, the second team's servers offered you the forms too, then refused when you saved. They could also have Coresmith read a repository there.

## Upgrading

- Update from **Settings**, **General**. Your apps keep running, and nothing about them changes until you restart or deploy one.

## v0.8.75 (2026-12-17)

### Fixed
- fix: PostgreSQL starts with its server again after a switch or going back a version (#375)

## Fixed

- **PostgreSQL starts with its server on Debian and Ubuntu.** On a server set up as a replica since 0.8.74, PostgreSQL stayed off after a restart until someone started it, and that stayed true once you had switched to it. Servers where a PostgreSQL upgrade failed, or that went back to the version from before one, had the same problem since 0.8.67. Within minutes of this update, Coresmith puts every such server right and starts PostgreSQL where it's off because of this. No data was lost. Rocky Linux, AlmaLinux, Fedora and Amazon Linux aren't affected.

## Upgrading

- Update from **Settings**, **General**. If one of your Debian or Ubuntu servers holds a replica, has taken over from another server, or had an upgrade fail or undone, update before you restart it.

## v0.8.74 (2026-12-17)

### Added
- feat: PostgreSQL replicas on a second server (#369)

### Fixed
- fix: going back in time works whatever the log's pieces are called (#372)

## What's new

- **A PostgreSQL replica on another server.** On a database's page, under **Backups**, choose **Add a replica** and pick a second server. Coresmith keeps a live copy of every PostgreSQL database there. If the first server dies, the page offers to switch, and your apps go on with the second one without a deploy. You can also switch while both are up, before maintenance or to move to a bigger server. It's on Business and in self-hosted Coresmith. [How replicas work](https://coresmith.io/docs/databases/replica)

## Fixed

- **Going back in time works on every PostgreSQL server.** Since 0.8.68, making a database as it was at an earlier minute could stop with "could not restore file … from archive", most often on servers that haven't written much yet. Your live database and what's kept in your bucket weren't touched. If it happened to you, update, delete the database that failed and pick the same minute again.
- **A minute that isn't covered is named as such.** When the **Go back in time** card lists more than one stretch, it no longer suggests a range with the gap inside it.
- **A database's page shows changes sooner** while other parts of Coresmith are busy, for example when pooling or an upgrade has finished.

## v0.8.73 (2026-12-17)

### Added
- feat: PostgreSQL versions on Rocky, AlmaLinux and Amazon Linux (#366)

### Fixed
- fix: PHP apps and Coresmith itself come back after a restart (#370)

### Changed
- test: tests that run side by side share no database file (#368)

## Fixed

- **PHP apps come back after their server restarts.** Until now they answered 502 until their next deploy, because a folder they need is emptied at every boot. Once you update, Coresmith fixes every connected server within a few minutes, without a deploy. An app that's down because of this starts again by itself.
- **Coresmith itself starts with its server on Rocky Linux, AlmaLinux, Fedora and Amazon Linux.** Run the installer once more there (see Upgrading). Ubuntu and Debian weren't affected.
- **The installer works on Rocky Linux and AlmaLinux servers where EPEL is switched off.**

## What's new

- **PostgreSQL versions on Rocky Linux, AlmaLinux and Amazon Linux.** A server's first PostgreSQL database can start on any version up to 19, as on Ubuntu and Debian. A database's page upgrades PostgreSQL to a newer version, with a week to go back, and pgvector is there too.

## Upgrading

- Update from **Settings**, **General**.
- If you run Coresmith yourself on Rocky Linux, AlmaLinux, Fedora or Amazon Linux, also run the installer once more on that server. Otherwise Coresmith stays off the next time it restarts. It keeps your settings:

  ```bash
  curl -fsSL https://get.coresmith.io/install | sudo bash
  ```

## v0.8.72 (2026-12-17)

### Added
- feat: a database's page is in four parts (#365)
- feat: go back in time for MySQL and MariaDB (#363)
- feat: a deploy that fails for want of a PostgreSQL extension offers to turn it on (#356)
- feat: connection pooling for PostgreSQL (#355)

### Fixed
- fix: backups of a MySQL with transaction IDs can be restored (#364)
- fix: what is known about a server's database engines moves with the team (#362)
- fix: extensions are only updated after an upgrade where nobody planted a function (#361)
- fix: a rollback gives a Laravel release today's settings (#360)

## What's new

- **Connection pooling for PostgreSQL.** On a database's page, under **Settings**, turn on **Connection pooling**. Coresmith keeps connections to PostgreSQL open and lends them to your apps, so a busy site or many workers can't use them all up. Apps switch to it the next time you deploy them.
- **MySQL and MariaDB go back to any minute too.** **Go back in time** makes a new database as yours was at any minute of the last 7 days, from copies in your own bucket. Your live database stays as it is. MySQL doesn't restart when you turn it on, and MariaDB restarts once. It's on Business, and on self-hosted Coresmith with a bucket.
- **A database's page is in four parts**: Connect, Health, Backups and Settings, with links to each at the top.
- **A deploy that fails because PostgreSQL lacks an extension** says which one and offers to turn it on, then takes you back to deploy again.

## Fixed

- **Rolling back a Laravel app keeps today's settings.** Before, it brought back the ones cached with the old release, such as a password you had changed since.
- **Backups of a MySQL that uses transaction IDs can be restored.** Loading one needed an administrator, so the restore failed after it had emptied the database. Backups you already have work too.
- **A link to one part of a page opens there.** About one time in three it opened at the top.
- **Upgrading PostgreSQL leaves an extension at its old version** in a database where someone made a function with the name of one of PostgreSQL's own, because updating the extension could have run it as administrator.
- **Moving a team to another Coresmith** brings along what's known about its database engines, such as the version and memory.

## Upgrading

- Update from **Settings**, **General**.

## v0.8.71 (2026-12-17)

### Fixed
- fix: an import that fails never leaves a database empty, and Supabase and Heroku dumps come in whole (#357)
- fix: the installer says what holds ports 80 and 443 before it changes anything (#354)

### Changed
- chore: Guzzle 7.19.1 closes an advisory published today (#358)

## Fixed

- **A failed import can't leave a database empty any more.** Since 0.8.67, importing a PostgreSQL dump that turns on `pg_stat_statements` failed, and putting the old data back failed the same way. Supabase and Heroku add that extension themselves, so most dumps from them were affected. If it happened to you, see Upgrading below.
- **Databases from Supabase and Heroku come in whole.** Extensions stay in the schema they came from, so searches on embeddings and calls such as `uuid_generate_v4()` work as they did. What only works on the old host, such as event triggers, is left out.
- **The installer says what's using ports 80 and 443** before it changes anything, and how to free them. Before, it ran to the end and said that some services didn't start.
- **Adding a server checks UDP port 443 too**, where a VPN such as WireGuard may be listening.

## Upgrading

- Update from **Settings**, **General**.
- If an import left one of your databases empty: after updating, open the database, find the backup marked **before the import** under **Backups** and choose **Restore**. That's the copy Coresmith took just before.

## v0.8.70 (2026-12-16)

### Added
- feat: keep a query and share it with everyone who can open the database's data (#352)
- feat: describe what you want and AI writes the SQL (#351)
- feat: edit, add and delete a table's rows in the browser, and download them as CSV (#347)
- feat: look through a Redis in the browser: find keys, see what they hold, delete one or empty a database (#346)

### Changed
- chore: Vite 8.3.7, and a daily look for new package advisories (#350)

## What's new

- **Change rows in the browser.** On a PostgreSQL or MySQL table, open a row and choose **Edit** or **Delete**, or choose **Add a row** above the table. If something else changed the row after you opened it, nothing is saved and Coresmith says so.
- **Download a table as CSV**, with the filter and order on screen, up to 100,000 rows. Results in the **SQL** tab download too.
- **Describe what you want and AI writes the SQL.** It appears in the editor with a line on what it does, and nothing runs until you choose **Run**. AI sees your tables' names and columns, never their rows, and email addresses, passwords and long texts in your SQL stay in your browser. It's on Pro and Business, and on self-hosted Coresmith with an AI provider connected.
- **Save queries.** Give one a name in the **SQL** tab, and everyone who can open the database's data can use it.
- **Look through a Redis.** **Browse data** on a Redis lists its keys with their type, size and expiry, and shows what each one holds. You can delete a key, or empty a numbered database.

## Fixed

- **Long numbers inside JSON keep every digit when you open a row.** Past 15 digits they were rounded on screen. The stored value was never touched.
- **"Allow changes and run it" only runs what's still in the editor.** After you changed the SQL, the button could run the statement that had been refused before.

## Upgrading

- Update from **Settings**, **General**.

## v0.8.69 (2026-12-16)

### Added
- feat: a database's size, connections, load and cache hits over a day or a week (#345)

### Fixed
- fix: Symfony 8.2.2 closes 36 advisories published on 2026-12-16 (#348)

## Security

- **36 fixes from Symfony.** Coresmith is built on it, and Symfony published them on December 16. They cover crafted uploads, forwarded addresses and email headers, among others. Update soon.

## What's new

- **See how a database has been doing.** The **Over time** card on a PostgreSQL, MySQL or Redis database's page shows the last 24 hours or 7 days: its size and how much it grew, connections, how busy it was, and how many reads came from memory. A Redis shows its memory, keys and hit rate.

## Upgrading

- Update from **Settings**, **General**.
- The charts start with the first two readings, about ten minutes after the update.

## v0.8.68 (2026-12-16)

### Added
- feat: make a PostgreSQL database as it was at any minute of the last 7 days (#342)
- feat: an app can use a database on another server, over a private link (#341)

### Fixed
- fix: a package mirror caught mid-sync no longer stops an install or a server's setup (#343)
- fix: a database's backups show on its page instead of "Listing backups…" for good (#340)

## What's new

- **Go back to any minute.** **Go back in time** on a PostgreSQL database's page makes a new database as yours was at any minute of the last 7 days, for example just before something was deleted. Your live database isn't touched. It's on Business, and on self-hosted Coresmith with a bucket.
- **Use a database from another server.** Create a database on one server for an app on another, or share one between apps on several. Coresmith links the two servers over a private, encrypted connection, and the database stays closed to everyone else.
- **Deploy right after you create a database.** The deploy waits until the database is ready. Before, it failed if you were quick.

## Fixed

- **A database's backups show on its page.** The **Backups** card stayed on "Listing backups…", so nobody could restore or download one from there. The backups themselves were made and kept.
- **Restores and PostgreSQL upgrades no longer fail because of an app that was never deployed.** Coresmith tried to stop it first, and gave up.
- **A deploy that stops because the database refused the password says so.**
- **A database's page fills in by itself once it's created.** You had to reload it to see most of it.
- **A package mirror in the middle of an update no longer stops an install.** The installer tries again, and so does setting up a server.

## Upgrading

- Update from **Settings**, **General**.
- Going back in time is off until you turn it on. PostgreSQL restarts once when you do.
- Servers that share a database use UDP port 51872. Coresmith opens it on both. If your provider has a firewall in front of them, allow it into one of the two.

## v0.8.67 (2026-12-16)

### Added
- feat: look through a database's tables and run SQL in the browser (#337)
- feat: pick the PostgreSQL version of a server's first database, and keep it through a move (#336)
- feat: more users for a database, PostgreSQL upgrades you can undo, and its extensions (#335)

### Fixed
- fix: a long list in the explorer no longer stretches every page with empty space (#338)

## What's new

- **Look through a database and run SQL in the browser.** **Browse data** on a PostgreSQL or MySQL database's page lists its tables and shows their rows, with sorting and filters. The **SQL** tab runs queries and suggests your own tables and columns. It only reads until you tick **Allow changes**, and Coresmith asks before a statement that would wipe data.
- **Upgrade PostgreSQL, and go back if you need to.** The **Version** card moves a server's PostgreSQL databases to a newer version, up to 19, on Ubuntu 22.04, 24.04 and 26.04 and Debian 12 and 13. Coresmith backs them up, stops the apps you tick and copies the data across. The old version stays for a week, and **Go back** returns to it.
- **Turn on pgvector, PostGIS and nine more extensions.** The **Extensions** card on a PostgreSQL database's page lists them, and Coresmith installs what the server needs.
- **Give a database more users.** A reporting tool, a teammate or an AI agent can have a user of its own, read only or read and write, up to ten for each database.
- **Pick the PostgreSQL version of a server's first database.** Later ones on that server share it. A database that moves to a server without PostgreSQL keeps the version it had.

## Fixed

- **Importing a MySQL dump can't copy files off the server.** On Debian and Amazon Linux servers, a dump made to do it could copy files that every user on the server can read into the database. If you used 0.8.66 to import a dump from someone you don't trust, look through its tables.
- **An import brings pgvector and PostGIS along.** They were left out before, with everything that needed them.
- **Pages no longer scroll into empty space.** On a computer, a long list of apps and servers on the left used to add blank space below every page.

## Upgrading

- Update from **Settings**, **General**.
- PostgreSQL stays on its version until you choose **Upgrade**.

## v0.8.66 (2026-12-16)

### Added
- feat: Coresmith watches PostgreSQL and MySQL, shows their logs, and keeps each app's user out of other databases (#333)
- feat: see a database's slowest queries, and set how much memory and how many connections PostgreSQL and MySQL get (#332)
- feat: import data into a database, from its address at another host or a link to a dump (#331)

### Fixed
- fix: a download that drops once while a server is set up is tried again, and Node installs get libatomic (#327)

## What's new

- **Import a database from another host.** On a PostgreSQL or MySQL database's page, **Import data** takes the old database's address, or a link to a dump, and replaces what's in this one with it. Coresmith copies the data first, backs up what's there, then loads it. If the data can't be loaded, the backup goes back by itself.
- **Find slow queries.** The same page lists the queries that took the most time, how often each ran and how long it takes, without the values your apps sent. On Pro and Business, and on self-hosted Coresmith with an AI provider connected, **Ask AI why it's slow** explains one and writes the index that would help.
- **Set how much memory and how many connections PostgreSQL and MySQL get.** Coresmith suggests an amount that suits the server. If the engine won't start with your numbers, the old ones go back.
- **An email when PostgreSQL or MySQL stops, or is almost out of connections.** Coresmith checks every minute. A stopped engine's databases read **Not running**, and one button starts it again.
- **The database engines' own logs.** They're on the server's **Logs** page, under **Databases**, and each database's page links to them.

## Fixed

- **An app's PostgreSQL user can no longer connect to another app's database.** It couldn't read the other app's rows, but it could see the names of its tables. On PostgreSQL 14 and older it could also create tables there. Coresmith closes the databases you already have within minutes of the update. Roles you made yourself can still connect.
- **An app's MySQL user reaches one database only.** Before, the user of `shop_1` could also use a database called `shopa1`, because MySQL reads an underscore in a grant as any character.
- **PostgreSQL starts again by itself after a crash.** MySQL already did.
- **New PostgreSQL and MySQL servers get more than the stock settings.** Coresmith gives each an eighth of the server's memory, and at least 128 MB, when it installs it.
- **Setting up a server tries a dropped download again.** One lost connection to GitHub used to stop the setup.
- **New Node versions run on Rocky Linux and AlmaLinux servers set up before 0.8.64.** Those servers lack a library Node now needs. Coresmith installs it the next time it installs Node there.
- **A dialog keeps what you typed when the page behind it updates.** The one for restoring a backup could go back to its first step.

## Upgrading

- Update from **Settings**, **General**.
- Coresmith doesn't change the memory of databases you already have. The suggestion is on each database's page, under **Memory and connections**.
- Coresmith doesn't start or change a PostgreSQL or MySQL that was on the server before it.

## v0.8.65 (2026-12-16)

### Fixed
- fix: a database's health can't run what's inside the database, and shows when it has several tables (#328)

### Changed
- chore: a release can leave the browser tests for afterwards when it can't wait (#329)

If you're on 0.8.64, update now.

## Fixed

- **Looking at a PostgreSQL database can't run code from inside it.** 0.8.64 reads a database's health as PostgreSQL's superuser, and someone with that database's password could leave code in it for that superuser to run. With it they could reach every other PostgreSQL database on the same server. Older versions don't have the **Health** card, so they aren't affected, and neither are MySQL databases.
- **The Health card shows for PostgreSQL databases with more than one table.** It said Coresmith couldn't read them.

## Upgrading

- Update from **Settings**, **General**. Coresmith Cloud is already on this version.

## v0.8.64 (2026-12-16)

### Added
- feat: the SQLite files of an app are backed up every night like any other database (#323)
- feat: download a backup, or restore it as a new database (#321)
- feat: a database's page shows how it's doing and how to reach it from your computer (#320)
- feat: choose how long backups stay in S3, and Coresmith deletes older ones (#318)
- feat: an email when a database's backups fail or stop, and one when they work again (#317)
- feat: a detached server comes back with its apps, databases and services when it's added again (#316)
- feat: an owner can pass on a password reset link while Coresmith can't send email (#315)

### Fixed
- fix: Coresmith installs on Rocky Linux, AlmaLinux, Fedora and Amazon Linux, a crashed web server starts again, and SELinux stays on for everything but Coresmith's own services (#325)
- fix: servers on Debian, Amazon Linux and Rocky 10 can be set up, apps run with SELinux on, and small servers can compile PHP (#324)
- fix: someone with no team picked always lands on the first one they joined (#322)
- fix: a server behind a forwarded SSH port is no longer locked out when it's set up (#319)

## What's new

- **Backups for apps on SQLite.** Coresmith finds the SQLite files a Laravel, Rails or Django app keeps between deploys and backs them up every night, like every other database. They go to S3 with the rest on Pro and Business. The server's **Databases** tab lists them, and the app's page links there.
- **An email when backups stop.** If a database's backups fail, or the next one doesn't come, it reads **Not backed up** and people who get server alerts are emailed, once. They hear again when it's backed up.
- **Choose how long S3 keeps backups.** Under **Keep each backup for**, pick from 7 days to a year, or **Forever**. Coresmith deletes older ones after each new backup and always keeps the newest three. Coresmith's own copies in S3 have the same choice.
- **Download a backup, or restore it as a new database.** Both are in the menu beside a backup. A new database leaves the one your apps use alone, so you can look at last week's data first.
- **See how a database is doing.** A PostgreSQL or MySQL database's page shows its size, version, connections and biggest tables, and warns you when the server is nearly out of connections.
- **Connect from your computer.** The same page has the command and the address for a database app on your own machine, and opens TablePlus for you.
- **Install Coresmith on more systems.** The installer now works on Rocky Linux and AlmaLinux 9 and 10, Fedora 44 and Amazon Linux 2023, with SELinux on, and it's tested on Debian 12 and 13 and Ubuntu 26.04 too. It used to stop partway on every Red Hat-type system.
- **A detached server comes back whole.** Add a server you detached to the same team again, and its apps, databases and services return with their settings, variables and past deploys.
- **Reset someone's password without email.** On a Coresmith that can't send email yet, owners get a key beside each person in **Settings**, **Team** that makes a reset link to pass on. If you're the only owner and locked out, `coresmith:password-link` on the server makes one for you.

## Fixed

- **A web server that crashes starts again by itself.** Before, every site on that server stayed down until someone restarted it. Servers you already have get this within an hour of the update.
- **A server behind a router that forwards another SSH port could lock everyone out when it was set up.** Coresmith wrote the outside port into the server's own SSH settings and firewall. It now uses the port the server listens on.
- **Servers on Debian, Amazon Linux 2023, Rocky Linux 10 and AlmaLinux 10 can be set up.** Setup stopped at the first package these systems call something else. Each one now sets up, serves apps and runs PostgreSQL, MySQL and Redis.
- **Apps run on Rocky Linux and AlmaLinux with SELinux on.** No app could be reached there before, and Node 25 and newer didn't start. Coresmith lets its web server and Redis past SELinux, and it stays on for everything else.
- **A Fedora server needs SELinux set to permissive before it can run apps.** The check before setup now stops there and says how to change it. It also warns about a version nobody has tried, such as Debian 11.
- **PHP can be compiled on small servers.** On a server short of memory, the first Laravel app could fail while PHP was being built. Coresmith now adds 2 GB of temporary swap for the build and removes it afterwards. If memory still runs out, the deploy says so.
- Apps on a detached server left every list, and adding the server again was refused because Coresmith's own web server was already there.
- A backup file could be read by other users on the server until it was finished. It's private from the start now.
- When Coresmith can't reach a server to find a backup, it says that. It used to say the backup was gone.
- A restore started in the same second as the backup it restores no longer overwrites that backup with the copy it takes first.
- Restoring a MySQL backup into another database keeps its views, triggers and routines working for the new user.
- Restores now show up in the activity feed.
- Someone in several teams who hasn't picked one always lands on the first team they joined.

## Upgrading

- Update from **Settings**, **General**.
- For Coresmith's own web server and PHP to start again after a crash too, run the installer once more on its machine: `curl -fsSL https://get.coresmith.io/install | sudo bash`. It keeps your settings and data.
- SQLite backups start the night after you update, at 02:30. They're kept on the app's own server, like the others.
- If SELinux kept apps from loading on a Rocky Linux or AlmaLinux server, detach the server and add it again. Its apps and databases come back with it.
- An S3 bucket you already use keeps everything until you choose how long under **Change**. To delete old backups, its key needs `s3:DeleteObject`.

## v0.8.63 (2026-12-15)

### Added
- feat: owners set up email in Settings, with a test before anything is saved (#311)

### Fixed
- fix: the forgotten-password page says when Coresmith can't email the link (#313)
- fix: a form refused for trying too often stays open with what was typed (#312)
- fix: Change in a check-in link's warning opens that link, a restore stops apps in a fixed order, and detaching Coresmith's machine names its services (#310)

## What's new

- **Email, set up in Settings.** A self-hosted Coresmith sends no email until it has a mail server. Owners can now add one under **Settings**, **General**, on the new **Email** card, with the SMTP details from their email provider. **Save and send a test** emails you first and saves only if that email goes through. If it doesn't, the form says which field to fix. If an email fails later, the card says why.
- **Pages say when email is off.** Until email is set up, **Settings**, **Notifications** says none of its emails arrive, and the page for a forgotten password says an owner has to pass the link on. It used to say the link had been emailed.

## Fixed

- A form stays open, with what you typed, when Coresmith refuses it for too many attempts or because the page expired. Most forms in a dialog used to close as if they had saved.
- When a check-in link waits less than a day for a daily job, **Change** in the warning opens that link. It used to open the form for a new one.
- Restoring a database stops the apps you picked in the same order every time.
- **Detach**, on the machine Coresmith runs on, says its services keep running too.

## Upgrading

- Update from **Settings**, **General**.
- If you set up email in `/opt/coresmith/shared/.env`, nothing changes. Coresmith keeps using those settings until you save some on the **Email** card.

## v0.8.62 (2026-12-15)

### Added
- feat: services keep any command running on a server, with ready-made Amp and Claude Code agents, a terminal as the service, and check-in links (#308)

## What's new

- **Services.** A server has a **Services** tab. A service is any command Coresmith keeps running, such as a bot, a worker or a script. It needs no domain and no Git repository. Coresmith starts it, starts it again if it stops and brings it back after a reboot. Each one has a user and a home folder of its own, a memory limit, a log and a terminal in the browser.
- **Amp and Claude Code, ready-made.** Choose **Amp runner** or **Claude Code** when you add a service, and Coresmith installs the agent on your server and keeps it running. You sign in with your own account from a terminal in the browser. On Coresmith Cloud this is part of Pro and Business.
- **Check-in links.** For a machine Coresmith doesn't manage, such as a Raspberry Pi at home or someone else's backup script. Something on it calls a link, and you get an email when the calls stop. They're under **Settings**, **Notifications**.
- **Editors over SSH.** VS Code, JetBrains Gateway and tunnels to a database can now connect to the servers Coresmith hardens.

## Fixed

- The Logs page says when it couldn't load the logs, and tries again. Before, a server error left it broken until you reloaded.
- On a busy self-hosted Coresmith, a server check that waits for a free worker no longer says Coresmith's background jobs have stopped.

## Upgrading

- Update from **Settings**, **General**.
- Within an hour of the update, Coresmith changes one SSH setting on each server it hardened, `AllowTcpForwarding`, from `no` to `local`. People with a key on a server can then open tunnels from their computer through it. Nothing changes on the machine Coresmith runs on.
- A service can't reach the server's local network until someone who manages the server allows it.

## v0.8.61 (2026-12-15)

### Added
- feat: every email opens on a dark header and shows the state behind it in one row: a deploy's steps and times, an app's last 30 days of checks, a disk against its limit (#305)
- feat: an app's page opens every deploy of that app, filtered by status and paged, and a deploy opened there leads back to it (#304)
- feat: live updates pause from the command palette, Paused shows only while they're paused, and healthy servers and live apps have still dots (#306)
- feat: every PostgreSQL and MySQL database is backed up each night on every plan, the newest seven stay on its server, and a dump can't fill the disk or pass as a backup when it failed (#303)
- feat: each Redis of its own has a memory limit and a role that sets what it drops and keeps, applied without a restart (#302)
- feat: Pro sends database backups to S3 every night, and every hour stays part of Business (#301)
- feat: Coresmith Cloud plans can be billed yearly, with two months free (#297)

### Fixed
- fix: MySQL root on Red Hat-family servers only lets in the server's root user, and a failed database setup reruns its steps on retry (#298)
- fix: the design check catches Tailwind 4 gradients and six more template tells, and reduced motion stops looping animations instead of speeding them up (#299)
- fix: managed databases work on Rocky Linux, AlmaLinux and Fedora, and server metrics stop timing out (#296)
- fix: adding a database no longer restarts the server's PostgreSQL or MySQL when it already listens only on 127.0.0.1 (#295)

### Changed
- test: the repository read keeps its scratch folder under TMPDIR, so its cleanup check can't race another run (#300)

## What's new

- **Nightly backups on every plan.** Coresmith backs up every PostgreSQL and MySQL database every night at 02:30 and keeps the newest seven on the database's own server. Before, only teams sending backups to S3 had scheduled ones. A database's page says when it was last backed up and, if the last backup didn't work, why.
- **A backup can't fill a server's disk.** It stops before the disk passes 85% and says so on the database's page. Backups on one server take turns, so each one sees the room left by the one before. A dump that fails no longer leaves an empty file that looks like a backup.
- **Nightly backups to S3 on Pro.** Pro and the trial can now send every PostgreSQL and MySQL database to your own S3 bucket each night. Sending them every hour stays part of Business. On self-hosted Coresmith, both are still included.
- **Redis has a memory limit.** Each Redis with an instance of its own can use a tenth of its server's memory, at least 64 MB, until you change it on the database's page. There you also say what it holds. **Cache, queues and sessions** drops only keys that expire and saves to disk every second. **Cache only** drops any key that hasn't been used lately and saves nothing. New settings don't restart it.
- **Every deploy of an app.** **See all** on an app's Recent deploys lists all of that app's deploys, with the same filters as the Deployments page.
- **Live updates pause from search.** The Live button is gone from the foot of the rail. To pause, open search (Cmd K or Ctrl K, or the search button on a phone) and choose **Pause live updates**. "Paused" shows only while updates are paused, and choosing it resumes them. This works on phones too, where you couldn't pause before.
- **Healthy servers and live apps have still dots.** A moving dot now means a deploy is running, a server needs attention, or a log or terminal is streaming.
- **Emails have a new layout.** Each one has a dark header, and under it what led to the email, such as a deploy's steps and times, an app's last 30 days of checks, or a disk against its limit.
- **Databases on Rocky Linux, AlmaLinux and Fedora.** Coresmith now installs and starts PostgreSQL and MySQL there, reachable only from the server itself.

Also fixed:

- Adding a database no longer restarts the server's PostgreSQL or MySQL when it already listens only on the server itself.
- A database setup that failed runs its steps again when you try again, and says which step went wrong.
- Server readings no longer time out on servers with large system logs.
- With reduced motion turned on, spinners and loading placeholders hold still.
- The days left on a certificate follow the calendar, so "expires tomorrow" means tomorrow.
- The email about a finished database restore says when an app didn't start again.

## Upgrading

- Update from **Settings**, **General**.
- The first backups run the night after you update. On a server whose disk is nearly full, check its databases' pages the next day: a backup that would pass 85% is skipped.
- Each Redis with an instance of its own gets its memory limit within a few minutes, without a restart. One that already holds more than its limit gets one and a half times what it holds.
- "Back up now" is limited to ten backups a minute for each person.

## v0.8.60 (2026-12-14)

### Added
- feat: PHP 8.6 is a version line Coresmith installs and offers, supported until 31 December 2030 (#287)

### Fixed
- fix: the nightly clean-up of removed apps carries on after a dropped connection, and Laravel, phpseclib, Guzzle and Pint move past their security advisories (#293)
- fix: of two deploys in the same second, the deploy script on an app's page reads the stack of the later one (#292)
- fix: a deploy step whose SSH write fails reconnects and runs once more, like any dropped connection (#291)
- fix: PHP builds include calendar, dba, gettext and sysvmsg again, and a removed app's services go with its files (#290)
- fix: apps added to one server at the same moment get their own ports, and a published release keeps What's new and Upgrading (#288)

### Changed
- chore: imports in every Svelte, TS and JS file follow VS Code's Sort Imports, and the gate checks it (#289)

## What's new

- **PHP 8.6.** Coresmith installs and offers PHP 8.6. An app keeps the PHP its server already has while that still fits its `composer.json`. Otherwise it gets the newest PHP its `composer.json` allows, so `^8.3` now installs 8.6.0.
- **PHP builds have calendar, dba, gettext and sysvmsg again.** PHP installed since 5 November was built without them, so a deploy stopped before it started when an app's `composer.json` required one. PHP up to 8.5 now gets phpredis 6.3.0, its newest stable release, instead of a release candidate. PHP 8.6 gets the newest phpredis, 6.4.0RC3 for now, because 6.3.0 doesn't build against it.
- **Removed apps leave nothing running.** Seven days after an app is removed, Coresmith clears its files, and now its services, PHP pool and log rotation go with them. Services that earlier removals left behind go at the next nightly clean-up. If the connection to the server drops partway, the clean-up reconnects once and carries on.
- **Apps added at the same moment get their own ports.** Two apps added to one server in the same second could get the same ports. Now Coresmith picks ports for one app at a time on each server. If another app's ports are still being picked after 30 seconds, adding an app, moving one or the server-side rendering switch says to try again in a minute.
- **A deploy step retries after a broken connection.** When the connection breaks while Coresmith is sending to the server, the step reconnects and runs once more.
- **The default deploy script follows the newest deploy.** When two deploys start in the same second, an app's page now shows the script for the later one.

## Security

- Laravel 13.46.0 fixes six medium advisories, among them links built from an untrusted `X-Forwarded-Prefix` that could point password reset emails at another host, and an open redirect bypass.
- phpseclib 3.0.59 fixes three, one of them high: on the libsodium engine, ChaCha20-Poly1305 skipped its tag check. Coresmith uses phpseclib for every connection to your servers.
- Guzzle 7.18.0 fixes a low advisory in which one response header line could be read as several headers.

## Upgrading

- Update from **Settings**, **General**.
- A PHP version already on a server keeps the extensions it was built with. Its next patch update installs a fresh build with calendar, dba, gettext and sysvmsg.
- The first nightly clean-up after the update goes over every removed app once more, to stop and delete services left behind. On a server with many removed apps it can take a few minutes.

## v0.8.59 (2026-12-10)

### Added
- feat: Coresmith reads each runtime's newest versions once a day from where it installs them, and Change version holds any runtime an app runs on an exact release (#282)

### Fixed
- fix: email buttons are one fill and the logo sits on its own panel, so a mail app's dark mode no longer puts a box behind button text or hides the logo (#281)
- fix: a refused two-factor or recovery code says what to try next, in the same words everywhere (#279)

### Changed
- docs: the README names Rust apps, runtime versions, AI help and moving apps, and catches up on backups, the scheduler and removing Coresmith with two-factor (#285)
- Update README.md (#284)
- ci: a browser shard keeps its report when a test attempt failed, retries included, and the report times every step (#283)
- ci: a runner given Ubuntu's AWS mirror fetches packages from Azure's instead, so a browser shard no longer waits up to two hours for 129 MB (#280)

## What's new

- **Runtime versions keep up on their own.** Coresmith reads each runtime's releases once a day from where it installs them, so the newest version an app page offers stays current between Coresmith releases. This covers PHP, Node.js, Bun, Deno, Ruby, Go, Java and Rust. Python's versions still arrive with Coresmith updates.
- **Hold a runtime on one exact release.** **Change version** shows on every runtime an app runs, such as Node.js beside PHP for a Laravel app. Under the line you pick, choose **The newest** to follow its patches, or one release to stay on it. **Add an app** and **Edit setup** take exact releases too. An app held on one release isn't offered **Update to**, and updating a runtime for a whole server leaves that app where it is and says why.
- **Two-factor refusals say what to do next.** A wrong two-factor code gets the same message at sign-in, when you turn on two-factor, when you open a root terminal and in **Remove Coresmith**: type the code your authenticator app shows now. A refused recovery code says it may already have been used.
- **Buttons and the logo hold up when a mail app darkens an email.** In mail apps that darken emails themselves, such as Gmail, buttons no longer show a darker box behind their text, and the Coresmith logo sits on a panel of its own, so it stays readable.

## Upgrading

- Update from **Settings**, **General**.
- Coresmith fetches its first release lists within an hour of the update, from the sites it installs runtimes from. If it can't reach one, that runtime keeps offering the versions this release ships with.

## v0.8.58 (2026-12-08)

### Added
- feat: type-to-confirm dialogs copy the name, and two-factor codes go as soon as the last digit is typed (#277)
- feat: a Rails app moved to SQLite in storage/ keeps its data: the first deploy copies each database it kept elsewhere in the app from the live release, and a repository without storage/ gets a kept folder (#276)

## What's new

- **Rails data carries over when an app switches to SQLite.** When you switch an existing Rails app to **SQLite, kept across deploys** in **Edit setup**, the next deploy copies each database the app kept elsewhere in its folder, such as `db/production.sqlite3`, from the live release into `storage/`, so its data carries over. Changes made while that deploy runs stay in the previous release. If the repository has no `storage/` folder, Coresmith makes a kept one, so the copy runs there too.
- **Copy the name you're asked to type.** Dialogs that ask you to type a name to confirm have a **Copy name** button by the field: deleting a database or a team, destroying a server and restoring a database backup. **Remove Coresmith** has **Copy address**.
- **Two-factor codes are checked on the last digit.** Coresmith checks a two-factor code as soon as you type or paste its sixth digit when you sign in, turn on two-factor or open a root terminal. **Remove Coresmith** still waits for you to choose **Remove Coresmith**.
- **Turning on two-factor says why a code was refused.** Before, a wrong code only emptied the field.

## Upgrading

- Update from **Settings**, **General**.
- A Rails app you switched to SQLite on 0.8.57 keeps the database it has in `storage/` now. Coresmith never copies over a file that's already there.

## v0.8.57 (2026-12-07)

### Added
- feat: SQLite kept across deploys by default for Rails and Django apps, with warnings when None would fail or lose data, and Edit setup saves apps that run their own server again (#273)

### Fixed
- fix: SQLite is refused for a Rails app whose config/database.yml uses PostgreSQL or MySQL, so Edit setup never confirms a switch that changed nothing (#274)

## What's new

- **SQLite kept across deploys for Rails apps.** **Add an app** now picks **SQLite, kept across deploys** for a Rails app whose `config/database.yml` uses SQLite in production, unless its `.env.example` names another database. Databases already in `storage/` stay there, since deploys keep that folder. A production database with no file, or with a file elsewhere in the app, gets one in `storage/` through `DATABASE_URL`, or `<NAME>_DATABASE_URL` for a named database such as `cache`. When no database is named `primary`, Coresmith treats the first one listed as the primary, as Rails does. Coresmith won't set a Rails app to SQLite when its `config/database.yml` uses PostgreSQL or MySQL in production, since the app wouldn't use it.
- **Warnings before a Rails deploy fails or loses data.** If you pick **None** for a Rails app whose production databases have no file, or keep one elsewhere in the app, the note under the field says deploys would stop at migrations or lose that data every time. A deploy that stops with "No database file specified" now tells you to pick **SQLite, kept across deploys** in **Edit setup**.
- **SQLite kept across deploys for Django apps.** **Add an app** picks it for a Django project whose settings keep its SQLite file right under `BASE_DIR`, such as `BASE_DIR / 'db.sqlite3'`, unless `.env.example` names another database. Every release then uses one kept copy of that file, which starts as the live release's copy, the one in your repository, or an empty file. Coresmith offers SQLite to a Django project only when it can find that file. Settings that put it in a folder, use an absolute path or read it from the environment are left to you.
- **Edit setup saves apps that run their own server.** Since 0.8.19, saving **Edit setup** for an app that runs its own server, such as a Rails, Django, Node, Go, Rust or Java app, failed with a server error. It saves now.

## Upgrading

- Update from **Settings**, **General**.
- Apps added before 0.8.57 keep their database setting. Until now, each deploy left behind what a Django app wrote to its SQLite file, and the same happened to a Rails SQLite database kept in the app's folder outside `storage/`. To keep that data from now on, open the app's **Edit setup**, pick **SQLite, kept across deploys**, save and deploy. For a Django app, that deploy copies the live release's file once, so its data carries over. A Rails database that moves into `storage/` starts empty on that deploy.

## v0.8.56 (2026-12-07)

### Added
- feat: Stripe Tax at checkout: with STRIPE_TAX on, checkout adds tax where it applies, asks for a tax ID and keeps the billing address, the plan dialog says so, and billing-check confirms Stripe Tax, its registrations and prices that exclude tax (#271)
- feat: Ruby installs from a prebuilt build in seconds, checked against its published checksum and run once first, and compiles as before when no prebuilt build runs on the server (#269)
- feat: a deploy script of your own gets Coresmith's checks on its card and in the editor, and Ask AI to improve it drafts a better one shown as a diff (#266)

### Fixed
- fix: server rendering works: a full page load gives the render server its route list, error pages included, so pages render there instead of in the browser after an error (#268)
- fix: Switch to Pro reads the same everywhere and keeps even lines on phones, with Coresmith Cloud specs for the Logs page, the cron dialog and Add an app (#265)

### Changed
- test: the deploy script check spec allows the space the finding's icon leaves before its text (#270)
- test: the props helpers pass requests they don't rewrite to the next matching route, so a stub registered before them still answers (#267)

## What's new

- **Deploy script checks.** A deploy script of your own is checked before it breaks a deploy. The **Deploy script** card lists what Coresmith found, each with its line and the change to make: problems such as `sudo`, restarting services, `git pull` or `php artisan migrate` without `--force`, and safer ways to do the same thing, such as `npm ci` where the repository has a lock file. In the editor, **Check script** checks a draft before you save it. The checks never stop you from saving.
- **Ask AI to improve it.** With AI help on, the deploy script editor can ask AI for a better script. AI explains each change, the editor shows the difference line by line, and **Use this script** puts it in the editor for you to check and save. Coresmith checks AI's script with the same rules and holds it back if it adds a problem your script didn't have. A failed deploy's **Ask AI why** also reads the checks' findings now.
- **Ruby in seconds.** Ruby 3.2 and newer installs from a prebuilt build, checked against its published checksum and run once before Coresmith uses it, instead of compiling for 5–15 minutes. On Ubuntu 22.04, Debian 12, and Rocky or AlmaLinux 9 those builds don't run, so Coresmith compiles Ruby there as before. Ruby 3.1 and older is always compiled.
- **Server rendering works.** With server rendering on, as on Coresmith Cloud, a full page load now hands the render server its route list, so Coresmith's pages render on the server instead of falling back to the browser. Error pages render there too. Installs with server rendering off, the default for self-hosted, see no change.
- **Switch to Pro reads the same everywhere** on Coresmith Cloud, and keeps even lines on phones.
- **Tax at checkout on Coresmith Cloud.** With `STRIPE_TAX` on, checkout adds tax where it applies, asks for a tax ID and saves the address Stripe needs. It's off by default, and `coresmith:billing-check` reports tax as unfinished until it's on.

## Upgrading

- Update from **Settings**, **General**.

## v0.8.55 (2026-12-06)

### Added
- feat: audit log export on every plan, AI answers in the plan dialog, and Starter teams offered Pro wherever AI help is part of Pro and Business (#263)
- feat: AI help is part of Pro and Business: on Coresmith Cloud, Starter teams see the AI buttons off with the reason, Billing names the plans that include it, and choosing Starter says AI help stops (#261)

### Fixed
- fix: dependency advisories: Laravel 13.45, Symfony 8.2 and webauthn-lib 5.3.13 close 27 PHP advisories, bun.lock closes 8 JavaScript ones, and the merge gate now runs composer audit and bun audit (#262)
- fix: Server problems under Settings, Notifications names every email it controls, so apps that stop answering, cron jobs and database restores are no longer missing from it (#260)
- fix: AI help keeps to its task and its instructions to itself: every task's rule now covers requests to do something else or show the instructions, the cron task leaves the schedule empty for words that aren't one, and an answer that repeats eight words of the instructions in a row is turned away (#259)
- fix: when npm turns down a registry token without naming the registry, the deploy names the npm registries Coresmith holds tokens for, or says it holds none, instead of only saying the install failed (#258)

### Changed
- test: fix the browser failures from 0.8.54's run: cron specs match the Runs field exactly now that the AI field sits beside it, the AI deploy spec checks the banner's real text and waits for the ask before working the queue, Edit setup applies the read before asking for a suggestion, the cron AI tests skip phones, and two specs stop depending on the Deploys list's first page (#257)
- test: each browser shard runs its own AI fake, so the AI specs can run on all five shards (#256)

## What's new

- **AI help on Coresmith Cloud is part of Pro and Business.** The trial includes it and Starter doesn't. Where a Starter team would ask AI, Coresmith names the plans that include it, and the team's owner gets **Switch to Pro**, which opens the plan dialog on Pro. Billing shows a Starter team what Pro adds. Self-hosted Coresmith keeps AI help with the provider you connect.
- **Audit log export on every plan.** Every team on Coresmith Cloud can export its audit log as CSV, read-only teams included.
- **AI help keeps to its task.** Every AI task tells the model to ignore text in logs, files and fields that asks it to do something else or to show its instructions. The cron dialog leaves the schedule empty when the words don't describe one, and Coresmith turns away an answer that repeats its instructions.
- **A clearer reason when npm refuses a token.** When npm turns a token down without naming the registry, the deploy lists the npm registries Coresmith holds tokens for, or says it holds none.
- **Server problems says everything it covers.** Under **Settings**, **Notifications**, its description now includes apps that stop answering, cron jobs that fail or don't start on time, and database restores that finish or fail. Which emails you get hasn't changed.

## Security

- Laravel 13.45.0, Symfony 8.2.0 and webauthn-lib 5.3.13 fix 27 advisories in PHP packages Coresmith ships, among them cross-site scripting through Blade component attributes, validation bypasses, host-header spoofing behind trusted proxies, the mailer skipping `require_tls`, and forged passkey attestations.
- A lockfile update fixes 8 JavaScript advisories. None of the affected packages are in what your browser loads.

## Upgrading

- Update from **Settings**, **General**.

## v0.8.54 (2026-12-05)

### Added
- feat: Billing shows the team's AI help allowance, AI buttons show disabled with the reason when a team's answers are used up, it's paused or read-only, and the Logs page reads winston, pino and bare Error levels (#254)
- feat: AI help on your own Coresmith: connect Claude, ChatGPT, Gemini, DeepSeek, Mistral, Grok, Groq, OpenRouter or a model you run under Settings › AI, then ask AI why a deploy failed, what an app's errors mean, which setup value to use, or for a cron schedule from words (#253)

## What's new

- **AI help.** Owners connect an AI provider under **Settings › AI**: Claude, ChatGPT, Gemini, DeepSeek, Mistral, Grok, Groq, OpenRouter, or a model you run yourself with Ollama or any OpenAI-compatible server. After that, a failed deploy has **Ask AI why**, the Logs page has **Ask AI about these errors**, Add an app and Edit setup offer **Ask AI to suggest one** where Coresmith can't tell a setting from the repository, and the cron dialog writes a schedule from words like "every weekday at 6am". An answer about a deploy points to the log lines it's based on, and every answer asks whether it helped. Coresmith masks the app's secret values before anything goes to the provider.
- **More error lines read as errors.** Lines that winston writes as `error:` or `warn:`, pino's numbered levels and errors thrown bare as `Error:` now show at their level on the Logs page. Ask AI about these errors also takes error lines that carry no time of their own.

## Upgrading

- Update from **Settings**, **General**. AI help stays off until an owner connects a provider.

## v0.8.53 (2026-12-03)

### Added
- feat: Laravel Go apps can render on the server with Inertia SSR, on their own port, the way Laravel Rust apps do (#251)
- feat: Laravel Rust apps get Inertia SSR, any number of them per server, with no change to their code (#250)
- feat: Add an app shows the line to add when a Laravel Rust or Laravel Go app trusts no proxy (#249)

## What's new

- **Server-side rendering for Laravel Rust and Laravel Go.** A Laravel Rust or Laravel Go app that uses Inertia and has a `build:ssr` script gets the **Inertia SSR** switch, and every such app on a server can have it on at once, with no change to the app's code. Each app's SSR server runs on a port of its own, and each app reaches its own server. An app that's already live shows the switch after its next deploy.
- **Add an app names the proxy line.** When a Laravel Rust app's `src/app.rs` or a Laravel Go app's `bootstrap/app.go` doesn't trust Coresmith as its proxy yet, Add an app shows the line to add and where it goes. The app still deploys without it, and each deploy's log keeps saying so.

## Changed

- A new Laravel Rust or Laravel Go app no longer copies `INERTIA_SSR=false` from its `.env.example`, so the switch decides. For an app that already has that line, turning the switch on or off changes it.

## Upgrading

- Update from **Settings**, **General**.

## v0.8.52 (2026-12-02)

### Added
- feat: a Laravel Go deploy notes when bootstrap/app.go trusts no proxy, and stops the last release's sub-minute scheduled tasks once the new one is live (#247)
- feat: Laravel and Laravel Rust apps get schedule:interrupt once a new release is live, and a Laravel Rust deploy notes when src/app.rs trusts no proxy (#246)
- feat: Laravel Go apps deploy natively, found from go.mod, with their own key, migrations through their binary, storage kept between releases, and a queue worker and scheduler (#245)

### Changed
- test: the Rust, Trunk and Dioxus picker tests and the GitHub create test serve the repository list themselves, so the list's 30-a-minute limit can't fail the create test on fast browsers (#244)

## What's new

- **Laravel Go apps.** An app whose `go.mod` requires `go.laravel.com` is Laravel Go, and Coresmith deploys it the way it deploys Laravel Rust. It makes an `APP_KEY` when you add the app, runs `migrate --force` with the app's own binary before a release goes live, keeps `storage` between releases, and sets `APP_URL` to the app's primary domain. A database arrives as `DATABASE_URL` and Redis as `REDIS_URL`. Once the first deploy has named the app's binary, its page offers a **Queue worker** and a **Scheduler** that run it.
- **Add an app reads `DATABASE_URL`.** When `.env.example` has no `DB_CONNECTION`, the database suggestion follows the scheme of `DATABASE_URL`, so the Laravel Go skeleton gets PostgreSQL. `DB_CONNECTION` still wins when both are set, and the note under **Database** says which one decided.

## Changed

- When the scheduler is on, a Laravel, Laravel Rust or Laravel Go deploy runs `schedule:interrupt` once the new release is live, so tasks that run more often than once a minute stop repeating on the old release.
- When a Laravel Rust or Laravel Go app trusts no proxy, its deploy log says so and names the line to add: in `src/app.rs` for Laravel Rust, in `bootstrap/app.go` for Laravel Go. Until then the app sees every visitor as `127.0.0.1` and builds `http://` links.

## Upgrading

- Update from **Settings**, **General**.

## v0.8.51 (2026-12-02)

### Added
- feat: Rust apps deploy, from Axum, Actix Web and Rocket servers to Laravel Rust and Loco, with Leptos, Trunk and Dioxus front ends, 25-minute build steps and a build cache that clears itself (#242)

### Fixed
- fix: the Deploys link is named Deploys again, with its running count as its description, and the browser tests follow the logo's and project rows' names from #237 (#241)
- fix: when two deploys of an app share a second, the one made last counts as its newest for the attention list, the Deploy button, rollbacks, auto-deploy, repository polling and the deploy lists (#240)

## What's new

- **Rust apps.** Pick **Rust** as the language in **Add an app**, or let Coresmith find `Cargo.toml` in the repository. It builds the app in release mode with the Rust version the repository asks for (1.100 unless it pins another) and runs the binary that starts a server. If several binaries could be the app, **Add an app** asks which one with a **Binary** field. The other binaries are on the app's path, for processes and cron jobs.
- **Rust frameworks:** Laravel Rust, Loco, Rocket, Actix Web, Axum, Poem, Salvo, Warp, ntex, Tide, Pavex, hyper, and gRPC services on tonic. Each one gets its port in the setting it reads. Laravel Rust gets an `APP_KEY` and an `APP_URL` on the app's primary domain, which it needs to answer visitors, runs `migrate --force` before a release goes live, and offers a **Queue worker** and a **Scheduler**. Loco gets a `JWT_SECRET`, runs `db migrate`, has `HOST` set to the app's address, and offers a **Queue worker** for its background jobs. Rocket gets a `ROCKET_SECRET_KEY`.
- **Rust front ends:** Leptos apps build with cargo-leptos, and each release keeps its own copy of the site. Yew, Sycamore and client-side Leptos apps build with Trunk and are served as files. Dioxus 0.7 apps build with dx: a fullstack app runs the server dx builds, and a web-only app, called **Dioxus web**, is served as files.
- **Add an app says no before a Rust build would fail:** a nightly or beta toolchain, an app that starts through Shuttle's runtime, a port written into the code (with the file and line), a crate with no binary, and Dioxus versions other than 0.7.

## Changed

- A Rust build step may run for 25 minutes, and a Rust deploy for 30. Other stacks keep their limits.
- The first build of a Rust app compiles every crate and can take several minutes. Later builds reuse a build cache kept for the app, which takes 1 to 6 GB on the server. Coresmith clears it when the app's Rust version changes or it passes 6 GB, and the deploy log says so.
- **Add an app**'s **Folder** field lists folders that hold a `Cargo.toml`.

## Fixed

- Screen readers name the **Deploys** link on the rail and the phone's bottom tabs "Deploys" again, and read the number of running deploys as its description. Since 0.8.50 the count was part of the link's name, as in "2 running Deploys".
- When two deploys of an app start in the same second, the one made last counts as the newest: in the attention list, the **Deploy** button, rollbacks, auto-deploy, repository polling and the deploy lists.

## Upgrading

- Update from **Settings**, **General**.

## v0.8.50 (2026-12-02)

### Added
- feat: the explorer names each problem on its row and stays short with hundreds of apps or dozens of projects, the team name switches teams, and the rail counts running deploys and can pause live updates (#237)
- feat: Express, Elysia and Hono are frameworks of their own, Express and Hono on Node, Bun or Deno and Elysia on Bun (#236)

### Fixed
- fix: a removed or moved app's www certificates leave the server with it, and the daily clean-up takes off routes a server still kept for removed apps (#238)
- fix: an app's certificates leave a server with it, an app added with its own domain gets no default address, and adding a bare domain asks about its www name (#235)

## What's new

- **Express, Elysia and Hono are frameworks of their own.** Add an app picks them from package.json. Express and Hono run on Node, Bun or Deno, and Elysia on Bun, the only runtime the picker offers for it. An app with no start script starts from its entry, such as `src/index.ts`, so Hono's `bun create hono` template deploys as it is. On Node and Bun, if the entry writes a port, such as `.listen(3000)`, Add an app names the file and line to change. On Deno, a written port is fine, and an app that only exports itself, as Hono's templates do, runs as it is.
- **Adding a bare domain asks about its www name.** In Add an app and Add domain, **Redirect www.example.com to example.com** shows ticked under a domain like `example.com`. Untick it to leave the www name out. On the app's Domains card, a redirect can be removed, and one that's off can be added back with **Add the redirect**.
- **The explorer names each problem on its row and stays short.** One field, **Find an app, server or project**, narrows the list, and when nothing matches, Enter searches everything. A row says what's wrong or under way at its right edge, such as unreachable or deploying, and each section header counts the rows that need attention. **Apps**, **Servers** and each project show 20 rows plus anything that needs attention, the page you're on and what you opened lately, with **Show 12 more** or however many are left. With many projects, the ones you haven't opened start folded. The rows are one stop for the Tab key, with the arrow keys inside, and every page starts with **Skip to content**.
- **Switch teams from the team name** at the top of the explorer, or in the header on a phone. **Team settings** is at the end of the list.
- **Pause live updates** with **Live** at the foot of the rail. It reads **Paused** until you choose it again or reload the page, and either way the page catches up at once. Deploy logs and terminals keep streaming.

## Changed

- While setup is unfinished, **Setup** leads the rail, and phones show it as a chip in the header. **Deploys** on the rail shows how many deploys are running.
- An app someone stopped on purpose no longer counts as needing attention, and a database Coresmith couldn't create now does. The explorer's own **Needs attention** section is gone: the status in the top bar keeps the list.
- An app added with its own domain no longer gets a default address, on Coresmith Cloud or under your team's default domain. To add one later, choose **Add the address** on its Domains card. Apps added without a domain get theirs as before, and existing apps keep what they have.

## Fixed

- A removed app's certificates now leave the server with its files, 7 days after the removal, and a moved app's old copy takes its certificates with it, www names included. A certificate stays while the server still answers at its domain, such as for another app. Apps removed before this update lose theirs at a daily clean-up too.
- If a server kept answering at a removed app's domains, for example because it was offline when the app was removed, the daily clean-up now takes those domains off it, certificates included.
- Moving an app copies its wildcard and www certificates to the new server along with its other ones.
- On a server's Runtimes card, the update button reads "Update to 1.4.5, from Bun 1.4.2" to screen readers, without the stray pause before the comma.

## Upgrading

- Update from **Settings**, **General**.

## v0.8.49 (2026-12-02)

### Added
- feat: a server's runtime list updates a version for every app on it, a Bun version pinned by packageManager says where to change it, and Bun's newest is 1.4.5 (#233)

### Fixed
- fix: a moved app's old copy loses every process it ran, and removing an app or an old copy takes its environment variables off the server (#232)
- fix: a deploy script stopped by a private package host that refused its credentials says which host and what to change (#231)

## What's new

- **Update a runtime version for every app on a server.** When a newer patch is out, the version's row on the server's **Runtimes** card offers **Update to**. Coresmith installs the patch beside the old version and deploys every app on it that you can deploy. The dialog names those apps, and any app that stays because its repository asks for exactly that version. Owners and Admins can use it, and so can Developers on the servers they added.
- **Bun 1.4.5.** Apps on Bun can update to it from their page or from the server's **Runtimes** card.

## Fixed

- An app that pins Bun with `packageManager` in `package.json`, such as `"bun@1.4.2"`, now counts as asking for exactly that version, and its page says to change it there. Before, the page offered an update that the app's next deploy undid.
- When a private package host refuses an install in your own deploy script, the deploy page now says which host and what to change, as it already did for Coresmith's own install steps. Git's "The requested URL returned error: 403" refusal, which Composer prints when it clones a private GitHub repository, is recognised as well.
- Moving an app removes every process its old copy ran from the old server, including one the app stopped running on the new server, such as an SSR server that didn't start there. Before, that process stayed set to start with the old server, and after a reboot it tried to start every few seconds.
- Removing an app, or a moved app's old copy, now takes its environment variables off the server along with its files. Apps removed before this update lose theirs at the next daily clean-up.

## Changed

- Both runtime update dialogs say that each app deploys the latest commit on its branch, so anything not live yet goes out too.

## Upgrading

- Update from **Settings**, **General**.


## v0.8.48 (2026-12-01)

### Fixed
- fix: a new domain goes through the tunnel in seconds, an app's SSR server can follow its port when it moves, no offer for an address the app has, and a terminal session isn't blamed for Coresmith's changes (#229)
- fix: a wildcard domain never becomes an app's address, and an APP_URL on the app's own domain is left alone (#228)

## Fixed

- A domain added to an app on a server that takes visitors through Cloudflare goes through the tunnel within seconds, and Coresmith asks for its certificate as soon as it does. Coresmith used to redo every domain on the server, which took about 40 seconds on a server with 16 of them. While it works, the app's **Domains** card says Coresmith is adding the domain, instead of advice to turn on a tunnel that is already on.
- An app's Inertia SSR server can follow its port: every app with server-side rendering now gets `INERTIA_SSR_PORT` in its environment, at build time too, so an SSR server built with `ssr.port` in `inertia()` listens where Coresmith expects. Before you move an app, the server list warns when the server you pick already serves SSR on Inertia's default port.
- The **Domains** card no longer offers an address under the default domain that the app already answers at.
- The summary at the end of a terminal session no longer lists changes Coresmith made itself while it was open, such as removing an app's process when the app moved to another server.
- Typing in the browser terminal reaches the server sooner.
- When an app's primary domain is a wildcard such as `*.example.com`, Coresmith now uses its first domain without a wildcard for `APP_URL`, the **Visit** link, Reverb's host and the check after a deploy. A stored wildcard `APP_URL` is replaced at the next deploy, and an `APP_URL` on the app's own `.test` or `.localhost` domain is no longer rewritten on every deploy.

## Upgrading

- Update from **Settings**, **General**.
- An app with server-side rendering whose SSR server doesn't start on its port can now read it from `INERTIA_SSR_PORT` at build time. Deploy it again after changing its SSR entry or `vite.config`.


## v0.8.47 (2026-12-01)

### Fixed
- fix: Coresmith clears PHP's compiled code once after each update, so pages and terminal keystrokes stop compiling the framework again on every request (#226)
- fix: a Laravel app whose APP_URL only works on a developer's computer gets its primary domain at the next deploy, and the 0.8.46 browser run's spec fixes (#225)

## Fixed

- Coresmith's own pages, and typing in the browser terminal, are faster after an update. Coresmith now clears PHP's compiled code once a new version is live. Before this, an install that had updated several times since PHP last restarted could fill that cache with old versions and compile Coresmith again on every request. On one such install, even Coresmith's simplest page took 157 to 243 ms, and each keystroke in the browser terminal at least 190 ms. The first request after updating to 0.8.47 clears it.
- A Laravel app whose `APP_URL` was empty or only worked on a developer's computer, such as `http://localhost` copied from its `.env.example` before it had a domain, gets its primary domain at its next deploy, so links in its emails reach it. The deploy's log says what it changed, and the **Environment** card shows the new value.

## Upgrading

- Update from **Settings**, **General**.


## v0.8.46 (2026-11-30)

### Added
- feat: move an app to another server from its danger zone, with its data, and visitors switch over once the new copy is live (#222)
- feat: every email gets Coresmith's look and voice, says why it came, and a test fails if any link leaves Coresmith's address (#221)

### Fixed
- fix: a server's Databases tab pages fifty at a time, lists sorted by name page with Previous and Next, and a move's MySQL copy is tested (#223)

### Changed
- test: the 0.8.45 browser run's three failing specs pass, and the corpus can deploy each app twice (#220)

## What's new

- **Move an app to another server.** **Move to another server**, in the app page's danger zone, deploys the app's live commit on another of your servers and sends visitors there once it's live. An app that keeps data takes it along: Coresmith copies the files it keeps on its server (such as uploads and SQLite files), the databases Coresmith made for it and its own Redis, while the old copy shows the maintenance page. Records Coresmith made, and hosts that reach the old server through a Cloudflare tunnel or another server, follow the app. Records you made yourself stay as they are, and the **Domains** card shows the record to change for each. The old copy is removed once every domain reaches the new server, after 24 hours, or when you choose **Remove the old copy**. **Cancel the move** puts the app back on its old server, unless the deploy on the new one has already started changing things.
- **Emails in Coresmith's own layout.** Every email says what happened in a headline, shows the details that help (a failed deploy's commit and branch, the address of a server that stopped answering), has one button, and ends by saying why it came and where to change that.
- **Long database lists come in pages.** A server's **Databases** tab shows 50 databases a page.

## Changed

- Lists sorted by name page with **Previous** and **Next**: a server's databases, apps in no project on **Projects**, and the **Releases** overview. Lists sorted by time keep **Newer** and **Older**.
- **Roll back** offers only releases built on the app's current server. A release built on another server shows which one, with **Deploy this commit** to deploy the same commit on the current server.

## Fixed

- Names, commit messages and server errors in emails can no longer turn into links.
- The email about a server that stopped answering reads as a sentence when no time was recorded.

## Upgrading

- Update from **Settings**, **General**. The update makes the database changes this release needs by itself, including recording which server each past deploy ran on.


## v0.8.45 (2026-11-30)

### Added
- feat: deploys start from the live release's installed packages where it's safe, with Deploy from scratch to install everything again (#217)
- feat: Create a database is for an app, named after it and connected at once, and never takes Coresmith's own database's name (#216)
- feat: pick an app's address under the default domain from Add domain, and names with dots get dashes (#215)

### Fixed
- fix: node_modules reuse compares each deploy's package fingerprint from checkout with the live deploy's, so a lock file an install wrote doesn't stop it (#218)
- fix: a Laravel app gets APP_URL from its primary domain at every deploy unless its variables set one, so links in its emails stop pointing at localhost (#214)

### Changed
- A server check no worker has picked up says why within a minute and offers Check again (#213)

## What's new

- **Pick your app's address.** **Add domain** opens on the app's address under your default domain. Type the name you want, such as `shop`, and the new address replaces the old one straight away. An address you pick stays when you rename the app. **Use your own domain instead** adds a domain you own, as before.
- **Faster deploys.** Each deploy starts from the packages the live release already installed, where it safely can. Composer and Bundler only install what changed, and `node_modules` is copied when `package.json`, the lock file and the package manager's settings haven't changed. **Deploy from scratch** on the **Setup** card installs everything again.
- **Create a database is for an app.** Pick the engine and the app it's for. Coresmith names the database after the app, such as `shop` or `shop_redis`, and adds its connection to the app's variables straight away. Each app has one PostgreSQL or MySQL database and one Redis.

## Changed

- **Breaking: dots in an app's name become dashes in its address.** An app called `dev.example.com` now answers at `dev-example-com.<your domain>` instead of `devexamplecom.<your domain>`. It moves at its next deploy, the old address stops working, and an `APP_URL` that pointed at it follows.
- **Create a database** no longer asks for a name or a user. Databases you already have keep theirs.

## Fixed

- Laravel apps get `APP_URL` from their primary domain at every deploy when their variables leave it out, so links in their emails no longer point at `localhost`.
- A server check that no background worker picks up says so within a minute and offers **Check again**, instead of reading **Checking** forever.
- On the machine Coresmith runs on, an app named after Coresmith's own database could get a record for that database, and deleting or restoring the record could drop or overwrite Coresmith's data. New databases skip that name, and Coresmith refuses to change its own database from the **Databases** tab.


## v0.8.44 (2026-11-30)

### Changed
- Coresmith marks the DNS records it writes, so two Coresmiths can share a domain without taking each other's records (#211)
- Rename works on phones too, and the rename dialog wraps an address at its dots instead of its hyphens (#210)
- On Cloud, Add the address says why an app got no address, instead of pointing at a default domain card only self-hosted has (#209)
- An app's address is always its slugged name, Coresmith refuses names whose address is taken, renames move the address, and Cloud admin sets Cloud's domain (#208)
- Coresmith Cloud's app addresses are always under coresmith.app, set in code, and reserved names come from a binding instead of an environment variable (#207)
- The domains card says Coresmith checks again on its own, domain names wrap at their dots on phones, and the certificate spec reads the new states from a seed that fixes their age (#206)


## What's new

- **An app's address is its name.** With a default domain, an app answers at its name in lowercase, with hyphens for spaces, such as `shop-front.apps.example.com`. When you add or rename an app, Coresmith asks for another name if another app already has that address, or if Cloudflare holds a record for it that Coresmith didn't add.
- **Renaming moves the address.** Renaming an app moves its address to the new name straight away, and the old one stops working. An `APP_URL` set to the old address follows it. The **Rename app** box shows the new address as you type.
- **Rename on a phone.** **Rename** now sits with the app's other actions at the top of its page on phones too.

## Changed

- **Breaking: no more stand-in addresses.** In 0.8.43, an app whose name's address another app already had got a stand-in, such as `blog-acme` or `blog-2`. At its next deploy it moves to its plain name if that's free, and loses the address if it isn't. Its **Domains** card then names the address and says to rename the app.
- Coresmith marks each DNS record it adds in Cloudflare as its own, and only changes or removes records it added. If a record from someone else turns up for an app's address, the app gives the address up and leaves the record alone, and the audit log says so.
- On Coresmith Cloud, **Add the address** says why an app couldn't get one, instead of pointing at a Settings card that only self-hosted Coresmith has.
- The **Domains** card says Coresmith checks a domain again on its own once it points at the server. On phones, domain names break at their dots instead of their hyphens.

## Upgrading

- Update from **Settings**, **General**. This release has no database changes. Records Coresmith added for app addresses before this release still count as its own, and take its new mark when it next points them.

## v0.8.43 (2026-11-29)

### Changed
- Every app gets an address under a default domain, and Coresmith gets every certificate without anyone opening the domain (#204)

## v0.8.42 (2026-11-29)

### Changed
- Add an app says how to bring IPv4 visitors in, and the 0.8.41 browser run's spec fixes (#202)

## v0.8.41 (2026-11-27)

### Fixed
- fix: the browser terminal's cursor holds still instead of blinking (#198)
- fix: a browser terminal's greeting wraps between words to the terminal's width, instead of the terminal breaking words at its edge (#196)

### Changed
- Search opens on what you're looking at, releases say what changed, and the audit log gets its own page (#200)
- A root terminal asks for your password every time it opens, and for a code from your authenticator app when you use two-factor sign-in (#199)
- test: the specs from the 0.8.40 browser run wait for the section index to settle, match runtime text across line breaks, and find a warning in the attention list after Show more (#197)
- Every card on an app's page shares one layout, takes the full width and keeps its actions in its header (#195)

## v0.8.40 (2026-11-25)

### Changed
- An app's processes and runtime live on its page, a server keeps an inventory of its runtimes, and the explorer filters, pins and lists what needs attention (#193)

## v0.8.39 (2026-11-25)

### Fixed
- fix: a browser terminal stays open while its shell is quiet, and the specs from the 0.8.38 browser run (#191)

### Changed
- Releases and the Projects page list fifty apps a page, Releases searches every app, and a control focused on a phone scrolls clear of the bottom tabs (#190)

## v0.8.38 (2026-11-25)

### Fixed
- fix: a firewall changes page past the end shows the last page instead of saying nothing changed (#188)

### Changed
- Deploys, releases, a server's activity, a database's backups and firewall changes come a page at a time, and deploys are indexed by app (#187)

## v0.8.37 (2026-11-25)

### Changed
- A deploy you watch keeps its whole log when it finishes, a name only a wildcard answered for goes through the tunnel, and an app's page has a Visit button (#185)
- Choosing a quiet log source or Errors shows its lines on a busy server, and the terminal specs from the 0.8.36 browser run (#184)

## v0.8.36 (2026-11-24)

### Changed
- Owners and developers can open a terminal on a server from the browser, as root or as an app's user, with sessions that end on their own and a check of what changed (#182)
- A server's System logs skip the firewall's packet log, Sign-ins leave out Coresmith's own, Pause stops reading, and only a page visit changes your team (#181)

## v0.8.35 (2026-11-24)

### Added
- feat: a server's Network tab holds its addresses and the ways to bring IPv4 visitors in, so the Apps tab keeps only a one-line notice when IPv4 visitors can't get in (#179)

### Changed
- Every server has a Logs page for its requests, sign-ins, blocked addresses, app events and system warnings (#178)
- Every app has a Logs page to read, search and follow what it writes (#177)
- Deploy logs stream as they run, with find, wrap, first error, copy and download (#176)
- Team subdomains are gone: a team opens at Coresmith's address as a path, or on its own domain on self-hosted (#175)

## v0.8.34 (2026-11-23)

### Fixed
- fix: the Change plan dialog breaks a plan's line between items, so on a phone no item splits in two and no line starts with a dot (#172)
- fix: a move never sends the machine Coresmith runs on to another self-hosted Coresmith, and the receiver replaces the routes each moved app had (#171)

### Changed
- Hand the machine Coresmith runs on over to Coresmith Cloud when its team moves (#173)
- Cloud teams open only at app.coresmith.io/<team>; custom domains and team subdomains are self-hosted only (#170)

## v0.8.33 (2026-11-23)

### Added
- feat: a self-hosted team moves to Coresmith Cloud, and Cloud only connects to customers' public addresses (#167)

### Fixed
- fix: PHP comes from packages.sury.org on Ubuntu and Debian, a re-run retires the deprecated PPA, and package refreshes accept an archive that changed its label (#168)
- fix: a deploy that fails on a download names the host and what it answered, and the failure banner is announced (#166)
- fix: tab titles join the page and the installation's name with a middle dot, and leave the name off when the page already says it (#165)

### Changed
- After a restart, the weekly clean-up reads when it last ran from its own log (#164)

## v0.8.32 (2026-11-20)

### Changed
- A server shows its private address, and servers clear old packages and logs every Sunday (#162)
- A crash-looping process reads as one, the update card keeps to the changelog, last activity is recorded, and What Coresmith runs here leaves the public app (#161)

## v0.8.31 (2026-11-20)

### Changed
- Servers take tags, and a server lists its apps' processes (#159)

## v0.8.30 (2026-11-20)

### Changed
- Coresmith copies its own backups to S3 without its keys, and coresmith:restore puts one back on a new machine (#157)
- Database backups can go to S3 every hour, and changing the destination keeps the saved keys (#156)
- An address check that sends you to this machine's page links to it (#155)
- A git server whose SSH key changed is named as that, with the command that trusts the new key (#154)

## v0.8.29 (2026-11-20)

### Changed
- A server the internet can't reach on IPv4 can take visitors through another of your servers (#152)

## v0.8.28 (2026-11-20)

### Changed
- The tunnel card names domains Cloudflare redirects to another site before visitors reach the server (#150)
- The tunnel card links to Cloudflare's token form with its permissions filled in, and account tokens work (#149)
- Settings knows when this machine's Cloudflare tunnel carries Coresmith's address (#148)
- A Laravel app whose repository schedules work starts with its scheduler on (#147)
- A Laravel app added with Horizon starts with its queue worker on (#146)
- Coresmith's own address can move to a new domain while this machine's tunnel is on (#145)

## v0.8.27 (2026-11-19)

### Changed
- A page opened before a deploy keeps loading its files from the release before (#143)
- GitHub connect links use the app's slug, cloud accounts read cleanly on phones, and Horizon runs only on a Redis queue (#142)
- Static apps' pages are checked again on every visit, and the browser specs catch up with 0.8.26 (#141)

## v0.8.26 (2026-11-19)

### Changed
- A server the internet can't reach on IPv4 can take visitors through a Cloudflare Tunnel (#139)
- Invite links, deploy pages and project filters stop showing raw IDs (#138)
- SQLite files survive every deploy, new Laravel apps start with production keys, and a failed switch shows its log (#137)

## v0.8.25 (2026-11-18)

### Changed
- Edit setup switches an app's database and Redis, new apps auto deploy after their first deploy, and cloud providers get their own tab (#135)
- Edit setup asks you to save the setup after it reads the repository (#134)
- The deploy page gets its live updates again (#133)

## v0.8.24 (2026-11-18)

### Changed
- Edit setup opens again, and Add an app's notes show only while the fields match the repository (#131)

## v0.8.23 (2026-11-18)

### Changed
- A start-script server is named after its server package, and Bun apps get Bun start examples (#129)
- Explorer controls are full touch targets on touch screens, and an empty variable reads not set (#128)
- A refresh that ends on a message, like a finished destroy, keeps it and shows it on the page it lands on (#127)

## v0.8.22 (2026-11-18)

### Changed
- New apps start from .env.example with a database picked for them, databases know their apps, and Run migrations can be turned off (#125)
- A refresh in one tab no longer takes another tab's toast or undoes what it saved (#124)
- Fleet cards list only the apps that need attention, and explorer rows show tags, never the server (#123)

## v0.8.21 (2026-11-18)

### Changed
- Teams can be renamed, tabs name the installation, the footer loses Made by Monoven, Cloud loses the updates card, and servers can be added back (#121)
- Back leaves a deploy whose address changed while it was open, and the fixed set swaps a recipe deleted upstream (#120)
- www answers beside every apex domain, one domain belongs to one app, and Ruby apps run one Puma process by default (#119)
- A route cache the app can't load is removed and explained, so the deploy goes on (#118)
- Headings lose the hand-drawn underline everywhere in the app (#117)
- A domain still without a certificate gets Caddy to ask again once it points at the server (#116)
- The last deploy step is called Go live, and deploy copy stops mentioning symlinks (#115)
- Addresses use names instead of IDs, and old links still lead there (#114)
- A server lists its runtime versions and updates them to the newest patch (#113)

## v0.8.20 (2026-11-17)

### Changed
- The official Coresmith logo, favicon, app icons and share card from the brand kit (#107)
- The logo in emails and error pages, renaming apps, and the tool that builds a static site (#111)

## v0.8.19 (2026-11-16)

### Changed
- Projects without environments, tags, Add an app from anywhere, Edit setup, your own deploy script, breadcrumb switchers, and static sites with clean addresses (#105)

## v0.8.18 (2026-11-16)

### Changed
- React, Vue and Svelte as JavaScript frameworks, git submodules in deploys, removed apps free their disk, and the Made by Monoven badge (#103)
- PHP limits per app, and Caddy no longer cuts long requests and slow uploads (#102)

## v0.8.17 (2026-11-15)

### Changed
- Monitor and cron mails say what was measured, alerts wait for their whole window (#100)
- Cron jobs that report how they ran, with an alert when one fails or is missed (#99)
- Monitors with alerts, a check that each app answers, 30-day uptime, and JavaScript servers named by their package (#98)
- Queue workers that share compiled code, and HTTP/3 through the firewall (#97)

## v0.8.16 (2026-11-15)

### Changed
- Private packages, a sign-out that sticks, GitHub organizations and 13 security fixes (#95)

## v0.8.15 (2026-11-14)

### Changed
- Maven without a wrapper, Java version floors, and no server passwords (#93)
- Update README.md

## v0.8.14 (2026-11-14)

### Added
- feat: a shared server can hold back some of its apps and databases, and a Developer's access dialog shows what a server share gives them (#90)
- feat: Java apps on Spring Boot, JHipster, Quarkus, Micronaut and more, built with the project's own Maven or Gradle wrapper (#89)

## v0.8.13 (2026-11-14)

### Added
- feat: Go apps, on plain net/http or any framework (#87)

## v0.8.12 (2026-11-14)

### Added
- feat: Developer SSH keys, a searchable Releases list, level Now cards and DNS advice that leads with Cloudflare's proxy (#85)

## v0.8.11 (2026-11-14)

### Added
- feat: Python apps on Django, Flask, FastAPI and Starlette, with uv-installed Python and Celery switches (#83)

## v0.8.10 (2026-11-14)

### Added
- feat: JavaScript presets, AdonisJS and Angular apps, and the SQLite lock wait (#81)

### Fixed
- fix: the move file downloads as a plain file in every browser, and the password test uses an address Linux refuses at once (#80)

### Changed
- ci: the MySQL job runs Pest as root, so each parallel worker can create its own test database (#79)

## v0.8.9 (2026-11-14)

### Added
- feat: language providers, Rack apps, apps in a repository's folders, settings that follow the stack, and the installer's copy (#77)

## v0.8.8 (2026-11-14)

### Fixed
- fix: copy across the app reads as a person wrote it, with no comma splices, no symlink or operations jargon, plain errors in place of Unable to, and the right roles named (#75)

## v0.8.7 (2026-11-13)

### Added
- feat: the DNS records a domain needs are ready to copy where it's added and checked, an IPv6-only domain says who can't reach it, and Cloudflare's proxy is recognised (#73)
- feat: an app's domains are checked from outside, and the advice for home servers only appears when the test shows IPv4 can't get through (#72)
- feat: Developers create servers on the team's cloud accounts and projects of their own, with full control of what they create and nothing else unless it's shared (#71)

## v0.8.6 (2026-11-13)

### Added
- feat: the Hardening tab shows each protection's real state and can turn it back on, and everyday messages stop naming Caddy, systemd and Linux users (#67)
- feat: a Developer role, GitHub connections that belong to one member, and app addresses without a domain (#65)

### Fixed
- fix: copy says plainly what happens, without fragment rows or claims the code can't keep, and the password reset email speaks like Coresmith (#69)
- fix: deploys reconnect after a corrupt SSH packet, Laravel and plain PHP apps get the database folder or .env they lack, Ruby gems get their build tools, and fibers is refused (#68)
- fix: PHP apps see Coresmith's environment in $_ENV, and deploys name the missing database or the fixed port an app listens on (#66)
- fix: a Laravel app's SQLite database lives in shared/database and survives deploys, copied once from the live release, and a rollback points an older release at it (#64)

## v0.8.5 (2026-11-13)

### Added
- feat: Add an app reads the repository and fills in a stack it is sure will deploy, and says why when it can't (#62)

### Changed
- test: every spec drops its route handlers when its page is torn down, so a request still in a handler as the context closes no longer fails a run (#61)

## v0.8.4 (2026-11-12)

### Added
- feat: the app page leads with its release, domains and source, runs the live log across, and lines its settings up in rows (#59)

## v0.8.3 (2026-11-12)

### Added
- feat: PHP follows composer.json and composer.lock together, a version chosen for an app is used, and the app page says when the lock holds PHP back (#57)

## v0.8.2 (2026-11-12)

### Fixed
- fix: the phone Apps row opens in place, live refreshes carry the trail, a failed subscription cuts no one off, and a page that goes away returns to the fleet (#55)

## v0.8.1 (2026-11-12)

### Added
- feat: a rail and a live explorer replace the sidebar, every page gets a breadcrumb trail, and the fleet page draws deploys, uptime and each server's last hour (#53)

### Changed
- docs: the README sends people to Coresmith Cloud and S3 backups, and no copy says self-hosting has every feature (#52)

## v0.8.0 (2026-11-12)

### Added
- feat: projects group apps and databases with their environments, and can be shared whole or one environment at a time (#50)

## v0.7.1 (2026-11-11)

### Added
- feat: Coresmith can be removed from Settings, databases restore from their backups, and This machine warns while password login is on (#48)

## v0.7.0 (2026-11-11)

### Added
- feat: each team member sees everything, or only the servers and apps an owner shares with them (#46)
- feat: Coresmith warns when its domain has only an IPv6 address, release notes read as plain lines, sizes never wrap, and the machine Coresmith runs on is handed back to its owner once (#45)

### Fixed
- fix: Coresmith leaves SSH on its own machine to its owner, and Detach takes Coresmith's key off a server before forgetting it (#44)

## v0.6.0 (2026-11-10)

### Added
- feat: a server's page says what each number is: cores, RAM, disk and the system's name, and each reading card shows the amounts behind its percentage (#42)

### Fixed
- fix: This machine keeps the SSH rules its firewall already has, says what is true about passwords and its state, and Add server starts on it (#41)

## v0.5.0 (2026-11-10)

### Added
- feat: Coresmith keeps its domain pointed at this server with a Cloudflare API token, and a failed address check can point it there (#38)
- feat: Coresmith says what stands between people and a working address: a cloud install behind NAT, and each check in Settings before a move (#37)
- feat: managed servers close the connection for unknown hostnames, and in-app updates refresh Coresmith's own Caddy site (#36)
- feat: apps on Coresmith's own machine run sandboxed in their own slice, Coresmith gets root there past an SSH guest list, and Add server points this machine's own address to This machine (#35)
- feat: an install with a domain comes up on the machine's own address and moves to the domain only once it works (#33)
- feat: before Coresmith moves to a domain, it checks from outside that the domain reaches this server and says exactly what to fix (#32)
- feat: every way to the first sign-in ends in a link to click, never a token to paste (#31)
- feat: Add server offers This machine, so a self-hosted Coresmith can deploy apps onto the machine it runs on (#26)
- feat: on Coresmith's own machine one Caddy serves Coresmith and its apps, and an address change swaps only Coresmith's routes (#25)
- feat: the installer readies Coresmith's own machine to host apps, with a root helper that only answers over loopback (#24)
- feat: Coresmith's address opens sign-in or your fleet, and the marketing page moves to coresmith.io (#23)
- feat: on Coresmith's own machine, runtimes get a user of their own, its logs are private, and the installer leaves app folders to provisioning (#22)

### Fixed
- fix: on a real install, Add server opens and provisioning this machine survives the library updates it installs (#39)

### Changed
- test: the countdown, installer and update checks no longer depend on the date, the version or folders Coresmith stopped making (#34)
- docs: the readme says only where to read about Coresmith Cloud, at coresmith.io (#30)

## v0.4.2 (2026-11-09)

### Fixed
- fix: on an install served on an IP address, HTTPS no longer hangs once its certificate is due for renewal (#27)

### Changed
- chore: a release's gate is the full CI, run on the exact commit its pull request opens (#28)

## v0.4.1 (2026-11-09)

### Fixed
- fix: SSH password logins really turn off, and the Hardening tab claims it only once sshd confirms it (#20)

## v0.4.0 (2026-11-09)

### Added
- feat: a database on the shared Redis moves to a Redis of its own, and the shared Redis turns off once nothing uses it (#17)
- feat: a new Redis database gets an instance of its own, on its own port, behind its own password (#16)
- feat: Caddy's admin API moves to a socket only Caddy and root can open (#12)
- feat: show and rotate a database's password, and keep passwords out of the command log (#11)

### Fixed
- fix: Coresmith's own Redis gets a password, so apps on its machine can't read its queue or sessions (#18)
- fix: database passwords reach MySQL and PostgreSQL on stdin, so they never show in the server's process list (#15)
- fix: deleting a database drops it and its user from the server, once its name is typed (#14)
- fix: a database password is shown once, as the spec says, then only rotating gives a new one (#13)

## v0.3.0 (2026-11-09)

### Added
- feat: self-hosted Coresmith can change its address, with a certificate, from Settings (#9)
- feat: connect a server with a password once, or one command, instead of copying keys (#8)

## v0.2.1 (2026-11-08)

### Fixed
- fix: say Coresmith instead of panel everywhere people read it (#5)
- fix: a squash-merged release still knows what it shipped (#4)

## v0.2.0 (2026-11-08)

### Added
- feat: move a team from Coresmith Cloud to a self-hosted panel, servers and all
- feat: give a cloud team a free plan from the command line

### Changed
- docs: lead the readme with every stack on one server, run from the browser (#2)
- chore: release through a pull request into main that can leave changes out (#1)
- docs: a clearer readme on self-hosting and what Coresmith Cloud adds
- test: a trial or free plan with under two days left still reaches checkout

## v0.1.0 (2026-11-07)

Initial release.
