# Security policy

Reqad manages a whole server, so we take reports about its security seriously. Thank
you for helping keep Reqad and the servers that run it safe.

## Supported versions

Security fixes are released as a new version of the RPM packages on `repo.reqad.net`.
Only the latest release gets fixes; older releases are not patched. To get a fix, update
the server:

```bash
dnf update
```

You can see the installed version with `rpm -q reqad`.

## Reporting a vulnerability

**Please do not report security problems in public GitHub issues, discussions or
forums.**

Report them privately, in either of these ways:

- **GitHub:** open the repository's **Security** tab and choose
  **Report a vulnerability**.
- **Email:** contact@reqad.com, with "Security" in the subject.

Please include:

- the Reqad version (`rpm -q reqad`) and the OS version
- the web server stack (nginx + PHP-FPM, Apache + mod_php...) and any add-ons installed
- the steps to reproduce the problem, and what an attacker could do with it
- whether the attacker needs to be signed in, and as whom (server administrator,
  hosting account, mailbox owner, nobody)

### What happens next

- We reply within **3 working days** to confirm we received the report.
- We check the report and keep you updated on our progress.
- We aim to release a fix for serious problems within **30 days**, and sooner when a
  problem is easy to exploit.
- We tell you before the fix is released. With your permission, we thank you by name in
  the release notes.

Please give us the time to release a fix before you publish details.

## Scope

In scope:

- the server panel (port 2087), the `reqad` command line, the REST API and the MCP server
- the scripts, configuration and services Reqad installs or generates
- the installer (`install.sh`)
- the premium add-ons (Account Panel, Webmail Home, Hosting Pro, Resellers and the
  others). Their code is not in this repository, but please report them the same way.

Out of scope:

- problems in third-party software Reqad installs (nginx, Apache, PHP, MariaDB, Exim,
  Dovecot, Roundcube, phpMyAdmin, WordPress...) - please report those to their makers,
  unless the problem comes from how Reqad configures them
- attacks that need root access, or the server administrator's password, to begin with
- denial of service by flooding, social engineering and physical access
- missing headers or other best-practice findings with no way to exploit them

## Testing

Test only on servers you own or are allowed to test. Do not test the reqad.com website,
`repo.reqad.net`, the live demo or other people's servers. Do not access, change or
delete data that is not yours.

If you act in good faith and follow this policy, we will not take legal action against
you for your research.

## Security design

How the open-source panel protects the server:

### The server panel (port 2087)

- The panel is the server administrator's tool, and its actions run as root. Treat
  access to it like root access to the server.
- It runs in its own nginx and PHP-FPM processes, as the user `reqad`, separate from the
  hosted sites and their PHP pools.
- Sign-in can require a two-factor code from an authenticator app or a passkey.
  Sensitive changes ask for the password (and the two-factor code) again.
- Repeated failed logins are blocked, a login from a new device is emailed to the
  administrator, and the Security page lists active sessions and a log of security
  events.
- Access to port 2087 can be limited to listed IP addresses in the firewall (csf).

### Hosting accounts

- Work inside an account's home folder runs as that account, with its own user, groups
  and permissions: the file manager, WordPress commands, app installs and updates, Git
  builds, cron jobs and site log trimming. Root never reads or writes files inside a
  home folder, so a symbolic link placed by an account cannot lead root elsewhere.
- Accounts can have a full shell, a jailed shell or no shell.
- Node.js and Python apps listen on local ports that firewall rules keep away from
  other accounts.
- Database imports run the dump with a temporary MySQL login that can reach only that
  database, through a mysql client that is not root and does not run client commands or
  read local files.

### Mail

- Sending limits per mailbox, and detection of stolen mailbox passwords: a mailbox that
  suddenly sends from many networks is held, and the administrator is alerted.
- Mail to a mailbox can be refused while the SMTP connection is still open, so no
  bounces go to forged senders.

### Features that are off by default

These stay off until the administrator turns them on: the REST API, the MCP server for
AI assistants (stdio over SSH only, with no network endpoint), Git deployments and apps,
mailing lists, the DNS cluster, DNS API keys and the shell activity log.

### The Account Panel (premium, port 2083)

The customers' panel does not run with the server panel's rights. It runs as its own
unprivileged user with no sudo, in a sandboxed PHP-FPM that cannot read the core panel or
the home folders. Every request goes over a local socket to a small broker that checks
the session and allows each account to act only on what it owns. The reseller panel
(port 2085) works the same way.
