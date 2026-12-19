#!/bin/bash
# Mail for an address that does not exist is refused instead of discarded.
#
# Every mail domain's /etc/exim/forwards/<domain> ends with the default address
#
#   *: :fail: No Such User Here
#
# but nothing read it: the forwards router looks local parts up exactly (it
# runs before the mailbox router, so a "*" match there would fail every
# mailbox without a forwarder). An unknown address went through every router
# to `dropper` (null_transport) - accepted, then thrown away, and the sender
# never learned the address was wrong. With the domain's mail at another
# provider that passes unknown addresses on here (Google Workspace split
# delivery), every typo was lost the same way.
#
# This adds a router right before `dropper` that gives an address of a mail
# domain (/etc/exim/domains/<domain>) no router above took - no mailbox,
# forwarder, alias, system user - the domain's default address: its ":fail:"
# text (no "*" line or file = "No Such User Here"), or ":blackhole:" when the
# default discards. Exim runs the routers while the sending server names the
# recipient (`require verify = recipient` in acl_check_rcpt), so the sender
# gets "550 No Such User Here" there and then and nothing is accepted. Mail
# from logged-in users and from the server itself skips that check and bounces
# to its local sender when it is delivered.
#
# A forwarder-only address (listed in the forwards file, no mailbox) is left
# to `dropper` as before: the forwards router sends its copies as `unseen`, so
# the address itself still reaches the end of the list and must be dropped
# there quietly.
#
# Marker block, stripped and rebuilt on every run, validated with `exim -bV -C`
# on a root-owned scratch copy before it is installed. Idempotent.
#
# Usage:  bash /usr/local/reqad/scripts/update/setup_exim_unknown_recipients.sh [--dry-run] [exim.conf]
#         (no file = /etc/exim/exim.conf, and exim is reloaded on a change)

set -u
export LC_ALL=C

DRY=0
[ "${1:-}" = "--dry-run" ] && { DRY=1; shift; }
LIVE=/etc/exim/exim.conf
TARGET=${1:-$LIVE}
STAMP=$(date +%Y%m%d%H%M%S)

[ "$(id -u)" -eq 0 ] || { echo "ERROR: must run as root" >&2; exit 1; }
[ -f "$TARGET" ] || { echo "No $TARGET - nothing to do."; exit 0; }

ANCHOR=dropper
grep -qE "^$ANCHOR:[[:space:]]*$" "$TARGET" && grep -qE "^virtual_user:[[:space:]]*$" "$TARGET" || {
    echo "No dropper or virtual_user router in $TARGET - not a Reqad exim.conf, left alone."; exit 0; }

CAND=$(mktemp) || exit 1
trap 'rm -f "$CAND" "$CAND.new"' EXIT

perl -0777 -pe '
  s/^\#\#\# --- Reqad managed \(unknown-recipients\) --- \#\#\#\n.*?^\#\#\# --- end Reqad managed \(unknown-recipients\) --- \#\#\#\n\n?//gms;
' "$TARGET" > "$CAND" || { echo "ERROR: strip failed" >&2; exit 1; }

# DEF = the domain's default address, the value of the "*" line of its
# forwards file ('' when there is no file or no such line).
DEF='${if exists{/etc/exim/forwards/$domain_data}{${lookup{*}lsearch{/etc/exim/forwards/$domain_data}}}}'
BLOCK='### --- Reqad managed (unknown-recipients) --- ###
# An address of a mail domain that no router above took (no mailbox,
# forwarder, alias or system user) gets the domain'"'"'s default address, the "*"
# line of /etc/exim/forwards/<domain>: refused with its :fail: text while the
# sender is connected, or discarded when it is :blackhole:. Forwarder-only
# addresses go on to dropper (their copies were sent by the unseen forwards
# router). Managed by scripts/update/setup_exim_unknown_recipients.sh.
unknown_recipient:
  driver = redirect
  domains = dsearch;/etc/exim/domains
  condition = ${if exists{/etc/exim/forwards/$domain_data}{${lookup{$local_part}lsearch{/etc/exim/forwards/$domain_data}{no}{yes}}}{yes}}
  allow_fail
  data = ${if match{'"$DEF"'}{\N^\s*:blackhole:\N}{:blackhole:}{${if match{'"$DEF"'}{\N^\s*:fail:\s*(\S.*?)\s*$\N}{:fail: $1}{:fail: No Such User Here}}}}
### --- end Reqad managed (unknown-recipients) --- ###
'
# the block through the environment: awk -v would eat the backslashes of \N
BLOCK="$BLOCK" awk -v anchor="$ANCHOR" '
  !done && $0 ~ "^" anchor ":[ \t]*$" { printf "%s\n", ENVIRON["BLOCK"]; done = 1 }
  { print }
' "$CAND" > "$CAND.new" && mv "$CAND.new" "$CAND" || { echo "ERROR: insert failed" >&2; exit 1; }

[ "$(grep -c '^unknown_recipient:' "$CAND")" = 1 ] || { echo "ERROR: the router is not in the candidate exactly once" >&2; exit 1; }

if cmp -s "$CAND" "$TARGET"; then
    echo "$TARGET already refuses unknown recipients - nothing to do."; exit 0
fi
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

cp -a "$TARGET" "$TARGET.bak-unknownrcpt-$STAMP"
cat "$CAND" > "$TARGET"
echo "unknown_recipient router installed in $TARGET (before $ANCHOR; backup: $TARGET.bak-unknownrcpt-$STAMP)"

if [ "$TARGET" = "$LIVE" ]; then
    systemctl reload exim 2>/dev/null || systemctl restart exim 2>/dev/null \
        || { echo "WARNING: could not reload exim - do it by hand." >&2; exit 1; }
    echo "exim reloaded."
fi
exit 0
