#!/bin/bash
# Reqad mailing lists - root entry point (app/functions/mailing_lists.php,
# `reqad mailing-list`, scripts/update/setup_mailing_lists.sh).
#
# The engine is /usr/local/bin/reqad-mailing-list (bin/reqad-mailing-list);
# its data is /var/lib/reqad/mailing-lists (reqadlist:reqad 2770). Exim learns
# which addresses are lists from /etc/exim/mailing_lists/<domain>, one
# "<name>: <name>" line per list (router reqad_mailing_lists); this script is
# the only writer of that folder.
#
# Verbs
#   sync                      rebuild /etc/exim/mailing_lists from lists.db
#   engine <command> [args]   run an engine command as reqadlist; only
#                             the commands below (they send mail or change
#                             held messages, so they must not run as root
#                             or as the panel user):
#                             held-approve, held-discard, held-reject,
#                             welcome, goodbye, confirm, unsubscribe, token,
#                             drop (a list's rows and folder),
#                             archive-import (mbox on stdin), archive-reindex,
#                             archive-remove,
#                             export (a tar of lists on stdout),
#                             import-scan / import (a file in
#                             /var/lib/reqad/mailing-lists/import/, put
#                             there by the caller for reqadlist),
#                             housekeeping, run
#
# Called as `sudo -n /usr/local/reqad/scripts/mail/mailing-list-helper.sh ...`
# with every argument escapeshellarg'd.

set -u
export LC_ALL=C
umask 022

ENGINE=/usr/local/bin/reqad-mailing-list
MAPDIR=/etc/exim/mailing_lists
USER_=reqadlist

die() { echo "$*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || die "must run as root"
[ -x "$ENGINE" ] || die "the mailing list engine is not installed (scripts/update/setup_mailing_lists.sh)"
id "$USER_" >/dev/null 2>&1 || die "no $USER_ user (scripts/update/setup_mailing_lists.sh)"

as_engine() {
    runuser -u "$USER_" -- "$ENGINE" "$@"
}

case "${1:-}" in
sync)
    tmp=$(mktemp -d /etc/exim/.mailing_lists.XXXXXX) || die "mktemp failed"
    trap 'rm -rf "$tmp"' EXIT
    as_engine exim-map > "$tmp/.map" || die "could not read the lists"
    n=0
    while read -r dom name; do
        # the engine checks these too; exim reads the result as root
        printf '%s' "$dom" | grep -qxE '[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+' || continue
        printf '%s' "$name" | grep -qxE '[a-z0-9][a-z0-9._-]{0,63}' || continue
        echo "$name: $name" >> "$tmp/$dom"
        n=$((n + 1))
    done < "$tmp/.map"
    rm -f "$tmp/.map"
    mkdir -p "$MAPDIR" && chmod 0755 "$MAPDIR"
    keep=$(cd "$tmp" && ls -1)
    # write the new files, then drop the domains that have no list any more
    for f in "$tmp"/*; do
        [ -e "$f" ] || continue
        d=$(basename "$f")
        if ! cmp -s "$f" "$MAPDIR/$d"; then
            chmod 0644 "$f" && mv -f "$f" "$MAPDIR/$d.new.$$" && mv -f "$MAPDIR/$d.new.$$" "$MAPDIR/$d" \
                || die "could not write $MAPDIR/$d"
        fi
    done
    for f in "$MAPDIR"/*; do
        [ -e "$f" ] || continue
        d=$(basename "$f")
        printf '%s\n' "$keep" | grep -qxF "$d" || rm -f "$f"
    done
    echo "ok $n"
    ;;
engine)
    shift
    cmd=${1:-}
    case "$cmd" in
        held-approve|held-discard|held-reject|welcome|goodbye|confirm|unsubscribe|token|housekeeping|run|drop|archive-reindex|archive-remove|export) ;;
        archive-import)
            for a in "$@"; do
                case "$a" in
                    --numbers=*/../*|--numbers=/var/lib/reqad/mailing-lists/import/*/*) die "archive-import: bad numbers file" ;;
                    --numbers=/var/lib/reqad/mailing-lists/import/[0-9a-f]*.json) ;;
                    --numbers=*) die "archive-import reads numbers only from files in /var/lib/reqad/mailing-lists/import/" ;;
                esac
            done ;;
        import-scan|import)
            case "${2:-}" in
                /var/lib/reqad/mailing-lists/import/[0-9a-f]*.tar) ;;
                *) die "$cmd reads only files in /var/lib/reqad/mailing-lists/import/" ;;
            esac ;;
        *) die "engine command not allowed: $cmd" ;;
    esac
    shift
    as_engine "$cmd" "$@"
    ;;
*)
    die "usage: $0 sync | engine <command> [args]"
    ;;
esac
