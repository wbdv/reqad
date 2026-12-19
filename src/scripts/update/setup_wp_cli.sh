#!/bin/bash
# wp-cli: Reqad runs the packaged wp-cli (rpm wp-cli from EPEL, /usr/bin/wp,
# kept current by dnf; the reqad rpm requires it). Older installs also
# downloaded the phar to /usr/local/bin/wp, which nothing ever updated and
# which comes first in PATH - `wp` in an account's shell and WP-Cron lines
# written by older WordPress Toolkit versions still ran that old copy.
#
# This replaces that file with a link to /usr/bin/wp, so those cron lines and
# shells get the packaged version. A /usr/local/bin/wp that is not a wp-cli
# phar, or a link to somewhere else, is the admin's own and is left alone.
# Installs the wp-cli rpm when /usr/bin/wp is missing. Runs on every update;
# idempotent.
#
# Usage: setup_wp_cli.sh [--dry-run]

if [ "$(id -u)" -ne 0 ]; then
    echo "This script must be run as root"
    exit 1
fi

DRY=0
[ "${1:-}" = "--dry-run" ] && DRY=1

PKG=/usr/bin/wp
OLD=/usr/local/bin/wp

if [ ! -x "$PKG" ]; then
    if [ $DRY -eq 1 ]; then
        echo "wp-cli: $PKG missing, would install the wp-cli rpm"
        exit 0
    fi
    dnf -y -q install wp-cli >/dev/null 2>&1
    if [ ! -x "$PKG" ]; then
        echo "wp-cli: $PKG missing and the wp-cli rpm could not be installed (EPEL enabled?)"
        exit 0
    fi
    echo "wp-cli: installed the wp-cli rpm"
fi

if [ -L "$OLD" ]; then
    if [ "$(readlink "$OLD")" = "$PKG" ]; then
        exit 0
    fi
    echo "wp-cli: $OLD links to $(readlink "$OLD"), left alone"
    exit 0
fi

[ -e "$OLD" ] || exit 0

if [ ! -f "$OLD" ] || ! head -c 2048 "$OLD" | grep -q "phar://wp-cli.phar"; then
    echo "wp-cli: $OLD is not a wp-cli phar, left alone"
    exit 0
fi

OLDVER=$(php "$OLD" --version --allow-root 2>/dev/null | awk '{print $2}')
if [ $DRY -eq 1 ]; then
    echo "wp-cli: would replace $OLD (${OLDVER:-unknown version}) with a link to $PKG"
    exit 0
fi

if ln -sfn "$PKG" "$OLD.reqad-new" && mv -fT "$OLD.reqad-new" "$OLD"; then
    echo "wp-cli: $OLD (${OLDVER:-unknown version}) now links to $PKG ($(php "$PKG" --version --allow-root 2>/dev/null))"
else
    rm -f "$OLD.reqad-new"
    echo "wp-cli: could not replace $OLD"
fi
exit 0
