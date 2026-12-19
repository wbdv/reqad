#!/bin/bash
#
# setup_panel_terminal.sh - the server panel's Terminal page (2087, terminal=1)
# on Reqad's own terminal service instead of wetty.
#
#   1. systemd units reqad-panel-term.socket + reqad-panel-term@.service
#      (scripts/terminal/; an rpm that ships them in /usr/lib/systemd/system
#      wins, else they are copied to /etc/systemd/system), socket enabled.
#      Nothing runs until a terminal is opened: one root process per browser
#      terminal (bin/reqad-terminal serve).
#   2. The 2087 vhost(s) in /etc/reqad/conf.d: a `location = /terminal/ws`
#      between "# reqad-terminal BEGIN/END" INSIDE `location /`, so the panel's
#      login (auth_request or basic auth) covers the WebSocket too; wetty's
#      `location ^~ /wetty` block is taken out. nginx -t, put back on failure.
#   3. wetty retired: wetty.service stopped and disabled, a hand-made
#      /etc/systemd/system/wetty.service removed, the old shared target file
#      /run/reqad/terminal-target deleted. Node.js and /root/wetty are left for
#      the admin to remove (something else might use Node.js).
#
# Every update (post_reqad_install.sh); safe to re-run.
#
# Usage: setup_panel_terminal.sh [--dry-run|--remove]
#   --dry-run  show what would change
#   --remove   take the block out and stop the socket (the Terminal page then
#              says the service is not running)

[ "$(id -u)" -eq 0 ] || { echo "This script must be run as root"; exit 1; }

MODE=apply
case "$1" in
	--dry-run) MODE=dry ;;
	--remove)  MODE=remove ;;
	'') ;;
	*) echo "usage: $0 [--dry-run|--remove]"; exit 2 ;;
esac

APP=/usr/local/reqad
SRC=$APP/scripts/terminal
UNITS="reqad-panel-term.socket reqad-panel-term@.service"
CONF_DIR=/etc/reqad/conf.d
NGINX_CONF=/etc/reqad/nginx.conf
BACKUP_DIR=/var/lib/reqad/vhost-backups/panel-terminal-$(date +%Y%m%d%H%M%S)

say() { echo "setup_panel_terminal: $*"; }

# ---- 1. units -------------------------------------------------------------------
units_changed=0
if [ "$MODE" = remove ]; then
	systemctl disable --now reqad-panel-term.socket >/dev/null 2>&1 || true
	for u in $UNITS; do
		if [ -f /etc/systemd/system/$u ]; then rm -f /etc/systemd/system/$u; units_changed=1; fi
	done
	[ $units_changed = 1 ] && systemctl daemon-reload
	say "terminal socket stopped"
else
	chmod 0755 $APP/bin/reqad-terminal 2>/dev/null
	for u in $UNITS; do
		[ -f /usr/lib/systemd/system/$u ] && continue
		if ! cmp -s "$SRC/$u" /etc/systemd/system/$u; then
			if [ "$MODE" = dry ]; then
				say "would install /etc/systemd/system/$u"
			else
				install -m 0644 -o root -g root "$SRC/$u" /etc/systemd/system/$u
				units_changed=1
			fi
		fi
	done
	if [ "$MODE" = apply ]; then
		[ $units_changed = 1 ] && systemctl daemon-reload && say "units installed"
		if ! systemctl is-enabled --quiet reqad-panel-term.socket || ! systemctl is-active --quiet reqad-panel-term.socket; then
			systemctl enable --now reqad-panel-term.socket >/dev/null 2>&1 \
				&& say "reqad-panel-term.socket enabled" \
				|| say "WARNING: reqad-panel-term.socket did not start (journalctl -u reqad-panel-term.socket)"
		fi
	fi
fi

