#!/bin/bash
# Mailbox logins written the cPanel way: "user+domain.tld" or "user%domain.tld"
# instead of "user@domain.tld". Mail apps set up on a cPanel server sometimes
# use them (cPanel accepts all three), so after a transfer their logins failed.
#
# Dovecot (IMAP, POP3, and SMTP AUTH, which exim asks Dovecot for):
#   /etc/dovecot/login-forms.conf, pulled in by an !include_try from
#   local.conf (like weak-schemes.conf; conf.d/ is rewritten by
#   migrate_dovecot_2.4.sh), lets "+" and "%" through auth_username_chars and
#   turns a login with no "@" of the form <user>[+%]<domain.tld> into
#   <user>@<domain.tld> (auth_username_format, still lowercased). A login with
#   an "@" is left as it is. Dovecot 2.4 only (the regexp filter).
# Exim:
#   the dovecot authenticators' `server_set_id = $auth1` becomes the same
#   rewrite, so $authenticated_id is always the full address. The sending
#   limits, the stolen-password guard and its holds are keyed by it and need
#   the "@" (a login without it would not be counted or held).
#
# Modes:
#   --apply       (default, run on every update) put both in place
#   --status      print "forms=<yes|no>" (Dovecot) and "exim=<yes|no>"
#   --off         take both out again
#   --no-reload   write and check, leave the reloads to the caller
#
# Rolls back when doveconf or `exim -bV -C` rejects the result. No-op when
# email is disabled in server-software.ini.
set -uo pipefail
INI="/usr/local/reqad/etc/server-software.ini"
CONF="/etc/dovecot/login-forms.conf"
LOCAL_CONF="/etc/dovecot/local.conf"
EXIM_CONF="/etc/exim/exim.conf"
INCLUDE_LINE="!include_try /etc/dovecot/login-forms.conf"
INCLUDE_NOTE="# Logins as user+domain / user%domain (setup_mail_login_forms.sh)"
SET_OLD='  server_set_id = $auth1'
SET_NEW='  server_set_id = ${if match{$auth1}{\N^([^@+%]+)[+%]([^@+%]+\.[^@+%]+)$\N}{${lc:$1@$2}}{$auth1}}'
MODE="apply"
RELOAD=1
while [ $# -gt 0 ]; do
    case "$1" in
        --apply)     MODE="apply"; shift ;;
        --status)    MODE="status"; shift ;;
        --off)       MODE="off"; shift ;;
        --no-reload) RELOAD=0; shift ;;
        --help|-h)   sed -n '2,/^set -uo/p' "$0" | sed 's/^# \{0,1\}//; $d'; exit 0 ;;
        *) echo "Unknown option: $1" >&2; exit 2 ;;
    esac
done
[ "$(id -u)" -eq 0 ] || { echo "  This script must be run as root"; exit 1; }

dovecot_on() { [ -f "$CONF" ] && [ -f "$LOCAL_CONF" ] && grep -qxF "$INCLUDE_LINE" "$LOCAL_CONF" && echo yes || echo no; }
exim_on()    { [ -f "$EXIM_CONF" ] && grep -qF 'server_set_id = ${if match{$auth1}' "$EXIM_CONF" && echo yes || echo no; }

if [ "$MODE" = "status" ]; then
    echo "forms=$(dovecot_on)"
    echo "exim=$(exim_on)"
    exit 0
fi
if [ "$MODE" = "apply" ] && [ -f "$INI" ] && grep -qE '^\s*email\s*=\s*0' "$INI"; then
    echo "  Email is disabled, skipping the cPanel-style mailbox logins"
    exit 0
fi

