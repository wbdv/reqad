#!/bin/bash
# Mailing lists (Reqad's own list manager, in place of cPanel's Mailman 2).
#
# Sets up everything the engine needs; the lists themselves are made by the
# panel / `reqad mailing-list`:
#
#   - system user `reqadlist` (no shell, no sudo): the engine runs as it, so
#     mail from the internet is never parsed by root or by the panel user
#   - /usr/local/bin/reqad-mailing-list, root 0755: a copy of
#     bin/reqad-mailing-list (reqadlist cannot enter /usr/local/reqad)
#   - /var/lib/reqad/mailing-lists (reqadlist:reqad 2770) with lists.db,
#     made / brought up to date by `reqad-mailing-list init`
#   - systemd: reqad-mailing-list-run.path/.service (delivers queued posts)
#     and reqad-mailing-list-housekeeping.timer/.service (every 10 minutes),
#     from scripts/mail/lists/
#   - exim: a router before the local ones (before refuse_incoming, else
#     virtual_autoreply, else forwards) that takes every address in
#     /etc/exim/mailing_lists/<domain> with the suffixes -request, -owner,
#     -admin, -bounces[+...], -confirm[+...], -join, -leave, -subscribe,
#     -unsubscribe, and a pipe transport to the engine as reqadlist. The map
#     folder is written only by scripts/mail/mailing-list-helper.sh (sync).
#     Both are marker blocks, stripped and rebuilt on every run, validated
#     with `exim -bV -C` on a root-owned scratch copy before they go in.
#   - the send-limits ACL lets reqadlist submit with sendmail (it is in
#     setup_mail_limits.sh's list; that script is run again when the live
#     exim.conf has the older line)
#   - the list pages at /mailman/... and /pipermail/... on every site, where
#     Mailman had them (list info + subscribe, confirm, one-click unsubscribe,
#     member options, archive): reqad-mailing-list-web.socket (Accept=yes,
#     /run/reqad-mailing-lists/web.sock) starts the engine's `web` command as
#     reqadlist for each request. nginx: /etc/nginx/reqad-mailing-lists.conf
#     (two `location ^~` blocks), included at server level by every site
#     (templates, scripts/adddomain; added here after the server-level `root`
#     line of the sites that lack it, put back when `nginx -t` fails). Apache
#     in front: /etc/httpd/conf.d/reqad-mailing-lists.conf (<Location> +
#     ProxyPass, every vhost inherits it), checked with `httpd -t`.
#
# Off by default: only with mailinglists=1 (and email=1) in
# etc/server-software.ini. While off it sets nothing up, and when it finds an
# earlier setup it takes it out as --remove does (no services running, no
# router, no pages; lists.db, the archives and the reqadlist user stay, so
# turning it on again brings the lists back as they were).
#
# Idempotent. Does nothing on a server without exim.
#
# Usage:  bash /usr/local/reqad/scripts/update/setup_mailing_lists.sh [--dry-run] [--remove] [exim.conf]
#         --dry-run  show the exim.conf change, change nothing
#         --remove   take the router, transport, units and pages out (lists.db
#                    and the archives stay; the sites keep their include line,
#                    the snippet is emptied). While mailinglists=1 the next
#                    update sets them up again: set mailinglists=0 to keep
#                    them out.
#         (no exim.conf path = /etc/exim/exim.conf, and exim is reloaded)

set -u
export LC_ALL=C

DRY=0; REMOVE=0
while [ $# -gt 0 ]; do
    case "$1" in
        --dry-run) DRY=1; shift ;;
        --remove)  REMOVE=1; shift ;;
        *) break ;;
    esac
done
LIVE=/etc/exim/exim.conf
TARGET=${1:-$LIVE}
APP=/usr/local/reqad
SRC_ENGINE=$APP/bin/reqad-mailing-list
ENGINE=/usr/local/bin/reqad-mailing-list
DATA=/var/lib/reqad/mailing-lists
MAPDIR=/etc/exim/mailing_lists
UNITS_SRC=$APP/scripts/mail/lists
UNITS="reqad-mailing-list-run.path reqad-mailing-list-run.service reqad-mailing-list-housekeeping.service reqad-mailing-list-housekeeping.timer reqad-mailing-list-web.socket reqad-mailing-list-web@.service"
NGX_SNIPPET=/etc/nginx/reqad-mailing-lists.conf
HTTPD_CONF=/etc/httpd/conf.d/reqad-mailing-lists.conf
SOCK=/run/reqad-mailing-lists/web.sock
STAMP=$(date +%Y%m%d%H%M%S)

