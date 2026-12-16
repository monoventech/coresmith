<p>
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset=".github/assets/coresmith-lockup-on-dark.png">
        <img alt="Coresmith" src=".github/assets/coresmith-lockup-on-light.png" width="280">
    </picture>
</p>

<br>

Server management without the complexity. Coresmith sets up your own Linux servers and deploys your apps straight onto them from the browser, without containers.

Apps in PHP, Ruby, Python, Go, Rust, Java, JavaScript and TypeScript, such as Laravel, Rails, Django, Axum, Spring Boot and Next.js, can all share one server with static sites.

- Add a server by running one command on it that gives Coresmith its own SSH key, or create one at a connected cloud provider. Coresmith then provisions it over SSH, hardens it with key-only SSH, fail2ban and a firewall, and checks those protections every hour.
- Connect GitHub or your own Git host and push to deploy. Every deploy builds a new release beside the live one, health-checks it, then switches over in one step, and the previous release stays ready to roll back to.
- Apps can install private packages, such as Laravel Nova or a GitHub Packages scope. Coresmith hands their credentials to installs and builds only, never to the running app.
- HTTPS certificates, domains, environment variables, background processes, cron jobs, and MySQL, PostgreSQL and Redis databases are all set from the browser.
- Bots, workers and AI agents such as an Amp runner or Claude Code run as services, with a user and a home folder of their own and no domain or Git repository.
- Check-in links email you when a machine or a program Coresmith doesn't run stops calling.
- Each app gets its own runtime version, installed side by side on its server. Coresmith looks for new releases every day, offers the newest patch for one app or for every app on a version, and can hold an app on one exact release.
- AI help explains a failed deploy or an app's errors, suggests setup values, writes cron schedules from plain words and drafts a better deploy script. Self-hosted, it uses a model you connect under Settings, AI. On Coresmith Cloud it comes with the Pro and Business plans.
- Move an app to another server with its data, and visitors switch over once the new copy is live.

## Coresmith Cloud

