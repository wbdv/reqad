#!/bin/bash
# A Reqad page instead of nginx's bare "500 Internal Server Error" on the
# panel (port 2087) while its PHP is not answering - mostly during an update,
# when the post-install restarts reqad-php-fpm several times.
#
# Why a 500: every panel page first asks PHP whether the visitor is signed in
# (auth_request /_reqad_auth); when PHP-FPM is down that check fails and nginx
# answers 500 itself. A page PHP serves directly gives 502 / 504.
#
# The 2087 server (the one with a `listen ... 2087`) gets, between the
# markers "# reqad-panel-errors BEGIN/END":
#   - at server level: error_page 500 502 503 504 + an internal location
#     serving /usr/share/reqad/error-pages/panel-unavailable.html
#     (the page reloads itself every 5 s);
#   - inside `location /`: the same error_page line, because that location
#     has an error_page of its own (401 -> login) and nginx then ignores the
#     server-level ones there.
# Only errors nginx makes itself get the page: fastcgi_intercept_errors stays
# off, so a 500 from the panel's own PHP still comes through as it is.
# The page is served from /usr/share (root 0644), not /usr/local/reqad, so it
# is there even while the rpm replaces the panel's files.
#
# Runs on every update (post-install, before setup_reqad_fpm.sh restarts the
# panel's PHP). Idempotent: the blocks are rewritten each run. Backs up the
# vhost to /var/lib/reqad/vhost-backups/ and puts it back if nginx -t fails.
#
# Usage: setup_panel_error_page.sh [--remove] [--dry-run]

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
SRC=/usr/local/reqad/scripts/templates/error-pages/panel-unavailable.html
PAGES=/usr/share/reqad/error-pages
BACKUP_DIR=/var/lib/reqad/vhost-backups/panel-errors-$(date +%Y%m%d%H%M%S)

[ -d "$CONF_DIR" ] || { echo "setup_panel_error_page: no $CONF_DIR, nothing to do"; exit 0; }
if [ "$MODE" = install ] && [ ! -f "$SRC" ]; then
    echo "setup_panel_error_page: $SRC missing, skipping"; exit 0
fi

# Files with a `location / {` that listen on 2087 (00-reqad-ips.conf of
# Hosting Pro also listens on 2087, only to refuse it).
VHOSTS=''
for f in $(grep -lE '^[[:space:]]*location[[:space:]]+/[[:space:]]*\{' "$CONF_DIR"/*.conf 2>/dev/null); do
    grep -qE '^[[:space:]]*listen[[:space:]][^;]*\b2087\b' "$f" && VHOSTS="$VHOSTS $f"
done
[ -n "$VHOSTS" ] || { echo "setup_panel_error_page: no panel vhost found in $CONF_DIR"; exit 0; }

# The page first: the vhost must never point at a file that is not there.
if [ "$MODE" = install ] && [ "$DRY" = 0 ]; then
    install -d -m 0755 -o root -g root /usr/share/reqad "$PAGES"
    install -m 0644 -o root -g root "$SRC" "$PAGES/panel-unavailable.html"
fi

TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT

python3 - "$TMP" "$MODE" "$PAGES/panel-unavailable.html" $VHOSTS <<'PY'
import os, re, sys

tmp, mode, page, files = sys.argv[1], sys.argv[2], sys.argv[3], sys.argv[4:]

TAG = 'reqad-panel-errors'
ERR = 'error_page 500 502 503 504 /reqad-error/panel.html;'
SERVER_BLOCK = '''{i}# reqad-panel-errors BEGIN - managed by scripts/update/setup_panel_error_page.sh
{i}# Errors nginx makes itself (the panel's PHP restarting during an update)
{i}# show a page that tries again by itself, not nginx's bare 500/502.
{i}''' + ERR + '''
{i}location = /reqad-error/panel.html {{
{i}    internal;
{i}    alias ''' + page + ''';
{i}    add_header Cache-Control "no-store" always;
{i}    add_header Retry-After 5 always;
{i}}}
{i}# reqad-panel-errors END
'''
ROOT_BLOCK = '''{i}# reqad-panel-errors BEGIN - location / has its own error_page (401), so it is repeated here
{i}''' + ERR + '''
{i}# reqad-panel-errors END
'''

def code(line):
    return re.sub(r'"(?:\\.|[^"\\])*"', '', line).split('#', 1)[0]

def delta(line):
    c = code(line)
    return c.count('{') - c.count('}')

def strip(lines):
    out, skip, eat_blank = [], False, False
    for line in lines:
        if TAG + ' BEGIN' in line:
            skip = True
            eat_blank = 'managed by' in line    # the server block is followed by one blank line
            continue
        if skip:
            if TAG + ' END' in line:
                skip = False
            continue
        if eat_blank:
            eat_blank = False
            if line.strip() == '':
                continue
        out.append(line)
    return out

def add(lines):
    # the server with a direct `listen ... 2087`, and its direct `location / {`
    out, depth, srv_start, servers = [], 0, None, []
    for n, line in enumerate(lines):
        if depth == 0 and re.match(r'^\s*server\s*\{', code(line)):
            srv_start = n
        depth += delta(line)
        if depth == 0 and srv_start is not None:
            servers.append((srv_start, n))
            srv_start = None
    for s, e in servers:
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
        ind = re.match(r'^(\s*)', lines[root]).group(1)
        inner = re.match(r'^(\s*)', lines[root + 1]).group(1) if root + 1 <= e else ind + '    '
        if len(inner) <= len(ind):
            inner = ind + '    '
        # after the reqad-auth-web block of location / when there is one
        at = root + 1
        n = root + 1
        while n < e and (lines[n].strip() == '' or lines[n].lstrip().startswith('#') or 'reqad-auth-web' in lines[n]
                         or re.match(r'^\s*(auth_request|error_page)\s', code(lines[n]))):
            if 'reqad-auth-web END' in lines[n]:
                at = n + 1
                break
            n += 1
        lines[at:at] = ROOT_BLOCK.format(i=inner).splitlines()
        lines[root:root] = SERVER_BLOCK.format(i=ind).splitlines() + ['']
        return lines, True
    return lines, False

for path in files:
    old = open(path).read()
    lines = strip(old.split('\n'))
    if mode == 'install':
        lines, ok = add(lines)
        if not ok:
            print(path + ': no `location /` in its 2087 server, left alone', file=sys.stderr)
            continue
    new = '\n'.join(lines)
    if new != old:
        open(os.path.join(tmp, os.path.basename(path)), 'w').write(new)
        print(path)
PY

CHANGED=$(ls -A "$TMP")
if [ -z "$CHANGED" ]; then
    echo "setup_panel_error_page: the panel vhost is up to date"
    exit 0
fi
if [ "$DRY" = 1 ]; then
    echo "setup_panel_error_page: would update $CHANGED (dry run)"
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
    echo "setup_panel_error_page: done ($MODE; backup in $BACKUP_DIR)"
else
    echo "setup_panel_error_page: nginx -t failed - restoring the previous vhost"
    nginx -t -c "$NGINX_CONF" 2>&1 | tail -5
    for f in $CHANGED; do cp -a "$BACKUP_DIR/$f" "$CONF_DIR/$f"; done
    systemctl reload reqad
    exit 1
fi
[ "$MODE" = remove ] && rm -f "$PAGES/panel-unavailable.html"
exit 0