[ "$(id -u)" -eq 0 ] || { echo "ERROR: must run as root" >&2; exit 1; }
[ -f "$TARGET" ] || { echo "No $TARGET - no exim, nothing to do."; exit 0; }
grep -qE '^(virtual_autoreply|forwards):[[:space:]]*$' "$TARGET" || {
    echo "No virtual_autoreply or forwards router in $TARGET - not a Reqad exim.conf, left alone."; exit 0; }
grep -qE '^address_pipe:[[:space:]]*$' "$TARGET" || {
    echo "No address_pipe transport in $TARGET - not a Reqad exim.conf, left alone."; exit 0; }

# ── the switch: mailinglists=1 (and email=1) in server-software.ini ─────────
INI=$APP/etc/server-software.ini
ini_flag() {
    [ -f "$INI" ] || return 0
    sed -n "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*\([0-9]*\).*/\1/p" "$INI" | tail -1
}
if [ $REMOVE -eq 0 ] && { [ "$(ini_flag mailinglists)" != 1 ] || [ "$(ini_flag email)" != 1 ]; }; then
    if [ -f /etc/systemd/system/reqad-mailing-list-run.path ] || grep -q '^reqad_mailing_lists:' "$TARGET" \
       || grep -q 'proxy_pass' "$NGX_SNIPPET" 2>/dev/null || [ -f "$HTTPD_CONF" ]; then
        echo "Mailing lists are turned off (mailinglists=1 and email=1 in $INI turn them on):"
        echo "taking their services, exim router and pages out; the lists and archives stay."
        REMOVE=1
    else
        echo "Mailing lists are turned off (mailinglists=1 in $INI turns them on) - nothing to do."
        exit 0
    fi
fi

# ── web pages: nginx snippet + site includes, or Apache's <Location> ────────
ngx_snippet() {   # $1 = on | off
    local tmp
    tmp=$(mktemp) || return 1
    {
        echo "# Reqad mailing lists: the list pages at /mailman/ and /pipermail/ on every"
        echo "# site, where Mailman had them (list info, subscribe, confirm, one-click"
        echo "# unsubscribe, member options, archive). Answered by"
        echo "# reqad-mailing-list-web.socket (the engine as reqadlist); the engine shows"
        echo "# a list only on its own domain. Included at server level by every site."
        echo "# Written by /usr/local/reqad/scripts/update/setup_mailing_lists.sh."
        if [ "$1" = on ]; then
            for p in mailman pipermail; do
                cat <<EOF
location ^~ /$p/ {
    proxy_pass http://unix:$SOCK;
    proxy_http_version 1.0;
    proxy_set_header Host \$host;
    proxy_set_header X-Real-IP \$remote_addr;
    proxy_set_header X-Forwarded-For \$remote_addr;
    proxy_set_header X-Forwarded-Proto \$scheme;
    proxy_set_header Connection "";
    proxy_connect_timeout 5s;
    proxy_read_timeout 60s;
    client_max_body_size 64k;
}
EOF
            done
        else
            echo "# (mailing lists are off: no list pages; mailinglists=1 in server-software.ini turns them on)"
        fi
    } > "$tmp"
    if ! cmp -s "$tmp" "$NGX_SNIPPET"; then
        install -m 0644 -o root -g root "$tmp" "$NGX_SNIPPET" && WEB_CHANGED=1
    fi
    rm -f "$tmp"
}

