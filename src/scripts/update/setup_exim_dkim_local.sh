#!/bin/bash
# DKIM-sign the mail that sites and scripts send from the server itself.
#
# Exim signs outgoing mail for the domain of the envelope sender (DKIM_DOMAIN,
# a lookup in /etc/exim/domains/). Mail a site sends with PHP mail() or a
# script with sendmail has the envelope sender <account>@<hostname>, and the
# hostname is not a mail domain, so that mail left UNSIGNED: Gmail refuses it
# ("Gmail requires all senders to authenticate with either SPF or DKIM"), and
# a From domain with a DMARC policy fails it.
#
# The DKIM_DOMAIN macro becomes, in this order:
#   1. the envelope sender's domain when it is a mail domain here (as before);
#   2. no envelope sender (bounces, auto-replies): the From: domain (as before);
#   3. envelope sender at the hostname, sent by an account (sender_ident): the
#      From: domain, but only when /etc/exim/userdomains gives that domain to
#      the same account - an account never signs for another one's domain;
#   4. otherwise, envelope sender at the hostname: the hostname itself, when
#      /etc/exim/keys/<hostname>.private.key exists (made here if missing).
# Anything else stays unsigned, as before. The dsearch keeps gating 1-3: only
# domains this server hosts are signed, and it untaints the key path.
#
# The hostname needs its DKIM record (default._domainkey.<hostname>) and an
# SPF record in DNS: they are printed at the end. Until then its signature
# counts as none, which is what that mail had before.
#
# Idempotent: the macro sits between "# BEGIN/END reqad-dkim-domain" lines and
# is rewritten only when it differs. Validated with `exim -bV -C` on a
# root-owned scratch copy before it is installed. Works on the Reqad config;
# a config without a DKIM_DOMAIN line (stock exim, email=0) is left alone.
#
# Usage:  bash /usr/local/reqad/scripts/update/setup_exim_dkim_local.sh [--dry-run] [exim.conf]
#         (no path = /etc/exim/exim.conf: the hostname key is made and exim is
#         reloaded on success)

set -u
export LC_ALL=C

LIVE=/etc/exim/exim.conf
KEYS=/etc/exim/keys
DRY=0
TARGET=$LIVE
for a in "$@"; do
    case "$a" in
        --dry-run) DRY=1 ;;
        -*) echo "Usage: $0 [--dry-run] [exim.conf]" >&2; exit 2 ;;
        *) TARGET=$a ;;
    esac
done
STAMP=$(date +%Y%m%d-%H%M%S)

[ -f "$TARGET" ] || { echo "No $TARGET - nothing to do."; exit 0; }
if ! grep -qE '^DKIM_DOMAIN[[:space:]]*=' "$TARGET" && ! grep -q '^# BEGIN reqad-dkim-domain' "$TARGET"; then
    echo "No DKIM_DOMAIN macro in $TARGET - nothing to do."; exit 0
fi

# The macro, one line (exim macros cannot be split in a dsearch default).
MACRO='DKIM_DOMAIN = ${lookup{${lc:${if def:sender_address_domain {${if and{{eq{$sender_address_domain}{$primary_hostname}}{!eq{$sender_ident}{}}{eq{${lookup{${lc:${domain:$h_From:}}}lsearch{/etc/exim/userdomains}}}{$sender_ident}}} {${domain:$h_From:}}{$sender_address_domain}}} {${domain:$h_From:}}}}}dsearch{/etc/exim/domains/}{$value}{${if and{{eq{$sender_address_domain}{$primary_hostname}}{exists{/etc/exim/keys/${primary_hostname}.private.key}}}{$primary_hostname}}}}'

BLOCK=$(cat <<EOF
# BEGIN reqad-dkim-domain (scripts/update/setup_exim_dkim_local.sh)
# Domain to sign with: the envelope sender's, else (bounces) the From: one;
# site mail (<account>@<hostname>) gets its From: domain when that domain is
# the same account's, else the hostname's key.
$MACRO
# END reqad-dkim-domain
EOF
)

CAND=$(mktemp) || exit 1
BLK=$(mktemp) || exit 1
trap 'rm -f "$CAND" "$BLK"' EXIT
printf '%s\n' "$BLOCK" > "$BLK"

