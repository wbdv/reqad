#!/bin/bash
# Let Apache proxy to programs on this server (ProxyPass / RewriteRule [P] to
# http:// and ws:// addresses): Node.js, .NET or WebSocket services that a site
# hands requests to, as cPanel servers often do. For servers where Apache
# serves the sites alone (apache_phpfpm, apache_modphp).
#
# Reqad's Apache installer loads only mod_proxy + mod_proxy_fcgi (PHP-FPM).
# `on` loads mod_proxy_http and mod_proxy_wstunnel from a file of its own,
# /etc/httpd/conf.modules.d/10-reqad-proxy-apps.conf, which the installer
# (it comments out 00-proxy.conf) and httpd updates leave alone.
#
# The panel's ports, monit, the terminal and the accounts' apps stay out of
# Apache's reach: the loopback guard (scripts/update/setup_panel_loopback_guard.sh,
# csf) rejects Apache's connections to them, whatever a site's .htaccess asks.
# Every other local port can be reached from a site's .htaccess: meant for a
# server with ONE client.
#
# Usage: httpd_proxy_apps.sh on|off|status

MODS=/etc/httpd/conf.modules.d/10-reqad-proxy-apps.conf
GUARD_SETUP=/usr/local/reqad/scripts/update/setup_panel_loopback_guard.sh

die() { echo "httpd_proxy_apps: $*" >&2; exit 1; }
[ "$(id -u)" -eq 0 ] || die "run as root"
command -v httpd >/dev/null 2>&1 || die "httpd is not installed"

loaded() { httpd -M 2>/dev/null | grep -q "^ *$1 "; }

guard_on() {
    local a
    a=$(id -u apache 2>/dev/null) || return 1
    iptables -w -S REQADLO 2>/dev/null | grep -qE -- "--dports [0-9,]*2812.*--uid-owner $a( |\$)"
}

# apply <message>: test, reload, or put the saved file back
apply() {
    local out
    if out=$(httpd -t 2>&1); then
        systemctl reload httpd 2>/dev/null || systemctl restart httpd
        rm -f "$MODS.reqad-bak"
        echo "httpd_proxy_apps: $1"
    else
        if [ -f "$MODS.reqad-bak" ]; then mv -f "$MODS.reqad-bak" "$MODS"; else rm -f "$MODS"; fi
        die "httpd -t failed, nothing changed:
$out"
    fi
}

case "$1" in
    on)
        # the guard first, so Apache never proxies without it
        [ -x "$GUARD_SETUP" ] || [ -f "$GUARD_SETUP" ] || die "$GUARD_SETUP is missing"
        bash "$GUARD_SETUP" >/dev/null
        guard_on || die "the loopback guard does not cover Apache (is csf installed?); modules left off"
        rm -f "$MODS.reqad-bak"
        [ -f "$MODS" ] && mv -f "$MODS" "$MODS.reqad-bak"
        {
            echo "# Reqad: Apache may proxy to local programs (http, WebSocket)."
            echo "# Written by /usr/local/reqad/scripts/httpd_proxy_apps.sh; 'off' removes it."
            # a module another file loads already would only give a warning
            loaded proxy_http_module     || echo "LoadModule proxy_http_module modules/mod_proxy_http.so"
            loaded proxy_wstunnel_module || echo "LoadModule proxy_wstunnel_module modules/mod_proxy_wstunnel.so"
        } > "$MODS"
        chmod 0644 "$MODS"
        apply "mod_proxy_http + mod_proxy_wstunnel on (panel ports, monit and apps guarded)"
        ;;
    off)
        rm -f "$MODS.reqad-bak"
        [ -f "$MODS" ] || { echo "httpd_proxy_apps: already off"; exit 0; }
        mv -f "$MODS" "$MODS.reqad-bak"
        apply "proxy modules file removed"
        ;;
    status|'')
        for m in proxy_http_module proxy_wstunnel_module; do
            if loaded "$m"; then echo "$m: loaded"; else echo "$m: not loaded"; fi
        done
        [ -f "$MODS" ] && echo "modules file: $MODS" || echo "modules file: none"
        if guard_on; then echo "loopback guard: covers Apache"; else echo "loopback guard: does NOT cover Apache"; fi
        ;;
    *) die "usage: httpd_proxy_apps.sh on|off|status" ;;
esac
