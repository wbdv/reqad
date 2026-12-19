#!/bin/bash
# certbot's renewals: note per certificate how each attempt went.
#
# certbot-renew.timer runs `certbot renew` twice a day; what went wrong for a
# certificate is only in that run's output (the journal, kept a few days on a
# busy server) and in certbot's own logs (rotated at every certbot call). This
# adds a drop-in to certbot-renew.service whose ExecStopPost runs
# `reqad ssl certbot-record` after every run: it reads the run's lines and
# keeps, per certificate, the last attempt and the reason it failed (setting
# ssl-certbot), shown on 2087's SSL page and by `reqad ssl certbot`. It also
# reloads the web server when a certificate without an installer was renewed
# (wildcards through DNS-01): certbot does not, so the site kept serving the
# old one. Then it notes what the journal still has. Idempotent.
#
# Usage: setup_certbot_renew_record.sh [--dry-run] [--remove]
set -uo pipefail
export LC_ALL=C

UNIT=certbot-renew.service
DIR=/etc/systemd/system/$UNIT.d
CONF=$DIR/reqad-record.conf
REQAD=/usr/local/reqad/bin/reqad
DRY=0
REMOVE=0
for a in "$@"; do
    case "$a" in
        --dry-run) DRY=1 ;;
        --remove)  REMOVE=1 ;;
        *) echo "usage: $0 [--dry-run] [--remove]" >&2; exit 2 ;;
    esac
done

if [ $REMOVE -eq 1 ]; then
    [ -f "$CONF" ] || exit 0
    if [ $DRY -eq 1 ]; then echo "  would remove $CONF"; exit 0; fi
    rm -f "$CONF"
    rmdir "$DIR" 2>/dev/null
    systemctl daemon-reload
    echo "  certbot renewals are no longer noted"
    exit 0
fi

if ! systemctl cat "$UNIT" >/dev/null 2>&1; then
    echo "  $UNIT not installed, nothing to do"
    exit 0
fi

WANT="# Reqad: note how each certificate's renewal went (setup_certbot_renew_record.sh)
[Service]
ExecStopPost=-$REQAD ssl certbot-record --quiet"

if [ "$(cat "$CONF" 2>/dev/null)" != "$WANT" ]; then
    if [ $DRY -eq 1 ]; then
        echo "  would write $CONF"
        exit 0
    fi
    mkdir -p "$DIR"
    printf '%s\n' "$WANT" > "$CONF"
    chmod 0644 "$CONF"
    systemctl daemon-reload
    echo "  certbot renewals are noted after every run ($CONF)"
fi
[ $DRY -eq 1 ] && exit 0

# what the journal still has of earlier runs
[ -x "$REQAD" ] && "$REQAD" ssl certbot-record --quiet >/dev/null 2>&1
exit 0
