#!/bin/bash
# Old password hashes of mailboxes: MD5-CRYPT ($1$...) and DES-CRYPT (13
# characters) - what older servers made and what a transfer brings over as it
# is, so the mailboxes keep their passwords.
#
# Dovecot 2.4 refuses them by default ("Weak password scheme 'MD5-CRYPT' used
# and refused"): every login of such a mailbox fails, in mail apps and webmail.
# With auth_allow_weak_schemes = yes it checks them again. A mailbox gets a
# strong hash (SHA512-CRYPT) as soon as its password is changed.
#
# The file /etc/dovecot/weak-schemes.conf is owned by this script and pulled in
# by an !include_try from local.conf, like login-limits.conf
# (setup_dovecot_login_limits.sh): conf.d/ is not an option,
# migrate_dovecot_2.4.sh wipes and rewrites it. A hand-written
# auth_allow_weak_schemes line in local.conf is taken over.
#
# Modes:
#   --apply       (default, run on every update and by the account transfers
#                 after they set old hashes) on while /etc/dovecot/users holds
#                 an MD5-CRYPT or DES-CRYPT hash; never turns it off
#   --on          turn it on even when no mailbox needs it (the panel's switch:
#                 Mail > Dovecot configuration > Passwords)
#   --status      print "weak=<yes|no>" (in force) and "old=<mailboxes with an
#                 old hash>"
#   --off         remove the file and the include (only when no mailbox needs it,
#                 unless --force)
#   --no-reload   write and check the config, leave the reload to the caller
#
# A reload is enough. Rolls back if doveconf rejects the result. No-op when
# email is disabled in server-software.ini or Dovecot is missing.

set -uo pipefail

INI="/usr/local/reqad/etc/server-software.ini"
CONF="/etc/dovecot/weak-schemes.conf"
LOCAL_CONF="/etc/dovecot/local.conf"
USERS="/etc/dovecot/users"
INCLUDE_LINE="!include_try /etc/dovecot/weak-schemes.conf"
INCLUDE_NOTE="# Old MD5/DES password hashes of mailboxes (setup_dovecot_weak_schemes.sh)"

MODE="apply"
RELOAD=1
FORCE=0

while [ $# -gt 0 ]; do
    case "$1" in
        --apply)     MODE="apply"; shift ;;
        --on)        MODE="on"; shift ;;
        --status)    MODE="status"; shift ;;
        --off)       MODE="off"; shift ;;
        --force)     FORCE=1; shift ;;
        --no-reload) RELOAD=0; shift ;;
        --help|-h)   sed -n '2,/^set -uo/p' "$0" | sed 's/^# \{0,1\}//; $d'; exit 0 ;;
        *) echo "Unknown option: $1" >&2; exit 2 ;;
    esac
done

if [ "$(id -u)" -ne 0 ]; then
    echo "  This script must be run as root"
    exit 1
fi

# Mailboxes whose hash Dovecot 2.4 calls weak: $1$ (MD5-CRYPT) or a bare
# 13-character DES hash, with or without a {SCHEME} prefix.
old_hashes() {
    [ -r "$USERS" ] || { echo 0; return; }
    awk -F: '{ h = $2; sub(/^\{[A-Za-z0-9.-]+\}/, "", h)
               if (h ~ /^\$1\$/ || h ~ /^[.\/0-9A-Za-z]{13}$/) n++ }
             END { print n + 0 }' "$USERS"
}

in_force() {
    [ "$(doveconf -h auth_allow_weak_schemes 2>/dev/null)" = "yes" ] && echo yes || echo no
}

if ! command -v doveconf >/dev/null 2>&1; then
    [ "$MODE" = "status" ] && { echo "weak=no"; echo "old=0"; exit 0; }
    echo "  Dovecot not installed, skipping the old password hashes"
    exit 0
fi

if [ "$MODE" = "status" ]; then
    echo "weak=$(in_force)"
    echo "old=$(old_hashes)"
    exit 0
fi

