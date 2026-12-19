#!/bin/bash
# Reqad stolen-password guard - the privileged entry point for its files.
#
#   /etc/exim/reqad_send_hold   one "address: <epoch> <kind> <text>" line per
#                               mailbox whose sending is held; exim refuses its
#                               mail (acl_check_rcpt, setup_mail_limits.sh)
#   /etc/exim/reqad_known_nets  one "address: net,net,..." line per mailbox:
#                               the networks it used before (written whole by
#                               `reqad email guard`)
#
# Called as `sudo -n /usr/local/reqad/scripts/mail/hold-helper.sh <verb> ...`
# (app/functions/mail_guard.php), every argument escapeshellarg'd. The reqad
# user has NOPASSWD:ALL, so the checks HERE are the boundary: addresses and
# networks are matched against strict patterns, every path is a constant, and
# exim only ever gets message ids read from its own spool.
#
# Verbs
#   holds                         -> the hold list as it is
#   hold <address> <epoch> <kind> <text>
#                                 -> add or replace the address's line
#   release <address>             -> take it out, and clear its guard counters
#                                    (else the next message trips them again)
#   known                         -> stdin = the new known-networks file
#   frozen <address>              -> ids of the frozen messages it sent (the
#                                    spool's -auth_id, never the forgeable sender)
#   frozen-delete <address>       -> remove them (prints how many)
#   frozen-deliver <address>      -> thaw them and start their delivery in the
#                                    background (prints how many)
#
# Every file is written whole to a temporary file and moved in place: exim
# reads both on every recipient of every submission.

set -u
export LC_ALL=C
umask 022

HOLD=/etc/exim/reqad_send_hold
KNOWN=/etc/exim/reqad_known_nets
EXIM=/usr/sbin/exim
SPOOL=/var/spool/exim
DUMPDB=/usr/sbin/exim_dumpdb
FIXDB=/usr/sbin/exim_fixdb

die() { echo "$*" >&2; exit 1; }

valid_addr() {
    [ "${#1}" -le 254 ] || return 1
    printf '%s' "$1" | grep -qxE '[a-z0-9._%+=-]{1,64}@[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+'
}

need_addr() {
    [ $# -ge 1 ] || die "missing address"
    valid_addr "$1" || die "invalid address"
}

# whole file in place, 0644 root:root (exim reads it as the exim user)
put_file() {   # <dest> <content-file>
    local tmp="$1.new.$$"
    cat "$2" > "$tmp" && chmod 0644 "$tmp" && chown root:root "$tmp" && mv -f "$tmp" "$1" \
        || { rm -f "$tmp"; die "could not write $1"; }
}

# the frozen messages of <address>: -H files naming it as auth_id, frozen.
# Exim writes a tainted value with a second dash ("--auth_id x@y", 4.94+).
frozen_ids() {
    local dir="$SPOOL/input"
    [ -d "$dir" ] || return 0
    find "$dir" -name '*-H' -type f -print0 2>/dev/null \
      | xargs -0 -r grep -l -x -F -e "-auth_id $1" -e "--auth_id $1" 2>/dev/null \
      | xargs -r grep -l '^-frozen ' 2>/dev/null \
      | sed -n 's|^.*/\([A-Za-z0-9-]*\)-H$|\1|p' \
      | grep -E '^[A-Za-z0-9]{6}-[A-Za-z0-9]{6,20}-[A-Za-z0-9]{2,6}$'
}

verb="${1-}"
[ -n "$verb" ] || die "missing verb"
shift || true

case "$verb" in

holds)
    [ -f "$HOLD" ] && cat "$HOLD"
    exit 0
    ;;

hold)
    [ $# -ge 4 ] || die "usage: hold <address> <epoch> <kind> <text>"
    need_addr "$1"
    printf '%s' "$2" | grep -qxE '[0-9]{9,11}' || die "invalid time"
    printf '%s' "$3" | grep -qxE '[a-z]{1,16}' || die "invalid kind"
    text=$(printf '%s' "$4" | tr -c ' -~' ' ' | cut -c1-400)
    t=$(mktemp) || die "mktemp failed"
    { [ -f "$HOLD" ] && awk -v a="$1:" 'index($0, a) != 1' "$HOLD"
      printf '%s: %s %s %s\n' "$1" "$2" "$3" "$text"; } \
      | grep -E '^[a-z0-9._%+=-]+@[a-z0-9.-]+: ' | sort > "$t"
    put_file "$HOLD" "$t"
    rm -f "$t"
    ;;

release)
    need_addr "$1"
    if [ -f "$HOLD" ]; then
        t=$(mktemp) || die "mktemp failed"
        awk -v a="$1:" 'index($0, a) != 1' "$HOLD" > "$t"
        put_file "$HOLD" "$t"
        rm -f "$t"
    fi
    # the guard's counters of this mailbox: 1h/per_rcpt/unique/ips-<address>
    # and <period>/per_rcpt/newip-<address>-<network>
    if [ -f "$SPOOL/db/ratelimit" ] && [ -x "$DUMPDB" ] && [ -x "$FIXDB" ]; then
        "$DUMPDB" "$SPOOL" ratelimit 2>/dev/null \
          | sed -n 's/^.*key: \(.*\)$/\1/p' | sed 's/[ \t]*$//' \
          | awk -v a="$1" '{ n = split($0, p, "/"); k = p[n]
                             if (k == "ips-" a || index(k, "newip-" a "-") == 1) print }' \
          | { while read -r k; do printf '%s\nd\n' "$k"; done; printf 'q\n'; } \
          | "$FIXDB" "$SPOOL" ratelimit >/dev/null 2>&1
    fi
    exit 0
    ;;

known)
    t=$(mktemp) || die "mktemp failed"
    # address: net,net  (IPv4 network address, or an IPv6 one with dots)
    grep -E '^[a-z0-9._%+=-]+@[a-z0-9.-]+: ([0-9]{1,3}(\.[0-9]{1,3}){3}|[0-9a-f]{4}(\.[0-9a-f]{4}){7})(,([0-9]{1,3}(\.[0-9]{1,3}){3}|[0-9a-f]{4}(\.[0-9a-f]{4}){7}))*$' \
        | head -c 8000000 > "$t"
    if [ -f "$KNOWN" ] && cmp -s "$t" "$KNOWN"; then
        rm -f "$t"; echo same; exit 0
    fi
    put_file "$KNOWN" "$t"
    rm -f "$t"
    echo written
    ;;

frozen)
    need_addr "$1"
    frozen_ids "$1"
    exit 0
    ;;

frozen-delete)
    need_addr "$1"
    ids=$(frozen_ids "$1")
    n=0
    for id in $ids; do "$EXIM" -Mrm "$id" >/dev/null 2>&1 && n=$((n + 1)); done
    echo "$n"
    ;;

frozen-deliver)
    need_addr "$1"
    ids=$(frozen_ids "$1")
    n=0
    for id in $ids; do "$EXIM" -Mt "$id" >/dev/null 2>&1 && n=$((n + 1)); done
    # a delivery per message, in the background: a long list must not keep
    # the panel's request waiting; what is left is picked up by queue runs
    [ -n "$ids" ] && setsid nohup sh -c 'for i in "$@"; do /usr/sbin/exim -M "$i"; done' sh $ids >/dev/null 2>&1 < /dev/null &
    echo "$n"
    ;;

*)
    die "unknown verb"
    ;;
esac
