#!/bin/bash
# PHP for the server's default host on Apache (apache_phpfpm): .php outside
# the sites' own virtual hosts - the server's address, the hostname's
# /var/www/html - runs on the system PHP-FPM pool www (/run/php-fpm/www.sock,
# written by install-apache-modphp.sh), as the stock php.conf says.
#
# Remi's extra versions each bring /etc/httpd/conf.d/phpNN-php.conf, which
# points the same .php files at that version's own www pool. Reqad turns those
# pools off (their www.conf), and the last of those files read wins, so every
# such request answered 503 ("attempt to connect to Unix domain socket
# /var/opt/remi/php85/run/php-fpm/www.sock failed").
#
# /etc/httpd/conf.d/zz-reqad-default-php.conf is read after them and names the
# system pool again. The sites are not touched: each vhost has its own
# handler. Only when httpd runs PHP through PHP-FPM (no mod_php) and the
# system pool listens on /run/php-fpm/www.sock; otherwise the file is removed.
# Idempotent; the old file is put back when httpd -t fails.
#
# Usage: setup_default_php.sh [--dry-run] [--remove]

if [ "$(id -u)" -ne 0 ]; then
    echo "This script must be run as root"
    exit 1
fi

DRY=0; REMOVE=0
for a in "$@"; do
    case "$a" in
        --dry-run) DRY=1 ;;
        --remove)  REMOVE=1 ;;
        *) echo "Usage: $0 [--dry-run] [--remove]"; exit 1 ;;
    esac
done

if [ ! -d /etc/httpd/conf.d ] || ! command -v httpd >/dev/null 2>&1; then
    echo "  default host PHP: no Apache, nothing to do"
    exit 0
fi

CONF=/etc/httpd/conf.d/zz-reqad-default-php.conf
SOCK=/run/php-fpm/www.sock
LISTEN=$(grep -oP '^\s*listen\s*=\s*\K\S+' /etc/php-fpm.d/www.conf 2>/dev/null | head -1)
# mod_php loaded (apache_modphp): php.conf's mod_php branch serves PHP already
if httpd -M 2>/dev/null | grep -qE '^\s*php[0-9]*_module'; then
    REMOVE=1
elif [ "$LISTEN" != "$SOCK" ]; then
    REMOVE=1
fi

OLD=""
[ -f "$CONF" ] && OLD=$(cat "$CONF")
if [ "$REMOVE" = "1" ]; then
    NEW=""
else
    NEW=$(cat <<EOF
# PHP of the server's default host -- managed by scripts/update/setup_default_php.sh.
# .php outside the sites' own virtual hosts runs on the system PHP-FPM pool;
# remi's phpNN-php.conf files point it at their www pools, which Reqad turns
# off. Read after them, so this one wins. Each site's vhost has its own handler.
<IfModule !mod_php.c>
  <IfModule !mod_php7.c>
    <IfModule !mod_php5.c>
      <FilesMatch \.(php|phar)\$>
        SetHandler "proxy:unix:${SOCK}|fcgi://localhost"
      </FilesMatch>
    </IfModule>
  </IfModule>
</IfModule>
EOF
)
fi

if [ "$NEW" = "$OLD" ]; then
    echo "  default host PHP: apache already up to date"
    exit 0
fi
if [ "$DRY" = "1" ]; then
    [ -z "$NEW" ] && echo "  default host PHP: would remove $CONF" || echo "  default host PHP: would write $CONF"
    exit 0
fi

if [ -z "$NEW" ]; then
    rm -f "$CONF"
else
    printf '%s\n' "$NEW" > "$CONF"
    chmod 0644 "$CONF"
fi
if httpd -t >/dev/null 2>&1; then
    systemctl is-active --quiet httpd && systemctl reload httpd
    [ -z "$NEW" ] && echo "  default host PHP: $CONF removed" || echo "  default host PHP: .php outside the sites runs on the system PHP-FPM pool"
else
    echo "  default host PHP: httpd -t failed, restoring"
    if [ -n "$OLD" ]; then printf '%s\n' "$OLD" > "$CONF"; else rm -f "$CONF"; fi
    httpd -t
    exit 1
fi
