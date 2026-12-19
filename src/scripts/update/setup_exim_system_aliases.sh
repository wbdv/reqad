#!/bin/bash
# /etc/aliases only for the server's own names.
#
# The stock system_aliases router had no `domains` option, so it ran for every
# local domain, hosted ones included. /etc/aliases maps the RFC names to root
# (postmaster, abuse, hostmaster, webmaster -> root, info -> postmaster,
# www -> webmaster...), so for every hosted domain:
#
#   - info@<domain>, abuse@<domain>... without a mailbox were delivered to
#     root (the admin's root-mail forwarder) instead of being refused with
#     the domain's "No Such User Here";
#   - webmaster@<domain> with a forwarder of its own went to its targets AND
#     to root (the forwards router is `unseen`), so a site's mails to its
#     webmaster address, error mails by the thousand included, reached the
#     server admin too.
#
# This gives the router `domains = @ : localhost : localhost.localdomain`, the
# names mail to the server itself uses (root@<hostname>, cron, lfd, monit).
# Addresses at hosted domains then follow the domain's own mailboxes,
# forwarders and default address only. A `domains` line already in the router
# (set by hand) is kept.
#
# Idempotent, splices on content rather than line numbers, and validates the
# result with `exim -bV -C` on a root-owned scratch copy before installing it.
#
# Usage:  bash /usr/local/reqad/scripts/update/setup_exim_system_aliases.sh [--dry-run] [exim.conf]
#         (no file = /etc/exim/exim.conf, and exim is reloaded on a change)

set -u
export LC_ALL=C

DRY=0
[ "${1:-}" = "--dry-run" ] && { DRY=1; shift; }
LIVE=/etc/exim/exim.conf
TARGET=${1:-$LIVE}
STAMP=$(date +%Y%m%d%H%M%S)
DOMAINS='@ : localhost : localhost.localdomain'

[ "$(id -u)" -eq 0 ] || { echo "ERROR: must run as root" >&2; exit 1; }
[ -f "$TARGET" ] || { echo "No $TARGET - nothing to do."; exit 0; }
grep -qE '^system_aliases:[[:space:]]*$' "$TARGET" || {
    echo "No system_aliases router in $TARGET - nothing to do."; exit 0; }

# The router's own lines: from "system_aliases:" to the next blank line or the
# next router name. Does it already name its domains?
HAS=$(awk '
  /^system_aliases:[[:space:]]*$/ { r = 1; next }
  r && (/^[[:space:]]*$/ || /^[A-Za-z0-9_]+:[[:space:]]*$/) { exit }
  r && /^[[:space:]]+domains[[:space:]]*=/ { print "yes"; exit }
' "$TARGET")
if [ "$HAS" = "yes" ]; then
    echo "system_aliases in $TARGET already has a domains line - left as it is."; exit 0
fi

CAND=$(mktemp) || exit 1
trap 'rm -f "$CAND"' EXIT

awk -v doms="$DOMAINS" '
  /^system_aliases:[[:space:]]*$/ { r = 1; print; next }
  r && /^[[:space:]]+driver[[:space:]]*=/ {
      print
      print "  # reqad: /etc/aliases only for the server itself, not for hosted domains"
      print "  domains = " doms
      r = 0; done = 1; next
  }
  r && (/^[[:space:]]*$/ || /^[A-Za-z0-9_]+:[[:space:]]*$/) { r = 0 }
  { print }
  END { if (!done) exit 3 }
' "$TARGET" > "$CAND"
RC=$?
[ $RC -eq 0 ] || { echo "ERROR: no driver line in the system_aliases router - nothing changed." >&2; exit 1; }

[ "$(awk '/^system_aliases:[[:space:]]*$/ { r = 1; next } r && /^[[:space:]]*$/ { exit } r && /^[[:space:]]+domains[[:space:]]*=/ { n++ } END { print n + 0 }' "$CAND")" = 1 ] \
    || { echo "ERROR: the candidate does not have exactly one domains line in system_aliases" >&2; exit 1; }

if [ $DRY -eq 1 ]; then
    echo "Would change $TARGET:"; diff "$TARGET" "$CAND"; exit 0
fi

# exim only reads a -C config it trusts: root-owned, not group/world writable.
VDIR=/var/lib/reqad/eximcfg.$$
mkdir -p "$VDIR" && cp "$CAND" "$VDIR/exim.conf" \
  && chown -R root:root "$VDIR" && chmod 755 "$VDIR" && chmod 644 "$VDIR/exim.conf"
VOUT=$(exim -bV -C "$VDIR/exim.conf" 2>&1); VRC=$?
rm -rf "$VDIR"
if [ $VRC -ne 0 ]; then
    echo "ERROR: exim rejected the new config, nothing changed:" >&2
    echo "$VOUT" >&2
    exit 1
fi

cp -a "$TARGET" "$TARGET.bak-sysaliases-$STAMP"
cat "$CAND" > "$TARGET"
echo "system_aliases now only for $DOMAINS in $TARGET (backup: $TARGET.bak-sysaliases-$STAMP)"

if [ "$TARGET" = "$LIVE" ]; then
    systemctl reload exim 2>/dev/null || systemctl restart exim 2>/dev/null \
        || { echo "WARNING: could not reload exim - do it by hand." >&2; exit 1; }
    echo "exim reloaded."
fi
exit 0
