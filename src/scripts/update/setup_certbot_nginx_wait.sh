#!/bin/bash
# certbot --nginx: wait long enough after its nginx reload.
#
# For an http-01 check certbot adds the challenge to the site's vhost, reloads
# nginx and waits --nginx-sleep-seconds (default 1) before asking Let's
# Encrypt to look. A reload keeps the old workers answering until the new
# configuration is loaded; on a server with a few hundred sites (and
# ModSecurity) that takes longer than a second, so Let's Encrypt is often
# answered by the old configuration: the site's http->https redirect, then a
# 403 from the https server ("Invalid response ... 403"). The same site then
# passes on another try.
#
# This sets nginx-sleep-seconds in /etc/letsencrypt/cli.ini (read by every
# certbot run, renewals included) from how long `nginx -t` takes here: twice
# that plus one second, at least 2, at most 15. A line set by hand (without
# this script's comment above it) is kept. Runs on every update; idempotent.
#
# Usage: setup_certbot_nginx_wait.sh [--dry-run]
set -uo pipefail
export LC_ALL=C

CLI=/etc/letsencrypt/cli.ini
NOTE='# reqad: wait for nginx to load its configuration (setup_certbot_nginx_wait.sh)'
DRY=0
[ "${1:-}" = "--dry-run" ] && DRY=1

command -v certbot >/dev/null 2>&1 || { echo "  certbot not installed, nothing to do"; exit 0; }
command -v nginx >/dev/null 2>&1 || { echo "  nginx not installed, nothing to do"; exit 0; }

# a value set by hand stays
if [ -f "$CLI" ] && grep -qE '^[[:space:]]*nginx-sleep-seconds[[:space:]]*=' "$CLI" \
   && ! grep -B1 -E '^[[:space:]]*nginx-sleep-seconds[[:space:]]*=' "$CLI" | grep -qF "$NOTE"; then
    echo "  nginx-sleep-seconds is set by hand in $CLI, left as it is"
    exit 0
fi

# how long nginx takes to read its configuration (best of 2)
best=""
for i in 1 2; do
    s=$(date +%s%N)
    nginx -t >/dev/null 2>&1 || { echo "  nginx -t fails, $CLI not changed"; exit 0; }
    e=$(date +%s%N)
    ms=$(( (e - s) / 1000000 ))
    if [ -z "$best" ] || [ "$ms" -lt "$best" ]; then best=$ms; fi
done
secs=$(( (best * 2 + 999) / 1000 + 1 ))
[ "$secs" -lt 2 ] && secs=2
[ "$secs" -gt 15 ] && secs=15

cur=""
[ -f "$CLI" ] && cur=$(sed -n 's/^[[:space:]]*nginx-sleep-seconds[[:space:]]*=[[:space:]]*\([0-9]*\).*/\1/p' "$CLI" | head -n1)
if [ "$cur" = "$secs" ]; then
    exit 0
fi
if [ $DRY -eq 1 ]; then
    echo "  nginx -t takes ${best} ms: nginx-sleep-seconds would be $secs (now: ${cur:-1, the default})"
    exit 0
fi

mkdir -p /etc/letsencrypt
tmp=$(mktemp) || exit 1
if [ -f "$CLI" ]; then
    # drop our old lines, keep everything else
    awk -v note="$NOTE" '
        $0 == note { skip = 1; next }
        skip && /^[[:space:]]*nginx-sleep-seconds[[:space:]]*=/ { skip = 0; next }
        { skip = 0; print }' "$CLI" > "$tmp"
fi
[ -s "$tmp" ] && [ -n "$(tail -c1 "$tmp")" ] && echo >> "$tmp"
printf '%s\nnginx-sleep-seconds = %s\n' "$NOTE" "$secs" >> "$tmp"
if [ -f "$CLI" ]; then
    cat "$tmp" > "$CLI"          # keeps owner and mode
else
    install -m 0644 "$tmp" "$CLI"
fi
rm -f "$tmp"
echo "  certbot waits ${secs} s after reloading nginx (nginx -t takes ${best} ms)"
exit 0