# ---- exim: rewrite server_set_id of the dovecot authenticators ----------------
exim_set() {   # $1 = from-line, $2 = to-line
    [ -f "$EXIM_CONF" ] || return 0
    local cand vdir vout
    cand=$(mktemp) || return 1
    FROM="$1" TO="$2" awk '
      BEGIN { from = ENVIRON["FROM"]; to = ENVIRON["TO"] }
      /^begin[ \t]+authenticators/ { a = 1 }
      a && /^[A-Za-z0-9_]+:[ \t]*$/ { d = ($0 ~ /^dovecot_/) }
      a && d && $0 == from { print to; next }
      { print }
    ' "$EXIM_CONF" > "$cand" || { rm -f "$cand"; return 1; }
    if cmp -s "$cand" "$EXIM_CONF"; then rm -f "$cand"; return 0; fi
    vdir=/var/lib/reqad/eximcfg.$$
    mkdir -p "$vdir" && cp "$cand" "$vdir/exim.conf" \
      && chown -R root:root "$vdir" && chmod 755 "$vdir" && chmod 644 "$vdir/exim.conf"
    vout=$(exim -bV -C "$vdir/exim.conf" 2>&1)
    if [ $? -ne 0 ]; then
        rm -rf "$vdir" "$cand"
        echo "  ERROR: exim rejected the change, exim.conf left as it was:" >&2; echo "$vout" >&2
        return 1
    fi
    rm -rf "$vdir"
    cp -a "$EXIM_CONF" "$EXIM_CONF.bak-loginforms-$(date +%Y%m%d%H%M%S)"
    cat "$cand" > "$EXIM_CONF"; rm -f "$cand"
    if [ "$RELOAD" -eq 1 ] && systemctl is-active --quiet exim; then
        systemctl reload exim 2>/dev/null || systemctl restart exim
    fi
    echo "  exim: authenticated id $( [ "$2" = "$SET_NEW" ] && echo 'is now always the full address' || echo 'back to the login as typed')"
}

# ---- dovecot ----------------------------------------------------------------
BACKUP_LOCAL="$(mktemp)"; BACKUP_CONF="$(mktemp)"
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
    sed -i "\|^${INCLUDE_LINE}\$|d; \|^${INCLUDE_NOTE}\$|d" "$LOCAL_CONF"
}
reload_dovecot() {
    [ "$RELOAD" -eq 1 ] || return 0
    systemctl is-active --quiet dovecot || return 0
    systemctl reload dovecot
}

if [ "$MODE" = "off" ]; then
    if [ -f "$CONF" ] || grep -qxF "$INCLUDE_LINE" "$LOCAL_CONF" 2>/dev/null; then
        drop_include; rm -f "$CONF"
        doveconf -n >/dev/null 2>&1 || { rollback; echo "  ERROR: doveconf rejected the change, put back"; exit 1; }
        reload_dovecot || { echo "  ERROR: Dovecot did not reload"; exit 1; }
        echo "  Dovecot: logins as user+domain / user%domain refused again"
    fi
    exim_set "$SET_NEW" "$SET_OLD" || exit 1
    exit 0
fi

# --apply
if ! command -v doveconf >/dev/null 2>&1; then
    echo "  Dovecot not installed, skipping the cPanel-style mailbox logins"; exit 0
fi
case "$(dovecot --version 2>/dev/null)" in
    2.4*|2.5*|3.*) ;;
    *) echo "  Dovecot older than 2.4, skipping the cPanel-style mailbox logins"; exit 0 ;;
esac
if [ ! -f "$LOCAL_CONF" ]; then
    echo "  $LOCAL_CONF missing, the cPanel-style mailbox logins are left as they are"; exit 0
fi
# An auth_username_format / auth_username_chars set elsewhere by hand wins.
if grep -rqsE '^[[:space:]]*auth_username_(format|chars)[[:space:]]*=' "$LOCAL_CONF" /etc/dovecot/dovecot.conf /etc/dovecot/conf.d/; then
    echo "  auth_username_format/chars already set by hand - Dovecot part left as it is"
else
    WANT=$(cat <<'EOF'
# Written by /usr/local/reqad/scripts/update/setup_mail_login_forms.sh
# Mail apps set up on cPanel may log in as user+domain.tld or user%domain.tld:
# such a login (no "@") is read as user@domain.tld.
auth_username_chars = abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ01234567890.-_@+%
auth_username_format = %{user | lower | regexp('^([^@+%]+)[+%]([^@+%]+[.][^@+%]+)$', '$1@$2')}
EOF
)
    if [ "$(dovecot_on)" = yes ] && [ "$(cat "$CONF")" = "$WANT" ]; then
        :   # already in place
    else
        drop_include
        printf '%s\n' "$WANT" > "$CONF"; chmod 0644 "$CONF"
        if [ -s "$LOCAL_CONF" ] && [ -n "$(tail -n1 "$LOCAL_CONF")" ]; then echo >> "$LOCAL_CONF"; fi
        printf '%s\n%s\n' "$INCLUDE_NOTE" "$INCLUDE_LINE" >> "$LOCAL_CONF"
        doveconf -n >/dev/null 2>&1 || { rollback; echo "  ERROR: doveconf rejected the change, put back"; exit 1; }
        reload_dovecot || { echo "  ERROR: Dovecot did not reload"; exit 1; }
        echo "  Dovecot: logins as user+domain / user%domain accepted"
    fi
fi
exim_set "$SET_OLD" "$SET_NEW" || exit 1
exit 0