# ---- 2. the 2087 vhost(s) ---------------------------------------------------------
# files with a `location / {` that listen on 2087 (not 00-reqad-ips.conf of
# Hosting Pro, which only refuses the extra addresses, nor the 2083 panel's)
VHOSTS=$(for f in $(grep -lE '^[[:space:]]*location[[:space:]]+/[[:space:]]*\{' "$CONF_DIR"/*.conf 2>/dev/null); do
	grep -qE '^[[:space:]]*listen[[:space:]][^;]*\b2087\b' "$f" && echo "$f"; done)

if [ -z "$VHOSTS" ]; then
	say "no 2087 panel vhost in $CONF_DIR"
else
	TMP=$(mktemp -d /tmp/reqad-term.XXXXXX)
	trap 'rm -rf "$TMP"' EXIT
	changed=""
	for f in $VHOSTS; do
		/usr/libexec/platform-python -I - "$MODE" "$f" "$TMP/$(basename "$f")" <<'PY'
import re, sys

mode, src, dst = sys.argv[1], sys.argv[2], sys.argv[3]
lines = open(src).read().split('\n')

BLOCK = '''# reqad-terminal BEGIN - managed by scripts/update/setup_panel_terminal.sh
# Terminal page: the browser's WebSocket goes to the terminal service
# (reqad-panel-term.socket), which takes the single-use ticket in ?t=.
# Inside location / so the panel's login covers it.
location = /terminal/ws {
    proxy_pass http://unix:/run/reqad-term/term.sock:;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host $http_host;
    proxy_set_header Origin $http_origin;
    proxy_buffering off;
    proxy_read_timeout 120s;
    proxy_send_timeout 120s;
}
# reqad-terminal END'''

def braces(line):
    line = re.sub(r'"(?:\\.|[^"\\])*"', '', line).split('#', 1)[0]
    return line.count('{') - line.count('}')

def block_end(ls, start):
    """Index of the line that closes the block opened on ls[start], or -1."""
    depth, opened = 0, False
    for i in range(start, len(ls)):
        b = braces(ls[i])
        depth += b
        if depth > 0:
            opened = True
        elif i == start and '{' in ls[i].split('#', 1)[0]:
            return i                        # opened and closed on one line
        if opened and depth <= 0:
            return i
    return -1

# take out our own block (it is put back below) and wetty's location
out, i, skip = [], 0, False
while i < len(lines):
    l = lines[i]
    if 'reqad-terminal BEGIN' in l:
        skip = True
    if skip:
        if 'reqad-terminal END' in l:
            skip = False
        i += 1
        continue
    if re.match(r'^\s*location\s+\^~\s*/wetty\b', l):
        e = block_end(lines, i)
        if e < 0:
            sys.exit('unclosed /wetty block in ' + src)
        i = e + 1
        if i < len(lines) and lines[i].strip() == '' and out and out[-1].strip() == '':
            i += 1
        continue
    out.append(l)
    i += 1
lines = out

if mode != 'remove':
    # the 2087 server, then its `location / {`
    placed = False
    i = 0
    while i < len(lines) and not placed:
        if re.match(r'^\s*server\s*\{', lines[i]):
            e = block_end(lines, i)
            if e < 0:
                sys.exit('unclosed server block in ' + src)
            body = lines[i:e + 1]
            if any(re.match(r'^\s*listen\s[^;]*\b2087\b', b) for b in body):
                for j in range(i + 1, e):
                    m = re.match(r'^(\s*)location\s+/\s*\{', lines[j])
                    if m:
                        le = block_end(lines, j)
                        if le < 0:
                            sys.exit('unclosed location / in ' + src)
                        inner = ''
                        for k in range(j + 1, le):
                            if lines[k].strip():
                                inner = re.match(r'^(\s*)', lines[k]).group(1)
                                break
                        inner = inner or re.match(r'^(\s*)', lines[j]).group(1) + '    '
                        new = ([''] if lines[le - 1].strip() != '' else []) + [inner + b if b else b for b in BLOCK.split('\n')]
                        lines[le:le] = new
                        placed = True
                        break
            i = e + 1
            continue
        i += 1
    if not placed:
        sys.exit('no `location / {` in the 2087 server of ' + src)

open(dst, 'w').write('\n'.join(lines))
PY
		[ $? -eq 0 ] || { say "WARNING: could not edit $f - left as it is"; continue; }
		if ! cmp -s "$f" "$TMP/$(basename "$f")"; then
			changed="$changed $f"
			if [ "$MODE" = dry ]; then
				diff -u "$f" "$TMP/$(basename "$f")"
			fi
		fi
	done

	if [ -n "$changed" ] && [ "$MODE" != dry ]; then
		mkdir -p "$BACKUP_DIR"
		for f in $changed; do
			cp -a "$f" "$BACKUP_DIR/"
			cat "$TMP/$(basename "$f")" > "$f"
		done
		if nginx -t -c "$NGINX_CONF" >/dev/null 2>&1; then
			systemctl reload reqad
			say "panel vhost updated:$changed (backup in $BACKUP_DIR)"
		else
			say "WARNING: nginx -t failed - putting the vhost back"
			nginx -t -c "$NGINX_CONF" 2>&1 | tail -5
			for f in $changed; do cp -a "$BACKUP_DIR/$(basename "$f")" "$f"; done
		fi
	elif [ -z "$changed" ]; then
		[ "$MODE" = dry ] && say "vhost already right"
	fi
fi

# ---- 3. retire wetty ------------------------------------------------------------
if [ "$MODE" = dry ]; then
	if systemctl is-enabled --quiet wetty 2>/dev/null || systemctl is-active --quiet wetty 2>/dev/null; then
		say "would stop and disable wetty"
	fi
	exit 0
fi
[ "$MODE" = remove ] && exit 0

if [ -n "$(systemctl list-unit-files wetty.service --no-legend 2>/dev/null)" ]; then
	if systemctl is-enabled --quiet wetty 2>/dev/null || systemctl is-active --quiet wetty 2>/dev/null; then
		systemctl disable --now wetty >/dev/null 2>&1
		say "wetty stopped and disabled (the Terminal page no longer uses it)"
		if [ -d /root/wetty ] || rpm -q nodejs >/dev/null 2>&1; then
			say "Node.js was installed for wetty only. When nothing else on this server uses it:"
			say "  dnf remove nodejs; rm -rf /root/wetty /etc/yum.repos.d/nodesource-*.repo"
		fi
	fi
	if [ -f /etc/systemd/system/wetty.service ] && grep -q wetty /etc/systemd/system/wetty.service; then
		rm -f /etc/systemd/system/wetty.service
		systemctl daemon-reload
	fi
fi
rm -f /run/reqad/terminal-target
exit 0