Coresmith Cloud is coming to [app.coresmith.io](https://app.coresmith.io). It runs Coresmith for you, so there's no machine to set up for it and nothing to install, update or back up. Sign up, connect GitHub without creating a GitHub App of your own, add your servers and deploy. Most teams should start there.

## Self-hosting

Self-hosting is for teams who want full control and are happy to run Coresmith themselves, looking after its machine, its updates and its backups. Setup takes four steps.

### What you need

- A server with root access (`sudo`) that runs Ubuntu 22.04, 24.04 or 26.04, Debian 12 or 13, Rocky Linux or AlmaLinux 9 or 10, Fedora 44, or Amazon Linux 2023. On Rocky Linux and AlmaLinux, SELinux can stay on. On Fedora it can too, unless your apps go on the same machine.
- At least 5GB of free disk (10GB or more recommended) and 2GB of RAM or more (it runs with less, slowly).
- Ports 80 and 443 open to your users. The installer opens them. If a firewall is already on, it leaves that firewall's SSH rules as they are; if it turns ufw on itself, it keeps your SSH port open.
- For HTTPS on a name, a domain whose DNS points at the server. Without one Coresmith answers on the server's IP address.
- Apps can go on the machine Coresmith runs on, under Add server, This machine, or on other servers you add.

### 1. Point a domain at the server

To reach Coresmith on a name with HTTPS, point the domain's DNS at the server first: an A record, plus an AAAA record if the server has IPv6. Skip this step to use the server's IP address.

### 2. Run the installer

Import the release key and check its fingerprint:

    curl -fsSL https://raw.githubusercontent.com/monoventech/coresmith/main/resources/release-keys/coresmith-releases.asc | gpg --import
    gpg --fingerprint releases@coresmith.io

The fingerprint must read `10AD 393D 01B6 2CA5 524F  AEAB AF8B BF43 12DD D022`. The same key is in this repository's `resources/release-keys/` folder and at `https://get.coresmith.io/release-key.asc`.

Then download the installer and its signature from the latest release, check the signature, and run it as root:

    curl -fsSLO https://github.com/monoventech/coresmith/releases/latest/download/install.sh
    curl -fsSLO https://github.com/monoventech/coresmith/releases/latest/download/install.sh.asc
    gpg --verify install.sh.asc install.sh
    sudo bash install.sh --domain coresmith.example.com --email you@example.com

Go on only if `gpg --verify` reports a good signature from "Coresmith releases". Leave out `--domain` to use the server's IP address. `curl -fsSL https://get.coresmith.io/install | sudo bash` runs the same installer in one line.

You can give Coresmith a domain later from Settings, General: point the domain, or the server's Tailscale name, at the server, and Coresmith switches over once Caddy has a certificate for it. The old address then sends people to the new one.

The installer adds Caddy, PHP, Redis, Git, SQLite, Node.js, Bun and fail2ban, creates a `coresmith` user, installs the release, configures the firewall and starts the services. It takes these options:

| Option | What it does |
| --- | --- |
| `--domain <domain>` | Domain for Coresmith. Default: the server's IP address. |
| `--email <email>` | Email for Let's Encrypt certificates. |
| `--db <sqlite\|pgsql\|mysql>` | Database driver. Default: `sqlite`. |
| `--db-host`, `--db-port`, `--db-name`, `--db-user`, `--db-password` | Connection details for PostgreSQL or MySQL. |
| `--version <x.y.z>` | Install this release. Default: the release the installer belongs to. |
| `--branch <branch>` | Install a branch instead of a release, for development and CI. |
| `--unattended` | Never prompt; use the defaults. |
| `--verbose` | Show every command's output. |
| `--help` | Print the options and change nothing. |

### 3. Create the owner account

The installer ends with a one-time link, `https://<your address>/install?token=<token>`. Open it to create the owner account. It works once; after the owner exists it is cleared from the server. If you lose it, run this on the server, and open the new link it prints:

    cd /opt/coresmith/app && sudo -u coresmith php artisan coresmith:setup-token --force

### 4. Connect GitHub and add a server

Coresmith's **Finish setup** list walks you through the rest: connect GitHub (Coresmith first creates its own GitHub App, which you confirm on GitHub), add a server, provision it and make your first deploy.

### Running it

    systemctl status caddy coresmith-horizon coresmith-reverb coresmith-scheduler.timer
    tail -f /var/log/coresmith-horizon.log
    cd /opt/coresmith/app && sudo -u coresmith php artisan coresmith:health

| Path | What lives there |
| --- | --- |
| `/opt/coresmith/app` | The release that is serving (a link into `/opt/coresmith/releases`) |
| `/opt/coresmith/shared` | The `.env` and `storage/`, kept across releases |
| `/var/lib/coresmith` | The SQLite database, when you chose SQLite, and update state |
| `/var/log/coresmith-*.log` | Coresmith's service logs |

### Backups

Send your backups to an S3 bucket. A backup kept on the machine it protects is lost with that machine, so the backups Coresmith keeps locally only cover you until S3 is set up.

- **Your apps' databases.** In Settings, Team, **Database backups to S3** takes your bucket, and Coresmith copies every MySQL, PostgreSQL and SQLite database there every night at 02:30, or every hour if you choose. On a database's page Coresmith restores it from any of its backups, in S3 or on its server, and lets you download one. **Back up now** there saves one on the database's own server. An app's SQLite files are backed up when the app keeps them in its `database` or `storage` folder.
- **Coresmith itself.** Every night at 04:00 Coresmith backs up its own database and `.env` to `/opt/coresmith/shared/storage/app/private/backups` on its own machine, keeping the latest 14, and Settings, General, Backups has **Back up now**. **Copy to S3** there sends each one to a bucket as well, without its keys. Keep `APP_KEY` and `CORESMITH_VAULT_KEY` from `/opt/coresmith/shared/.env` in your password manager, because restoring a copy needs both. See [Restore Coresmith on a new machine](https://coresmith.io/docs/self-hosting/backups-and-removal#restore-coresmith-on-a-new-machine).

### Email

Coresmith emails invitations, password resets and alerts once it has a mail server. In Settings, General, **Email** takes the SMTP details from your email provider, sends you a test and saves them if it goes through. `MAIL_*` settings already in `/opt/coresmith/shared/.env` keep working until you save some there.

Until then nothing reaches anyone, so you pass links on yourself. Inviting someone without an account gives you one, and in Settings, Team the key next to a person's name makes one that lets them choose a new password. If you're the only owner and can't sign in, make your own on Coresmith's server:

    cd /opt/coresmith/app && sudo -u coresmith php artisan coresmith:password-link you@example.com

### Updating

Settings, General, **Coresmith updates** shows the version you run and any newer release with its notes. **Update now** builds the new release beside the running one, checks its signature, backs up, migrates, switches over and checks Coresmith is healthy; if any step fails it puts the previous release back on its own. Turn on **Install patch updates automatically** to have patch releases installed at 04:00.

From the shell:

    cd /opt/coresmith/app && sudo -u coresmith php artisan coresmith:update

### Removing Coresmith

An owner can remove Coresmith from Settings, General: Remove Coresmith asks twice, and the second time for Coresmith's address, your password and, if you use two-factor, a code from your authenticator app. Installs set up before 0.7.1 need the installer run once first. From the server itself:

    cd /opt/coresmith/app && sudo php artisan coresmith:uninstall

It asks you to type `uninstall` to confirm, and from there both ways do the same: save the `.env`, the backups and, on SQLite, a copy of the database under `/root`, take Coresmith's key off each server it can reach, and remove its services, files, Caddy site and user. Servers it can't reach are listed with the line to remove. If apps are deployed on the same machine, they keep running and the `coresmith` user stays for them.

## Development

    composer install
    bun install
    php artisan migrate:all --fresh
    composer dev

`composer dev` starts maildev, the Laravel server, the queue listener and Vite. See [CONTRIBUTING.md](CONTRIBUTING.md) for the checks every change passes before it is committed.

## Licence

Elastic License v2 (ELv2). See [LICENSE](LICENSE). You can run Coresmith on your own servers; offering it to others as a hosted service is not allowed.
