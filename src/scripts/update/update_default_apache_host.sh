#!/bin/bash
# Create the default Apache host for the server hostname if it doesn't exist.
# Uses Let's Encrypt cert if available, otherwise self-signed.

if [ "$(id -u)" -ne 0 ]; then
    echo "  This script must be run as root"
    exit 1
fi

CONF_DIR="/etc/httpd/conf.d"

# the directory alone is not enough: httpd-filesystem is pulled in by other
# packages on nginx servers, without httpd itself
if [ ! -d "$CONF_DIR" ] || ! command -v httpd >/dev/null 2>&1; then
    echo "  Apache not installed, skipping"
    exit 0
fi

# only where Apache is the front server: behind nginx (nginx_apache_php-fpm)
# it listens on loopback only and nginx answers for the hostname
. /usr/local/reqad/scripts/web_caps.sh
web_caps
if [ "$WEB_FRONT" != httpd ]; then
    echo "  Apache is not the front web server, skipping"
    exit 0
fi

# PHP for /var/www/html: mod_php serves it on apache_modphp (mod_ruid2 runs
# it as nobody); on apache_phpfpm nothing does unless the vhost passes it to
# the distro php-fpm's own www pool (user nobody, socket group apache).
if [ "$PHP_MODE" = modphp ]; then
    PHP_BLOCK="    <IfModule mod_ruid2.c>
        RUidGid nobody nobody
    </IfModule>"
else
    PHP_BLOCK="    <FilesMatch \.php\$>
        SetHandler \"proxy:unix:/run/php-fpm/www.sock|fcgi://localhost\"
    </FilesMatch>"
fi

# monit's port 80 check. Servers set up before install-monit.sh knew better
# have `if failed host localhost port 80 protocol http`: since the default
# host below answers requests for localhost, that check gets its 403
# (/var/www/html has no index) and monit restarted Apache every 30 s. An open
# port is enough. 127.0.0.1, not localhost: with IPv6 off monit also tries ::1
# and reports "Cannot assign requested address". Only that exact line is
# changed (an http check with its own request/status is the admin's); monit -t
# checked, the old files put back when it fails.
monit_check() {
    local f files=() olds=() re='^([[:space:]]*if[[:space:]]+failed[[:space:]]+host)[[:space:]]+(localhost|127\.0\.0\.1)[[:space:]]+port[[:space:]]+80[[:space:]]+protocol[[:space:]]+http([[:space:]]+(for|then)([[:space:]]|$))'
    command -v monit >/dev/null 2>&1 || return 0
    for f in /etc/monitrc /etc/monit.d/*; do
        [ -f "$f" ] && grep -qE "$re" "$f" || continue
        files+=("$f")
        olds+=("$(cat "$f"; echo x)")
        sed -i -E "s/${re}/\\1 127.0.0.1 port 80 type tcp\\3/" "$f"
    done
    [ ${#files[@]} -gt 0 ] || return 0
    if monit -t >/dev/null 2>&1; then
        systemctl is-active --quiet monit && monit reload >/dev/null 2>&1
        echo "  monit: port 80 check is now a TCP check (Apache's default host answers 403)"
    else
        local i
        for i in "${!files[@]}"; do printf '%s' "${olds[$i]%x}" > "${files[$i]}"; done
        echo "  ERROR: monit -t failed after changing its port 80 check, old files put back"
    fi
}
monit_check

HOSTNAME=$(hostname)
CONF="${CONF_DIR}/${HOSTNAME}.conf"

DEFAULT_CONF="${CONF_DIR}/00-reqad-default-host.conf"

# The server's addresses and names no site has (a request by IP, a domain
# pointed here but not added) go to the FIRST virtual host Apache read for
# that address and port - without this file the account site whose file sorts
# first (its pages, its certificate). 00-reqad-default-host.conf is read
# before every vhost: /var/www/html like the hostname's vhost, with the same
# PHP and certificate (taken from it on every run, so a Let's Encrypt one
# follows). A vhost on an address of its own (an account's IP) is not touched.
default_host() {
    local ssl old new
    [ -f "$CONF" ] || return 0
    ssl=$(sed -n '/<VirtualHost[^>]*:443>/,/<\/VirtualHost>/p' "$CONF" \
        | grep -E '^[[:space:]]*(SSLEngine|SSLCertificate(Key|Chain)?File|Include[[:space:]]+/etc/letsencrypt/options-ssl-apache\.conf)\b' \
        | sed -E 's/^[[:space:]]*/    /')
    old=""
    [ -f "$DEFAULT_CONF" ] && old=$(cat "$DEFAULT_CONF")
    new=$(cat << EOF
# Default host for the server's addresses and for names no site has -- managed
# by scripts/update/update_default_apache_host.sh (same folder, PHP and
# certificate as ${HOSTNAME}). Read first, so Apache answers with it.
<VirtualHost 0.0.0.0:80>
<Directory "/var/www/html">
    AllowOverride All
    Options MultiViews Indexes SymLinksIfOwnerMatch IncludesNoExec FollowSymLinks
    Require all granted
</Directory>
    ServerName     default.reqad.invalid
    DocumentRoot   /var/www/html
    UseCanonicalName Off
    Options -ExecCGI -Includes
    ErrorLog logs/error_log
    CustomLog logs/${HOSTNAME}_log combined
${PHP_BLOCK}
</VirtualHost>
EOF
)
    if [ -n "$ssl" ]; then
        new="${new}
$(cat << EOF

<IfModule mod_ssl.c>
<VirtualHost 0.0.0.0:443>
<Directory "/var/www/html">
    AllowOverride All
    Options MultiViews Indexes SymLinksIfOwnerMatch IncludesNoExec FollowSymLinks
    Require all granted
</Directory>
    ServerName     default.reqad.invalid
    DocumentRoot   /var/www/html
    UseCanonicalName Off
    Options -ExecCGI -Includes
    ErrorLog logs/error_log
    CustomLog logs/${HOSTNAME}_log combined
${PHP_BLOCK}
${ssl}
</VirtualHost>
</IfModule>
EOF
)"
    fi
    if [ "$new" = "$old" ]; then
        echo "  ${DEFAULT_CONF} up to date"
        return 0
    fi
    printf '%s\n' "$new" > "$DEFAULT_CONF"
    chmod 0644 "$DEFAULT_CONF"
    if httpd -t >/dev/null 2>&1; then
        systemctl is-active --quiet httpd && systemctl reload httpd
        echo "  ${DEFAULT_CONF} written: the server's addresses answer with /var/www/html"
    else
        echo "  ERROR: httpd -t failed with ${DEFAULT_CONF}, putting the old one back"
        if [ -n "$old" ]; then printf '%s\n' "$old" > "$DEFAULT_CONF"; else rm -f "$DEFAULT_CONF"; fi
        httpd -t
        return 1
    fi
}

