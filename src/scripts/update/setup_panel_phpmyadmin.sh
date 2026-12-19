#!/bin/bash
# Large imports in the server panel's phpMyAdmin (2087 /phpmyadmin/).
#
# An import of a few hundred MB of SQL takes minutes. nginx waited only 60 s
# for the panel's PHP (no fastcgi_read_timeout in the 2087 server's .php
# location), answered 504 and the page looked as if it had restarted, while
# the import went on and held phpMyAdmin's session, so every reload waited
# behind it; at 300 s phpMyAdmin's own ExecTimeLimit stopped it half way.
#
# This script:
#   - adds `fastcgi_read_timeout 3600s; # reqad-panel-timeout` to the .php
#     location inside `location /` of the 2087 server (the panel's pages,
#     phpMyAdmin included; PHP's own max_execution_time still ends ordinary
#     pages after 30 s). A fastcgi_read_timeout set there by hand is kept;
#   - sets $cfg['ExecTimeLimit'] = 3500 in phpMyAdmin's config.inc.php (just
#     under nginx's hour, so phpMyAdmin stops first and says so), unless the
#     admin set one;
#   - makes the UploadDir / SaveDir folders config.inc.php names
#     (/var/lib/phpMyAdmin/upload, save) when they are missing: reqad 0750.
#
# Large dumps are better loaded with Databases > Import (a background job
# that feeds the file to mysql, app/functions/database_import.php); this only
# keeps phpMyAdmin from cutting the medium ones short.
#
# Runs on every update (post-install). Idempotent. Backs up the vhost to
# /var/lib/reqad/vhost-backups/ and puts it back if nginx -t fails.
#
# Usage: setup_panel_phpmyadmin.sh [--remove] [--dry-run]

[ "$(id -u)" -eq 0 ] || { echo "This script must be run as root"; exit 1; }

MODE=install
DRY=0
for a in "$@"; do
    case "$a" in
        --remove)  MODE=remove ;;
        --dry-run) DRY=1 ;;
        *) echo "usage: $0 [--remove] [--dry-run]"; exit 2 ;;
    esac
done

CONF_DIR=/etc/reqad/conf.d
NGINX_CONF=/etc/reqad/nginx.conf
PMA_CONF=/usr/local/reqad/public_html/phpmyadmin/config.inc.php
BACKUP_DIR=/var/lib/reqad/vhost-backups/panel-timeout-$(date +%Y%m%d%H%M%S)
TAG=reqad-panel-timeout

# ---- phpMyAdmin's own time limit and folders ---------------------------------
if [ -f "$PMA_CONF" ]; then
    if [ "$MODE" = remove ]; then
        if grep -q "$TAG" "$PMA_CONF"; then
            if [ "$DRY" = 1 ]; then echo "setup_panel_phpmyadmin: would remove ExecTimeLimit from $PMA_CONF"
            else sed -i "/$TAG/d" "$PMA_CONF"; echo "setup_panel_phpmyadmin: ExecTimeLimit removed from $PMA_CONF"; fi
        fi
    elif ! grep -qE "^[[:space:]]*\\\$cfg\[['\"]ExecTimeLimit['\"]\]" "$PMA_CONF"; then
        if [ "$DRY" = 1 ]; then
            echo "setup_panel_phpmyadmin: would set ExecTimeLimit = 3500 in $PMA_CONF"
        else
            # at the end (never before declare(strict_types=1), which must come
            # first); a file that ends with ?> gets it in front of that
            LINE="\$cfg['ExecTimeLimit'] = 3500; // $TAG: under the panel nginx's 3600 s (scripts/update/setup_panel_phpmyadmin.sh)"
            if tail -c 200 "$PMA_CONF" | grep -q '?>[[:space:]]*$'; then
                python3 - "$PMA_CONF" "$LINE" <<'PY'
import sys
p, line = sys.argv[1], sys.argv[2]
s = open(p).read()
i = s.rstrip().rfind('?>')
open(p, 'w').write(s[:i] + line + '\n' + s[i:])
PY
            else
                [ -n "$(tail -c 1 "$PMA_CONF")" ] && echo >> "$PMA_CONF"
                printf '%s\n' "$LINE" >> "$PMA_CONF"
            fi
            if command -v php >/dev/null 2>&1 && ! php -l "$PMA_CONF" >/dev/null 2>&1; then
                sed -i "/$TAG/d" "$PMA_CONF"
                echo "setup_panel_phpmyadmin: $PMA_CONF did not parse after the change, left as it was"
            else
                echo "setup_panel_phpmyadmin: ExecTimeLimit = 3500 in $PMA_CONF"
            fi
        fi
    fi
    if [ "$MODE" = install ] && [ "$DRY" = 0 ]; then
        for d in $(sed -nE "s/^[[:space:]]*\\\$cfg\[['\"](UploadDir|SaveDir)['\"]\][[:space:]]*=[[:space:]]*['\"](\/var\/lib\/phpMyAdmin\/[A-Za-z0-9_-]+)['\"].*/\2/p" "$PMA_CONF"); do
            [ -d "$d" ] && continue
            install -d -m 0755 -o root -g root /var/lib/phpMyAdmin
            install -d -m 0750 -o reqad -g reqad "$d"
            echo "setup_panel_phpmyadmin: made $d"
        done
    fi