if [ "$MODE" = "apply" ] && [ -f "$INI" ] && grep -qE '^\s*email\s*=\s*0' "$INI"; then
    echo "  Email is disabled, skipping the old password hashes"
    exit 0
fi

reload_dovecot() {
    [ "$RELOAD" -eq 1 ] || return 0
    systemctl is-active --quiet dovecot || return 0
    systemctl reload dovecot
}

BACKUP_LOCAL="$(mktemp)"
BACKUP_CONF="$(mktemp)"
trap 'rm -f "$BACKUP_LOCAL" "$BACKUP_CONF"' EXIT
HAD_CONF=0
[ -f "$LOCAL_CONF" ] && cp -a "$LOCAL_CONF" "$BACKUP_LOCAL"
[ -f "$CONF" ] && { cp -a "$CONF" "$BACKUP_CONF"; HAD_CONF=1; }

rollback() {
    [ -f "$LOCAL_CONF" ] && cp -a "$BACKUP_LOCAL" "$LOCAL_CONF"
    if [ "$HAD_CONF" -eq 1 ]; then cp -a "$BACKUP_CONF" "$CONF"; else rm -f "$CONF"; fi
}

drop_include() {
    [ -f "$LOCAL_CONF" ] || return 0
    sed -i "\|^${INCLUDE_LINE}\$|d; \|^${INCLUDE_NOTE}\$|d; /^[[:space:]]*auth_allow_weak_schemes[[:space:]]*=/d" "$LOCAL_CONF"
}

if [ "$MODE" = "off" ]; then
    n=$(old_hashes)
    if [ "$n" -gt 0 ] && [ "$FORCE" -ne 1 ]; then
        echo "  $n mailbox(es) still have an old MD5/DES hash; their logins would fail. Not changed (--force to do it anyway)."
        exit 1
    fi
    drop_include
    rm -f "$CONF"
    if ! doveconf -n >/dev/null 2>&1; then
        rollback; echo "  ERROR: doveconf rejected the change, put back"; exit 1
    fi
    reload_dovecot || { echo "  ERROR: Dovecot did not reload"; exit 1; }
    echo "  Old MD5/DES password hashes are refused again"
    exit 0
fi

# --apply / --on
n=$(old_hashes)
HANDMADE=0
[ -f "$LOCAL_CONF" ] && grep -qE '^[[:space:]]*auth_allow_weak_schemes[[:space:]]*=' "$LOCAL_CONF" && HANDMADE=1
if [ -f "$CONF" ] && [ "$HANDMADE" -eq 0 ] && [ -f "$LOCAL_CONF" ] && grep -qxF "$INCLUDE_LINE" "$LOCAL_CONF"; then
    exit 0                       # already ours and in place
fi
if [ "$MODE" = "apply" ] && [ "$n" -eq 0 ] && [ "$HANDMADE" -eq 0 ] && [ ! -f "$CONF" ]; then
    exit 0                       # nothing needs it
fi
if [ ! -f "$LOCAL_CONF" ]; then
    echo "  $LOCAL_CONF missing, the old password hashes are left as they are"
    exit 0
fi

drop_include
cat > "$CONF" <<'EOF'
# Written by /usr/local/reqad/scripts/update/setup_dovecot_weak_schemes.sh
# Mailboxes with an old MD5-CRYPT / DES-CRYPT password hash (brought over by a
# transfer) can log in; each gets a strong hash when its password is changed.
auth_allow_weak_schemes = yes
EOF
chmod 0644 "$CONF"
if [ -s "$LOCAL_CONF" ] && [ -n "$(tail -n1 "$LOCAL_CONF")" ]; then
    echo >> "$LOCAL_CONF"
fi
printf '%s\n%s\n' "$INCLUDE_NOTE" "$INCLUDE_LINE" >> "$LOCAL_CONF"

if ! doveconf -n >/dev/null 2>&1; then
    rollback; echo "  ERROR: doveconf rejected the change, put back"; exit 1
fi
reload_dovecot || { echo "  ERROR: Dovecot did not reload"; exit 1; }
echo "  Old MD5/DES password hashes accepted ($n mailbox(es) have one)"
exit 0