if [ -f "$CONF" ]; then
    echo "  ${CONF} already exists, skipping"
    default_host
    exit $?
fi

echo "  Creating ${CONF}..."

if [ -f "/etc/letsencrypt/live/${HOSTNAME}/cert.pem" ]; then
    SSL_BLOCK="    Include /etc/letsencrypt/options-ssl-apache.conf
    SSLCertificateFile /etc/letsencrypt/live/${HOSTNAME}/cert.pem
    SSLCertificateKeyFile /etc/letsencrypt/live/${HOSTNAME}/privkey.pem
    SSLCertificateChainFile /etc/letsencrypt/live/${HOSTNAME}/chain.pem"
else
    if [ ! -f "/etc/ssl/certs/${HOSTNAME}.crt" ] || [ ! -f "/etc/ssl/certs/${HOSTNAME}.key" ]; then
        bash /usr/local/reqad/scripts/genselfsigned.sh "$HOSTNAME"
    fi
    SSL_BLOCK="    SSLEngine on
    SSLCertificateFile /etc/ssl/certs/${HOSTNAME}.crt
    SSLCertificateKeyFile /etc/ssl/certs/${HOSTNAME}.key"
fi

cat > "$CONF" << EOF
<VirtualHost 0.0.0.0:80>
<Directory "/var/www/html">
    AllowOverride All
    Options MultiViews Indexes SymLinksIfOwnerMatch IncludesNoExec FollowSymLinks
    Require all granted
</Directory>

    ServerAdmin    webmaster@${HOSTNAME}
    ServerName     ${HOSTNAME}
    DocumentRoot   /var/www/html
    UseCanonicalName Off
    Options -ExecCGI -Includes
    ErrorLog logs/error_log
    CustomLog logs/${HOSTNAME}_log combined
${PHP_BLOCK}
    RewriteEngine on
    RewriteCond %{SERVER_NAME} =${HOSTNAME}
    RewriteRule ^ https://%{SERVER_NAME}%{REQUEST_URI} [END,NE,R=permanent]
</VirtualHost>

<IfModule mod_ssl.c>
<VirtualHost 0.0.0.0:443>
<Directory "/var/www/html">
    AllowOverride All
    Options MultiViews Indexes SymLinksIfOwnerMatch IncludesNoExec FollowSymLinks
    Require all granted
</Directory>

    ServerAdmin    webmaster@${HOSTNAME}
    ServerName     ${HOSTNAME}
    DocumentRoot   /var/www/html
    UseCanonicalName Off
    Options -ExecCGI -Includes
    ErrorLog logs/error_log
    CustomLog logs/${HOSTNAME}_log combined
${PHP_BLOCK}
${SSL_BLOCK}
</VirtualHost>
</IfModule>
EOF

echo "  Testing httpd config..."
if apachectl configtest 2>/dev/null; then
    systemctl reload httpd
    echo "  Done — ${HOSTNAME} default host created and httpd reloaded."
    default_host
else
    echo "  ERROR: httpd config test failed — reload skipped"
    apachectl configtest
    exit 1
fi