fi

# ---- nginx: the 2087 server's .php location ----------------------------------
[ -d "$CONF_DIR" ] || { echo "setup_panel_phpmyadmin: no $CONF_DIR, nothing to do"; exit 0; }

# Files with a `location / {` that listen on 2087 (00-reqad-ips.conf of
# Hosting Pro also listens on 2087, only to refuse it).
VHOSTS=''
for f in $(grep -lE '^[[:space:]]*location[[:space:]]+/[[:space:]]*\{' "$CONF_DIR"/*.conf 2>/dev/null); do
    grep -qE '^[[:space:]]*listen[[:space:]][^;]*\b2087\b' "$f" && VHOSTS="$VHOSTS $f"
done
[ -n "$VHOSTS" ] || { echo "setup_panel_phpmyadmin: no panel vhost found in $CONF_DIR"; exit 0; }

TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT

python3 - "$TMP" "$MODE" $VHOSTS <<'PY'
import os, re, sys

tmp, mode, files = sys.argv[1], sys.argv[2], sys.argv[3:]
TAG = 'reqad-panel-timeout'
LINE = 'fastcgi_read_timeout 3600s; # ' + TAG + ': long phpMyAdmin imports (scripts/update/setup_panel_phpmyadmin.sh)'

def code(line):
    return re.sub(r'"(?:\\.|[^"\\])*"', '', line).split('#', 1)[0]

def delta(line):
    c = code(line)
    return c.count('{') - c.count('}')

def add(lines):
    servers, depth, start = [], 0, None
    for n, line in enumerate(lines):
        if depth == 0 and re.match(r'^\s*server\s*\{', code(line)):
            start = n
        depth += delta(line)
        if depth == 0 and start is not None:
            servers.append((start, n))
            start = None
    done = False
    for s, e in reversed(servers):
        depth, listen, root = 0, False, None
        for n in range(s, e + 1):
            if depth == 1:
                if re.match(r'^\s*listen\s[^;]*\b2087\b', code(lines[n])):
                    listen = True
                if root is None and re.match(r'^\s*location\s+/\s*\{', code(lines[n])):
                    root = n
            depth += delta(lines[n])
        if not listen or root is None:
            continue
        # the .php location directly inside location /
        depth, php = 0, None
        for n in range(root, e + 1):
            if depth == 1 and re.match(r'^\s*location\s+~\s+\S*php\S*\s*\{', code(lines[n])):
                php = n
                break
            depth += delta(lines[n])
            if depth == 0:
                break
        if php is None:
            continue
        depth, end = 0, None
        for n in range(php, e + 1):
            depth += delta(lines[n])
            if depth == 0:
                end = n
                break
        if end is None:
            continue
        if any(re.match(r'^\s*fastcgi_read_timeout\s', code(l)) for l in lines[php + 1:end]):
            continue    # one set by hand: nginx refuses a second
        ind = re.match(r'^(\s*)', lines[php]).group(1) + '    '
        lines[end:end] = [ind + LINE]
        done = True
    return lines, done

for path in files:
    old = open(path).read()
    lines = [l for l in old.split('\n') if TAG not in l]
    if mode == 'install':
        lines, ok = add(lines)
        if not ok:
            print(path + ': no .php location of its own in the 2087 server (or a timeout set by hand), left alone', file=sys.stderr)
    new = '\n'.join(lines)
    if new != old:
        open(os.path.join(tmp, os.path.basename(path)), 'w').write(new)
        print(path)
PY

CHANGED=$(ls -A "$TMP")
if [ -z "$CHANGED" ]; then
    echo "setup_panel_phpmyadmin: the panel vhost is up to date"
    exit 0
fi
if [ "$DRY" = 1 ]; then
    echo "setup_panel_phpmyadmin: would update $CHANGED (dry run)"
    for f in $CHANGED; do diff -u "$CONF_DIR/$f" "$TMP/$f"; done
    exit 0
fi

mkdir -p "$BACKUP_DIR"
for f in $CHANGED; do
    cp -a "$CONF_DIR/$f" "$BACKUP_DIR/"
    cat "$TMP/$f" > "$CONF_DIR/$f"     # keeps owner and mode
done

if nginx -t -c "$NGINX_CONF" >/dev/null 2>&1; then
    systemctl reload reqad
    echo "setup_panel_phpmyadmin: done ($MODE; backup in $BACKUP_DIR)"
else
    echo "setup_panel_phpmyadmin: nginx -t failed - restoring the previous vhost"
    nginx -t -c "$NGINX_CONF" 2>&1 | tail -5
    for f in $CHANGED; do cp -a "$BACKUP_DIR/$f" "$CONF_DIR/$f"; done
    systemctl reload reqad
    exit 1
fi
exit 0
