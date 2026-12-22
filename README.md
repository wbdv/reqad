<img src="src/public_html/images/reqad.svg" width="200" alt="Reqad logo" />

# Reqad - open-source hosting control panel for Rocky Linux and AlmaLinux

[![License](https://img.shields.io/badge/license-GPL--3.0-blue)](LICENSE)
[![Platform](https://img.shields.io/badge/platform-EL%208%20%C2%B7%209-2ea043)](https://www.reqad.com/)
[![Version](https://img.shields.io/badge/version-1.0.53-blue)](https://www.reqad.com/)

Reqad is a free, self-hosted control panel for Rocky Linux, AlmaLinux and RHEL 8 / 9.
From one dashboard you manage hosting accounts, websites, email, DNS, SSL certificates,
WordPress, databases and backups on your own server, with no license fees.

It is built for one administrator running their own sites or their clients' sites on a
VPS or dedicated server. It runs on the standard stack - nginx or Apache, PHP-FPM,
MariaDB, Exim and Dovecot - and keeps its configuration in the usual places, so the
server stays a normal server you can still manage by hand.

![Reqad screenshot](screenshot.jpg)

- **Website and docs:** [reqad.com](https://www.reqad.com/)
- **Live demo:** [reqad.com/demo](https://reqad.com/demo)
- **Install:** [Installation](#installation)
- **Security:** [Security design](#security-design) and [SECURITY.md](SECURITY.md)

## Why Reqad

We have run web hosting since 2002 and built Reqad as the panel we wanted for our own
servers: light, on the standard Enterprise Linux stack, free of per-account license fees,
and easy to move existing sites to. It runs our production servers today.

## Features

Everything below is in the open-source version, with no limits on accounts, domains,
mailboxes or databases. Some of it is off by default and is turned on in the panel.

### Sites and PHP

- **Hosting accounts** with addon domains, subdomains and aliases
- **Web server:** nginx with PHP-FPM, or Apache with mod_php
- **Several PHP versions** side by side, chosen per site, with a `php.ini` settings
  editor, OPcache and APCu
- **SSL/TLS:** Let's Encrypt certificates for every site and for the panel, renewed
  automatically, including wildcards through DNS validation. HTTP/3 on EL9 is optional.
- **Git deployments** with webhooks, and **Node.js and Python apps** run as systemd
  services behind nginx (off by default)
- **App installer:** Joomla, Drupal, Nextcloud, OpenCart and PrestaShop. Packages are
  checked against their checksums, and updates back up the files and database first and
  put them back when the site breaks.

### WordPress toolkit

![Reqad WordPress toolkit](wp-toolkit.jpg)

Each WordPress site gets its own management page:

- **Install and discover** - one-click install with the database created automatically.
  A rescan finds existing installs, including ones in subfolders.
- **One-click login** - opens wp-admin straight from the panel.
- **Updates** - core, plugins and themes, with a database export before each update.
- **Performance** - nginx page cache, a real system cron in place of WP-Cron, a
  search-engine indexing switch, and a maintenance mode that returns HTTP 503 so search
  engines come back later.
- **Security hardening** - per-site switches with recommended defaults:
  - **Web server rules:** block `xmlrpc.php`, `wp-config.php`, sensitive files and author
    scans; forbid PHP in `wp-includes`, uploads and cache directories; add security
    headers; block aggressive crawlers; allow logins only from listed IPs.
  - **WordPress settings:** hide the WordPress version, disable dashboard file editing,
    turn off pingbacks, move the login to a custom URL.
  - **Files:** regenerate the security keys and restrict file permissions.
- **Screenshot and PageSpeed** - a site screenshot plus Google PageSpeed scores.

The page cache comes with the companion plugin
[**Reqad Cache Purger**](https://github.com/wbdv/reqad-cache-purger), which clears the
cache when content changes and adds a purge button, a cache warmer and a self-test.

### Email

- **Mail server:** Exim, Dovecot, SpamAssassin and ClamAV, with Roundcube webmail on
  its own port (2096)
- **SPF, DKIM, DMARC and SRS**, with checks that show which DNS records are missing
- **Forwarders, autoresponders and filters**; spam learning from moving mail into or out
  of the Spam folder
- **Sending limits and stolen-password detection:** a mailbox that suddenly sends from
  many networks is held and the administrator is alerted
- **Mailing lists** with web pages and archives, and import of Mailman 2 lists
  (off by default)

### DNS

- **DNS providers:** your own PowerDNS, another server's PowerDNS, Cloudflare or a
  cPanel® server
- **Zone editor** with zone checks, typing hints and zone file import / export
- **DNS cluster:** this server's PowerDNS as primary, with plain PowerDNS secondaries
  (off by default)

### Databases, files and backups

- **MariaDB / MySQL** with phpMyAdmin, and background import of large dumps
- **File manager** with an editor, bulk operations, permissions and archives
- **Backups:** nightly backups to your own backup server over SSH, and local backups.
  Restore a whole account, its files, one database or its mail.

### Monitoring

- **Visitor and bandwidth stats** counted from the web server logs, with no tracking
  script in the sites
- **Resource usage** per account: CPU, memory, PHP workers and database work
- **Health checks** on the dashboard for certificates, mail, DNS, backups and services
- **Shell activity log** of the commands hosting accounts run (off by default)

### Server administration

- **Browser terminal, cron jobs, SSH keys and services** in the panel
- **REST API**, an **MCP server for AI assistants** over SSH, and the `reqad` command
  line (API and MCP are off by default)
- **Two-factor authentication and passkeys** for the panel
- **Migration:** a transfer wizard for accounts on a cPanel® / WHM® server, transfers
  from another Reqad server, and a copy of server settings to a new server. The transfer
  wizard is off by default: see [Migrate from cPanel](https://www.reqad.com/migrate-from-cpanel)
  for how to turn it on.

## Security design

A control panel holds the keys to the whole server, so here is how Reqad is put
together. The full version, and how to report a problem, are in [SECURITY.md](SECURITY.md).

- **The panel on port 2087 is for the server's administrator.** It runs in its own nginx
  and PHP-FPM processes, separate from the hosted sites, and its actions run as root. It
  is protected with two-factor codes or passkeys, a second password check before
  sensitive changes, login blocking after failed attempts, emails about logins from new
  devices, and an optional allow-list of IP addresses in the firewall.
- **Work inside an account runs as that account.** The file manager, WordPress commands,
  app installs, Git builds and cron jobs run with the account's own user and
  permissions, never as root inside a home folder.
- **Untrusted input gets the least access it needs.** For example, an imported SQL dump
  runs with a temporary MySQL login that can reach only that one database.
- **Optional features are off until you turn them on:** the REST API, MCP, deployments
  and apps, mailing lists, the DNS cluster and the shell activity log.

## Requirements

- **OS:** Rocky Linux, AlmaLinux or RHEL 8 / 9 - a fresh, clean install
- **Architecture:** x86_64
- **Memory:** 1 GB RAM minimum, 2 GB or more recommended
- **Access:** root over SSH
- **Hostname:** a fully qualified name (e.g. `srv1.example.com`) with a DNS A record
  pointing to the server - see [Step 1](#step-1---hostname-and-reverse-dns)

**Stack it manages:** Nginx / Apache · MariaDB · Exim / Dovecot · PHP / Roundcube ·
PowerDNS / Cloudflare · Let's Encrypt · WordPress · Monit · CSF firewall.

## Installation

Installing takes two steps:

1. [Set the hostname and reverse DNS](#step-1---hostname-and-reverse-dns)
2. [Run the installer](#step-2---install)

No account or registration is needed.

### Step 1 - Hostname and reverse DNS

Set the server's hostname before you install. Reqad needs a fully qualified name that
resolves in public DNS to the server's IP address: the panel is reached at that name and
its Let's Encrypt certificate is made for it. `localhost`, single words like `myvps` and
local-only names (`.local`, `.localdomain`) can't be used.

```bash
hostnamectl set-hostname srv1.example.com
host srv1.example.com     # must show the server's public IP
host 203.0.113.10         # reverse DNS of the IP - should show srv1.example.com
```

- **A record:** create it at your DNS provider, `srv1.example.com` → the server's IP.
- **Reverse DNS (PTR):** set it in your hosting provider's control panel, to the same
  name. If the hostname can't be used, the installer takes the reverse DNS name instead,
  as long as that name passes the same check. If you install the mail stack, a matching
  PTR also helps your mail get delivered, since many mail servers check it.

If the hostname doesn't pass, the installer stops at the start, before installing Reqad,
and tells you what to fix. Behind NAT the name may point to a public address the server
doesn't see itself: the installer only warns about that, and the certificate for the name
works as long as ports 80 and 443 on that address reach the server.

### Step 2 - Install

Run one command as root on a fresh EL8 or EL9 server - the same command for both, it
detects which one you are on:

```bash
bash <(curl -sSL https://repo.reqad.net/install.sh)
```

It checks the server, then opens a terminal UI to choose the web server, PHP version,
whether to install the mail stack, the SSH port and the timezone:

```
┌──────────────────────────────────────────────────────────┐
│ Rocky Linux 9.4 (Blue Onyx) · x86_64                     │
│ srv1.example.com   203.0.113.10   4 vCPU   7.8G RAM      │
├──────────────────────────────────────────────────────────┤
│ ▸ Web server    [ nginx + php-fpm ] [ apache + mod_php ] │
│   PHP version   [ 7.4 ] [ 8.2 ] [ 8.3 ] [ 8.4 ] [ 8.5 ]  │
│   Email stack   [ no ] [ yes ]                           │
│   SSH port      22                                       │
│   Timezone      Europe/Bucharest                         │
├──────────────────────────────────────────────────────────┤
│                    Start installation                    │
└──────────────────────────────────────────────────────────┘
  ↑↓ move · ←→ change · ⏎ select · q quit
```

Pick **Start installation** and it sets up the web stack, MariaDB, SSL and - if you asked
for it - the mail stack. A log of the run is kept at
`/var/tmp/reqad-install/install_reqad.log`.

If the installation finishes but `https://your-server:2087/` does not open, your provider
may filter the port in a firewall of its own (the UpCloud free trial does, for example):
see [the provider's firewall](https://www.reqad.com/docs/installation#provider-firewall).

### Unattended

Pass any option and the UI is skipped, using the defaults for anything you leave out:

```bash
bash <(curl -sSL https://repo.reqad.net/install.sh) \
  --template nginx_php-fpm \
  --php 8.4 \
  --email \
  --ssh-port 1922 \
  --timezone 'Europe/Bucharest'
```

| Option | Default | What it does |
| --- | --- | --- |
| `--template` | `nginx_php-fpm` | Web server stack: `nginx_php-fpm` or `apache_modphp` |
| `--php` | `8.3` | PHP version: `7.4`, `8.2`, `8.3`, `8.4` or `8.5` |
| `--email` / `--no-email` | *off* | Install Exim, Dovecot and Roundcube |
| `--ssh-port` | `22` | Moves SSH to another port; turns off password logins once root has an SSH key |
| `--timezone` | *server's current* | Sets the server clock, e.g. `Europe/Bucharest` |
| `--skip-update` | — | Skips the initial system update and package install |
| `-y`, `--yes` | — | Runs with every default, no UI |
| `--dry-run` | — | Prints what would be installed and changes nothing |
| `--help` | — | Lists every option |

> **Note.** The installer does not read environment variables. The older
> `install-el8.sh` / `install-el9.sh` scripts, and the `SSH_PORT` / `TIMEZONE` /
> `TEMPLATE` / `PHP_VERSION` / `WITH_EMAIL` variables they used, are replaced by the
> single `install.sh` and the options above.

### Updates

Reqad is installed as RPM packages, so it updates with the rest of the system:

```bash
dnf update
```

## Premium

The open-source version has everything you need to host your own sites. Premium is a set
of add-ons for running a hosting business, installed on the same server with `dnf`, so
there is nothing to reinstall or move. It is a subscription per server and is not part
of this repository.

- **Account Panel** (port 2083) - a control panel for each customer: WordPress Toolkit
  with staging copies you can push back to the live site and automatic updates that roll
  back plugins and themes when the home page breaks, email, files, databases, domains and
  SSL, backups, metrics and an optional AI assistant that asks before every change
- **Webmail Home** (port 2096) - mailbox owners set their own password, forwarding,
  autoresponder and filters
- **Hosting Pro** - hosting packages with limits, disk and mailbox quotas, monthly
  bandwidth limits, account suspension, own IP addresses and Apache behind nginx
- **Resellers** - a reseller panel (port 2085) with limits per reseller, their own
  packages, name servers and brand
- **ModSecurity** - web application firewall with the OWASP Core Rule Set, per account
- **FTP server** - Pure-FTPd with TLS and per-account FTP users
- **Full server transfer** - move accounts from cPanel® / WHM® servers over SSH, with
  all their data
- **Other add-ons** - WireGuard VPN, Minecraft Java server
- **Priority email support** and help with migrations and setup

The premium repository opens per server: create an account on reqad.com, add the
server's public IP address on your [account page](https://www.reqad.com/account) and
click **Upgrade to Premium** next to it. Then run the premium installer, which installs
Reqad too when the server does not have it yet:

```bash
bash <(curl -sSL https://repo.reqad.net/install-premium.sh)
```

See [reqad.com/pricing](https://www.reqad.com/pricing) for prices and
[Which version?](https://www.reqad.com/which-version) for a full comparison.

## About

Reqad is made by [Webdev](https://www.reqad.com/about), a web hosting company in
Bucharest, Romania, that has run hosting servers since 2002. We use Reqad on our own
production servers.

Development happens in a private tree, and each release is published here as one commit
with a version tag. Bug reports and feature requests are welcome in
[Issues](https://github.com/wbdv/reqad/issues). Please report security problems
privately, as described in [SECURITY.md](SECURITY.md).

## License

The code in this repository is licensed under [GPL-3.0](LICENSE). The premium add-ons
are distributed separately and are not covered by this repository.

cPanel® and WHM® are registered trademarks of WebPros International LLC. Reqad is not
affiliated with or endorsed by them.