# adds the include after the server-level `root` line of every server that has
# one (a site; redirect-only servers have none), in vhosts that lack it
ngx_backfill() {
    local conf n=0
    for conf in /etc/nginx/conf.d/*.conf; do
        [ -f "$conf" ] || continue
        case "$(basename "$conf")" in 00-*|zz-*) continue ;; esac
        grep -q 'reqad-mailing-lists.conf' "$conf" && continue
        grep -qE '^[[:space:]]*root[[:space:]]' "$conf" || continue
        mkdir -p "$WEB_BACKUP" && cp -a "$conf" "$WEB_BACKUP/" || return 1
        awk -v inc="    include $NGX_SNIPPET;" '
            {
                line = $0; code = line; sub(/#.*/, "", code)
                if (depth == 0 && code ~ /^[ \t]*server[ \t]*\{/) { inserver = 1; done = 0 }
                print line
                if (inserver && depth == 1 && !done && code ~ /^[ \t]*root[ \t]/) {
                    print "    # Mailing list pages (/mailman/, /pipermail/)"
                    print inc
                    done = 1
                }
                o = gsub(/\{/, "{", code); c = gsub(/\}/, "}", code); depth += o - c
                if (depth <= 0) { depth = 0; inserver = 0 }
            }' "$conf" > "$conf.mltmp" && cat "$conf.mltmp" > "$conf"
        rm -f "$conf.mltmp"
        if grep -q 'reqad-mailing-lists.conf' "$conf"; then
            n=$((n + 1)); WEB_CHANGED=1
        fi
    done
    [ $n -gt 0 ] && echo "Mailing list pages added to $n nginx vhost(s) (backup: $WEB_BACKUP)"
    return 0
}

