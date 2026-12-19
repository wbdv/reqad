#!/bin/bash
# How many addresses one Sieve filter may redirect a message to.
#
# Pigeonhole's own default is sieve_max_redirects = 4. Group addresses moved
# from cPanel (an Exim filter that delivers one message to many people) often
# redirect to more: then the whole filter fails on every message with
# "number of redirect actions exceeds policy limit (5 > 4)" and the mail only
# stays in the mailbox - nothing is forwarded and nobody notices.
#
# Reqad's default is 10. Run on every update: while the limit is still 4 -
# Pigeonhole's default, not set anywhere, or a `sieve_max_redirects = 4` line -
# it becomes 10 (the line is changed in place, else one is added to
# 90-sieve.conf). Any other value was chosen by the admin (raised by hand for a
# client with a bigger group, or lowered on purpose) and is kept.
# sieve_max_actions (Pigeonhole's 32) is left alone.
#
# Safe to call from post_reqad_install.sh and safe to re-run:
#   * no-op unless 90-sieve.conf exists (server not on Pigeonhole delivery)
#   * no-op once the limit is anything but 4
#   * rolls back if doveconf or dovecot reject the result
#
# Usage:  bash /usr/local/reqad/scripts/update/setup_sieve_limits.sh

set -u
export LC_ALL=C

CONF=/etc/dovecot/conf.d/90-sieve.conf
DEFAULT=4          # Pigeonhole's own
MAX_REDIRECTS=10   # Reqad's
STAMP=$(date +%Y%m%d-%H%M%S)
LINE_RE='^[[:space:]]*sieve_max_redirects[[:space:]]*='

[ "$(id -u)" -eq 0 ] || { echo "ERROR: must run as root" >&2; exit 1; }

if [ ! -f "$CONF" ]; then
    echo "No $CONF - server is not on Pigeonhole delivery, nothing to do."
    exit 0
fi

# The value Dovecot uses (doveconf -h answers the default when nothing sets it).
# When doveconf cannot answer (config broken), change nothing.
cur=$(doveconf -h sieve_max_redirects 2>/dev/null)
case "$cur" in
    ''|*[!0-9]*) echo "doveconf could not tell sieve_max_redirects - left as it is."; exit 0 ;;
esac
if [ "$cur" != "$DEFAULT" ]; then
    echo "sieve_max_redirects = $cur - kept."
    exit 0
fi

# Files with an explicit line (the last one Dovecot reads wins; every
# `= 4` line is changed, so whichever wins says 10).
files=$(grep -rlsE "$LINE_RE" /etc/dovecot/dovecot.conf /etc/dovecot/conf.d/*.conf)

changed=""
rollback() {
    local f
    for f in $changed; do
        mv -f "$f.bak-$STAMP" "$f"
    done
}

if [ -n "$files" ]; then
    for f in $files; do
        grep -qE "${LINE_RE}[[:space:]]*${DEFAULT}[[:space:]]*\$" "$f" || continue
        cp -a "$f" "$f.bak-$STAMP"
        changed="$changed $f"
        sed -i -E "s/(${LINE_RE}[[:space:]]*)${DEFAULT}([[:space:]]*)\$/\\1${MAX_REDIRECTS}\\2/" "$f"
    done
else
    cp -a "$CONF" "$CONF.bak-$STAMP"
    changed="$CONF"
    cat >> "$CONF" <<BLOCK

# How many addresses one filter may redirect a message to (Pigeonhole's own
# default is 4: a group filter with more fails on every message and the mail
# only stays in the mailbox). Raise it here for a bigger group; Reqad's updates
# change it only while it is 4 (setup_sieve_limits.sh).
sieve_max_redirects = $MAX_REDIRECTS
BLOCK
fi

if [ -z "$changed" ]; then
    echo "sieve_max_redirects is $cur but no line could be changed - left as it is."
    exit 0
fi

new=$(doveconf -h sieve_max_redirects 2>/dev/null)
if [ "$new" != "$MAX_REDIRECTS" ]; then
    echo "doveconf rejected the change (sieve_max_redirects now '$new') - rolling back" >&2
    rollback
    exit 1
fi

systemctl reload dovecot 2>/dev/null || systemctl restart dovecot || {
    echo "dovecot failed to reload - rolling back" >&2
    rollback
    systemctl restart dovecot
    exit 1
}

echo "sieve_max_redirects $DEFAULT -> $MAX_REDIRECTS in:$changed (backup .bak-$STAMP)."