# Replace the block, or else the first DKIM_DOMAIN line, with the block; drop
# any further DKIM_DOMAIN line (a second definition would win).
awk -v blk="$BLK" '
function emit(   l) { while ((getline l < blk) > 0) print l; close(blk); done = 1 }
/^# BEGIN reqad-dkim-domain/ { inb = 1; if (!done) emit(); next }
inb { if ($0 ~ /^# END reqad-dkim-domain/) inb = 0; next }
/^DKIM_DOMAIN[[:space:]]*=/ { if (!done) emit(); next }
{ print }
' "$TARGET" > "$CAND" || { echo "ERROR: could not rewrite $TARGET" >&2; exit 1; }

for s in routers transports; do
    if grep -qE "^begin[[:space:]]+$s" "$TARGET" && ! grep -qE "^begin[[:space:]]+$s" "$CAND"; then
        echo "ERROR: 'begin $s' missing from the candidate config, nothing changed" >&2; exit 1
    fi
done
[ "$(grep -c '^DKIM_DOMAIN' "$CAND")" -eq 1 ] || { echo "ERROR: the candidate config does not have exactly one DKIM_DOMAIN, nothing changed" >&2; exit 1; }

HOST=$(exim -bP primary_hostname 2>/dev/null | sed -E 's/^primary_hostname[[:space:]]*=[[:space:]]*//')

if cmp -s "$CAND" "$TARGET"; then
    echo "$TARGET already signs site mail - config unchanged."
    CHANGED=0
elif [ $DRY -eq 1 ]; then
    diff -u "$TARGET" "$CAND"
    exit 0
else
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
    cp -a "$TARGET" "$TARGET.bak-dkimlocal-$STAMP"
    cat "$CAND" > "$TARGET"
    echo "Site mail is now DKIM-signed by $TARGET (backup: $TARGET.bak-dkimlocal-$STAMP)"
    CHANGED=1
fi

[ "$TARGET" = "$LIVE" ] && [ $DRY -eq 0 ] || exit 0

# The hostname's own key, for mail no account domain can sign (cron, root).
if [ -n "$HOST" ] && [ -d "$KEYS" ] && [ ! -f "$KEYS/$HOST.private.key" ]; then
    if openssl genrsa -out "$KEYS/$HOST.private.key" 2048 2>/dev/null \
       && openssl rsa -in "$KEYS/$HOST.private.key" -out "$KEYS/$HOST.public.key" -pubout -outform PEM 2>/dev/null; then
        chown exim:mail "$KEYS/$HOST.private.key" "$KEYS/$HOST.public.key"
        chmod 0640 "$KEYS/$HOST.private.key"; chmod 0644 "$KEYS/$HOST.public.key"
        echo "Made the DKIM key of $HOST."
    else
        rm -f "$KEYS/$HOST.private.key" "$KEYS/$HOST.public.key"
        echo "WARNING: could not make the DKIM key of $HOST; its mail stays unsigned." >&2
    fi
fi

if [ $CHANGED -eq 1 ]; then
    systemctl reload exim 2>/dev/null || systemctl restart exim 2>/dev/null \
        || { echo "WARNING: could not reload exim - do it by hand." >&2; exit 1; }
    echo "exim reloaded."
fi

# The hostname's DNS records, when they are not there yet.
if [ -n "$HOST" ] && [ -f "$KEYS/$HOST.public.key" ] && command -v dig >/dev/null 2>&1; then
    PK=$(grep -v -- '-----' "$KEYS/$HOST.public.key" | tr -d '\n')
    HAVE=$(dig +short +time=3 +tries=1 TXT "default._domainkey.$HOST" 2>/dev/null | tr -d '" \n' | sed -E 's/.*p=//; s/;.*//')
    SPF=$(dig +short +time=3 +tries=1 TXT "$HOST" 2>/dev/null | grep -ci 'v=spf1')
    if [ "$HAVE" != "$PK" ] || [ "$SPF" -eq 0 ]; then
        echo "Add to the DNS of $HOST (mail the server sends as <user>@$HOST):"
        [ "$HAVE" != "$PK" ] && echo "  default._domainkey.$HOST.  TXT  \"v=DKIM1; k=rsa; p=$PK\""
        [ "$SPF" -eq 0 ] && echo "  $HOST.  TXT  \"v=spf1 +a ~all\""
    fi
fi
exit 0
