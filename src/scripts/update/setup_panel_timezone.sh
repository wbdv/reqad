#!/bin/bash
# setup_panel_timezone.sh - give the panel's private php.ini the server's time zone.
#
# /etc/reqad/php-fpm/php.ini is a one-time copy of Remi's php.ini (setup_reqad_fpm.sh).
# When that copy was taken before date.timezone was set there, PHP falls back to UTC
# in everything that runs on it: the 2087 panel, Roundcube (served by the same FPM:
# a mailbox opened from a panel has no browser time zone, so its dates came out in
# GMT) and the account panel's broker (same php.ini).
#
# Sets date.timezone to the system's zone (timedatectl) only while the ini has none
# (missing, commented out, empty or not a zone PHP knows); a zone set by hand stays.
# Then reloads reqad-php-fpm (USR2: running requests finish) and try-restarts the
# account panel's broker.
#
# Runs on every update (post-install, after setup_reqad_fpm.sh). Idempotent.
# Usage: setup_panel_timezone.sh [--dry-run]

set -u

PRIV_INI=/etc/reqad/php-fpm/php.ini
PHP=/opt/reqad/php-current/usr/bin/php
DRY=0
[ "${1:-}" = "--dry-run" ] && DRY=1

say() { echo "panel timezone: $*"; }

[ -f "$PRIV_INI" ] || { say "no $PRIV_INI, nothing to do"; exit 0; }

# what PHP itself reads from the file now ('' = unset)
CUR=$(grep -E '^[[:space:]]*date\.timezone[[:space:]]*=' "$PRIV_INI" | tail -1 \
      | sed -E 's/^[^=]*=[[:space:]]*//; s/[[:space:]]*(;.*)?$//; s/^"(.*)"$/\1/')

valid_zone() {
    [ -n "$1" ] || return 1
    if [ -x "$PHP" ]; then
        "$PHP" -n -r 'exit(in_array($argv[1], timezone_identifiers_list()) ? 0 : 1);' "$1" 2>/dev/null
    else
        [ -f "/usr/share/zoneinfo/$1" ]
    fi
}

if valid_zone "$CUR"; then
    say "already $CUR"
    exit 0
fi

TZ_NAME=$(timedatectl show -p Timezone --value 2>/dev/null || true)
if [ -z "$TZ_NAME" ]; then
    L=$(readlink /etc/localtime 2>/dev/null || true)
    case "$L" in *zoneinfo/*) TZ_NAME=${L#*zoneinfo/} ;; esac
fi
[ -n "$TZ_NAME" ] || TZ_NAME=UTC
if ! valid_zone "$TZ_NAME"; then
    say "system zone '$TZ_NAME' unknown to PHP, using UTC"
    TZ_NAME=UTC
fi

if [ $DRY = 1 ]; then
    say "would set date.timezone = $TZ_NAME (now: ${CUR:-unset})"
    exit 0
fi

if grep -qE '^[[:space:]]*;?[[:space:]]*date\.timezone[[:space:]]*=' "$PRIV_INI"; then
    # the first such line (Remi's commented one, or a bad value) becomes ours,
    # later uncommented ones go (PHP takes the last)
    awk -v tz="$TZ_NAME" '
        /^[[:space:]]*;?[[:space:]]*date\.timezone[[:space:]]*=/ {
            if (!done) { print "date.timezone = " tz; done = 1; next }
            if ($0 !~ /^[[:space:]]*;/) next
        }
        { print }' "$PRIV_INI" > "$PRIV_INI.reqad-tmp" \
        && cat "$PRIV_INI.reqad-tmp" > "$PRIV_INI" && rm -f "$PRIV_INI.reqad-tmp"
else
    printf '\n[Date]\ndate.timezone = %s\n' "$TZ_NAME" >> "$PRIV_INI"
fi
say "set date.timezone = $TZ_NAME (was: ${CUR:-unset})"

systemctl reload reqad-php-fpm >/dev/null 2>&1 && say "reloaded reqad-php-fpm"
systemctl try-restart reqad-account-broker.service >/dev/null 2>&1 || true
exit 0