web_restore() {
    local f
    [ -d "$WEB_BACKUP" ] || return 0
    for f in "$WEB_BACKUP"/*.conf; do
        [ -f "$f" ] && cat "$f" > "/etc/nginx/conf.d/$(basename "$f")"
    done
    echo "  Put the vhosts back from $WEB_BACKUP." >&2
}

httpd_conf() {   # $1 = on | off
    local tmp
    if [ "$1" != on ]; then
        [ -f "$HTTPD_CONF" ] && { rm -f "$HTTPD_CONF"; WEB_CHANGED=1; }
        return 0
    fi
    tmp=$(mktemp) || return 1
    cat > "$tmp" <<EOF
# Reqad mailing lists: the list pages at /mailman/ and /pipermail/ on every
# site, where Mailman had them (list info, subscribe, confirm, one-click
# unsubscribe, member options, archive). Answered by
# reqad-mailing-list-web.socket (the engine as reqadlist), which shows a list
# only on its own domain. Every vhost inherits these <Location> blocks; a
# proxied address maps to no folder, so no .htaccess is read for it.
# X-Forwarded-Proto: the archive's sign-in cookie is Secure on https only.
# Written by /usr/local/reqad/scripts/update/setup_mailing_lists.sh.
<IfModule proxy_http_module>
    <Location "/mailman/">
        ProxyPass "unix:$SOCK|http://localhost/mailman/"
        ProxyPreserveHost On
        <IfModule headers_module>
            RequestHeader set X-Forwarded-Proto "https" "expr=%{HTTPS} == 'on'"
            RequestHeader set X-Forwarded-Proto "http" "expr=%{HTTPS} != 'on'"
        </IfModule>
    </Location>
    <Location "/pipermail/">
        ProxyPass "unix:$SOCK|http://localhost/pipermail/"
        ProxyPreserveHost On
        <IfModule headers_module>
            RequestHeader set X-Forwarded-Proto "https" "expr=%{HTTPS} == 'on'"
            RequestHeader set X-Forwarded-Proto "http" "expr=%{HTTPS} != 'on'"
        </IfModule>
    </Location>
</IfModule>
EOF
    if ! cmp -s "$tmp" "$HTTPD_CONF"; then
        [ -f "$HTTPD_CONF" ] && cp -a "$HTTPD_CONF" "$tmp.old"
        install -m 0644 -o root -g root "$tmp" "$HTTPD_CONF" && WEB_CHANGED=1
        if command -v httpd >/dev/null 2>&1 && ! httpd -t >/dev/null 2>&1; then
            echo "WARNING: httpd -t fails with $HTTPD_CONF - taken out again:" >&2
            httpd -t 2>&1 | tail -3 >&2
            if [ -f "$tmp.old" ]; then cat "$tmp.old" > "$HTTPD_CONF"; else rm -f "$HTTPD_CONF"; fi
        fi
        rm -f "$tmp.old"
    fi
    rm -f "$tmp"
}

setup_web() {   # $1 = on | off
    local was
    WEB_CHANGED=0
    WEB_BACKUP=/var/lib/reqad/vhost-backups/mailing-lists-$STAMP
    . "$APP/scripts/web_caps.sh"
    web_caps
    if [ -d /etc/nginx ]; then
        ngx_snippet "$1"
        if [ "$1" = on ] && [ "$WEB_FRONT" = nginx ]; then
            ngx_backfill || echo "WARNING: could not add the mailing list pages to the vhosts" >&2
        fi
        if [ $WEB_CHANGED -eq 1 ] && command -v nginx >/dev/null 2>&1; then
            if nginx -t >/dev/null 2>&1; then
                systemctl is-active --quiet nginx && systemctl reload nginx
            else
                echo "WARNING: nginx -t fails after adding the mailing list pages - put back:" >&2
                nginx -t 2>&1 | tail -3 >&2
                web_restore
                nginx -t >/dev/null 2>&1 || echo "WARNING: nginx -t still fails (not from this script)" >&2
            fi
        fi
    fi
    was=$WEB_CHANGED
    WEB_CHANGED=0
    if [ "$1" = on ] && [ "$WEB_FRONT" = httpd ] && [ -d /etc/httpd/conf.d ]; then
        httpd_conf on
    elif [ -f "$HTTPD_CONF" ]; then
        httpd_conf off
    fi
    if [ $WEB_CHANGED -eq 1 ] && systemctl is-active --quiet httpd && httpd -t >/dev/null 2>&1; then
        systemctl reload httpd
    fi
    if [ $was -eq 1 ] || [ $WEB_CHANGED -eq 1 ]; then
        echo "Mailing list pages: web server set up ($1)"
    fi
    return 0
}

# ── 1. user, engine, data, units (skipped by --dry-run / --remove) ──────────
if [ $DRY -eq 0 ] && [ $REMOVE -eq 0 ]; then
    if ! id reqadlist >/dev/null 2>&1; then
        useradd -r -M -d "$DATA" -s /sbin/nologin -c "Reqad mailing lists" reqadlist \
            || { echo "ERROR: could not create the reqadlist user" >&2; exit 1; }
        echo "Created user reqadlist"
    fi
    getent group reqad >/dev/null || { echo "ERROR: no reqad group" >&2; exit 1; }

    [ -f "$SRC_ENGINE" ] || { echo "ERROR: $SRC_ENGINE missing" >&2; exit 1; }
    if ! cmp -s "$SRC_ENGINE" "$ENGINE"; then
        install -m 0755 -o root -g root "$SRC_ENGINE" "$ENGINE.new.$$" && mv -f "$ENGINE.new.$$" "$ENGINE" \
            || { echo "ERROR: could not install $ENGINE" >&2; exit 1; }
        echo "Installed $ENGINE"
    fi

    # /var/lib/reqad is 0711: reqadlist passes through to its own folder
    install -d -m 2770 -o reqadlist -g reqad "$DATA"
    chown reqadlist:reqad "$DATA" && chmod 2770 "$DATA"
    out=$(runuser -u reqadlist -- "$ENGINE" init 2>&1) || { echo "ERROR: engine init failed: $out" >&2; exit 1; }
    echo "Mailing list data: $out"
    # files root made by hand (or an older run) back to the engine's owner
    find "$DATA" \( ! -user reqadlist -o ! -group reqad \) -exec chown reqadlist:reqad {} + 2>/dev/null

    changed=0
    for u in $UNITS; do
        [ -f "$UNITS_SRC/$u" ] || { echo "ERROR: $UNITS_SRC/$u missing" >&2; exit 1; }
        if ! cmp -s "$UNITS_SRC/$u" "/etc/systemd/system/$u"; then
            install -m 0644 -o root -g root "$UNITS_SRC/$u" "/etc/systemd/system/$u" && changed=1
        fi
    done
    [ $changed -eq 1 ] && systemctl daemon-reload
    systemctl enable --now reqad-mailing-list-run.path reqad-mailing-list-housekeeping.timer \
        reqad-mailing-list-web.socket >/dev/null 2>&1 \
        || echo "WARNING: could not enable the mailing list units" >&2
    [ $changed -eq 1 ] && echo "Mailing list units installed"
    setup_web on

    mkdir -p "$MAPDIR" && chmod 0755 "$MAPDIR"
    bash "$APP/scripts/mail/mailing-list-helper.sh" sync >/dev/null \
        || echo "WARNING: could not write $MAPDIR" >&2
fi

if [ $REMOVE -eq 1 ] && [ $DRY -eq 0 ]; then
    systemctl disable --now reqad-mailing-list-run.path reqad-mailing-list-housekeeping.timer \
        reqad-mailing-list-web.socket >/dev/null 2>&1
    setup_web off
    for u in $UNITS; do rm -f "/etc/systemd/system/$u"; done
    systemctl daemon-reload
    echo "Mailing list units removed (data in $DATA kept)"
fi

# ── 2. exim.conf: router + transport ────────────────────────────────────────
CAND=$(mktemp) || exit 1
trap 'rm -f "$CAND" "$CAND.new"' EXIT

perl -0777 -pe '
  s/^\#\#\# --- Reqad managed \(mailing-lists\) --- \#\#\#\n.*?^\#\#\# --- end Reqad managed \(mailing-lists\) --- \#\#\#\n\n?//gms;
  s/^\#\#\# --- Reqad managed \(mailing-lists transport\) --- \#\#\#\n.*?^\#\#\# --- end Reqad managed \(mailing-lists transport\) --- \#\#\#\n\n?//gms;
  s/^\#\#\# --- Reqad managed \(mailing-lists trusted\) --- \#\#\#\n.*?^\#\#\# --- end Reqad managed \(mailing-lists trusted\) --- \#\#\#\n\n?//gms;
' "$TARGET" > "$CAND" || { echo "ERROR: strip failed" >&2; exit 1; }

if [ $REMOVE -eq 0 ]; then
    # (no backslashes in these blocks: awk -v reads escape sequences)
    ROUTER='### --- Reqad managed (mailing-lists) --- ###
# Mailing lists: /etc/exim/mailing_lists/<domain> holds one "<name>: <name>"
# line per list (scripts/mail/mailing-list-helper.sh sync). The list address
# and its -request, -owner, -bounces+<member>... addresses go to the engine.
reqad_mailing_lists:
  driver = accept
  domains = dsearch;/etc/exim/mailing_lists
  local_parts = lsearch,ret=key;/etc/exim/mailing_lists/$domain_data
  local_part_suffix = -request : -owner : -admin : -bounces : -bounces+* : -confirm : -confirm+* : -join : -leave : -subscribe : -unsubscribe
  local_part_suffix_optional
  transport = reqad_mailing_list_pipe
### --- end Reqad managed (mailing-lists) --- ###
'
    TRANSPORT='### --- Reqad managed (mailing-lists transport) --- ###
# The mailing list engine, as reqadlist. Exim allows no tainted data (sender,
# suffix) in a pipe command, so the engine reads both from the Envelope-to: /
# Return-Path: headers added here. Exit 75 = try again later; a failure text
# goes back to the sender.
reqad_mailing_list_pipe:
  driver = pipe
  command = /usr/local/bin/reqad-mailing-list deliver $local_part_data@$domain_data
  envelope_to_add
  return_path_add
  message_prefix =
  message_suffix =
  user = reqadlist
  group = reqadlist
  home_directory = /var/lib/reqad/mailing-lists
  current_directory = /var/lib/reqad/mailing-lists
  path = /usr/bin:/bin:/usr/sbin:/sbin
  umask = 007
  temp_errors = 75
  return_fail_output
  log_output
  freeze_exec_fail
  timeout = 10m
  timeout_defer
### --- end Reqad managed (mailing-lists transport) --- ###
'
    # router: before refuse_incoming (its marker block or the router), else
    # virtual_autoreply, else forwards - found by line number (grep -F for the
    # marker), so no regex escaping goes through awk
    RLINE=$(grep -nxF '### --- Reqad managed (refuse-incoming) --- ###' "$CAND" | head -1 | cut -d: -f1)
    for r in refuse_incoming virtual_autoreply forwards; do
        [ -n "$RLINE" ] && break
        RLINE=$(grep -nE "^$r:[[:space:]]*\$" "$CAND" | head -1 | cut -d: -f1)
    done
    TLINE=$(grep -nE '^address_pipe:[[:space:]]*$' "$CAND" | head -1 | cut -d: -f1)
    [ -n "$RLINE" ] && [ -n "$TLINE" ] || { echo "ERROR: no place for the router/transport" >&2; exit 1; }
    # Trusted user: exim removes Sender: from mail an untrusted user submits
    # (local_sender_retain), and list mail carries Sender: <list>-bounces like
    # Mailman's (mail apps show "<list>-bounces on behalf of <poster>").
    # Only when the main section has no trusted_users line of its own.
    TRUSTED='### --- Reqad managed (mailing-lists trusted) --- ###
# The mailing list engine (reqadlist) keeps the Sender: header it sets.
trusted_users = reqadlist
### --- end Reqad managed (mailing-lists trusted) --- ###
'
    ULINE=''
    if sed -n '1,/^begin /p' "$CAND" | grep -qE '^[[:space:]]*trusted_users[[:space:]]*='; then
        sed -n '1,/^begin /p' "$CAND" | grep -E '^[[:space:]]*trusted_users[[:space:]]*=' | grep -q reqadlist \
            || echo "NOTE: exim.conf sets trusted_users itself - add reqadlist to it, or list mail loses its Sender: header."
    else
        ULINE=$(grep -nE '^begin ' "$CAND" | head -1 | cut -d: -f1)
    fi
    awk -v rl="$RLINE" -v tl="$TLINE" -v ul="${ULINE:-0}" -v router="$ROUTER" -v transport="$TRANSPORT" -v trusted="$TRUSTED" '
      NR == ul { printf "%s\n", trusted }
      NR == rl { printf "%s\n", router }
      NR == tl { printf "%s\n", transport }
      { print }
    ' "$CAND" > "$CAND.new" && mv "$CAND.new" "$CAND" || { echo "ERROR: insert failed" >&2; exit 1; }
    [ "$(grep -c '^reqad_mailing_lists:' "$CAND")" = 1 ] && [ "$(grep -c '^reqad_mailing_list_pipe:' "$CAND")" = 1 ] \
        || { echo "ERROR: router/transport not in the candidate exactly once" >&2; exit 1; }
    # the router must sit among the routers (after "begin routers", before "begin transports")
    awk '/^begin routers/{r=1} /^begin transports/{t=1} /^reqad_mailing_lists:/{ok=(r && !t)} END{exit !ok}' "$CAND" \
        || { echo "ERROR: router landed outside the routers section" >&2; exit 1; }
fi

if [ $REMOVE -eq 0 ] && [ $DRY -eq 0 ] && [ ! -d "$MAPDIR" ]; then
    mkdir -p "$MAPDIR" && chmod 0755 "$MAPDIR"
fi

if cmp -s "$CAND" "$TARGET"; then
    echo "$TARGET: mailing list router and transport already as they should be."
else
    if [ $DRY -eq 1 ]; then
        echo "Would change $TARGET:"; diff "$TARGET" "$CAND"
    else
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
        cp -a "$TARGET" "$TARGET.bak-mlists-$STAMP"
        cat "$CAND" > "$TARGET"
        echo "Mailing list router/transport $( [ $REMOVE -eq 1 ] && echo removed from || echo installed in ) $TARGET (backup: $TARGET.bak-mlists-$STAMP)"
        if [ "$TARGET" = "$LIVE" ]; then
            systemctl reload exim 2>/dev/null || systemctl restart exim 2>/dev/null \
                || { echo "WARNING: could not reload exim - do it by hand." >&2; exit 1; }
            echo "exim reloaded."
        fi
    fi
fi

# ── 3. sendmail from reqadlist must pass the send-limits ACL ────────────────
if [ $REMOVE -eq 0 ] && [ $DRY -eq 0 ] && [ "$TARGET" = "$LIVE" ] \
   && grep -q '^acl_reqad_notsmtp:' "$LIVE" && ! grep -q 'reqadlist' <(sed -n '/^acl_reqad_notsmtp:/,/^### --- end/p' "$LIVE"); then
    echo "Updating the send-limits ACL for reqadlist..."
    bash "$APP/scripts/update/setup_mail_limits.sh" >/dev/null || echo "WARNING: setup_mail_limits.sh failed" >&2
fi
exit 0
